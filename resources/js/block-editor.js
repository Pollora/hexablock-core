/**
 * HexaBlock — the editor side of server-rendered blocks, whatever the engine of their view (plain PHP, Blade...).
 *
 * A block rendered on the server is edited through window.hexablock.blocks:
 *
 *     registerBlockType(metadata.name, {
 *         edit: window.hexablock.blocks.edit(metadata),
 *         save: window.hexablock.blocks.save,
 *     });
 *
 * The edit component asks the server for the view's HTML (the core block-renderer REST route, which renders it as a
 * preview), turns that HTML into elements, and puts the editable inner blocks where the view wrote <InnerBlocks />.
 * The server leaves the tag in a preview and replaces it with the inner blocks on the page, inside the same wrapper div
 * (see Domain/Editor/InnerBlocksTag.php).
 *
 * A view has one root element, which carries get_block_wrapper_attributes() on the page. In the editor, the props of
 * useBlockProps() (its ref, classes, styles, data- and aria- attributes) are merged onto that root, so the editor shows
 * the same markup as the page, with no extra wrapper. A view with several roots cannot be merged: it is wrapped in a
 * div that carries the block props instead, and debug mode (WP_DEBUG) says so on the block.
 *
 * Plain JavaScript on the wp.* globals: hexablock-core ships it without a build, as the inline script of the
 * "hexablock-block-editor" handle (Infrastructure/Editor/EditorRuntime.php).
 */
(function (wp, root) {
    'use strict';

    var el = wp.element.createElement;
    var useEffect = wp.element.useEffect;
    var useMemo = wp.element.useMemo;
    var useState = wp.element.useState;
    var blockEditor = wp.blockEditor;
    var useInnerBlocksProps = blockEditor.useInnerBlocksProps || blockEditor.__experimentalUseInnerBlocksProps;

    /** Class of the inner blocks' wrapper when the tag names none (as on the server). */
    var DEFAULT_CLASS = 'hexablock-inner-blocks';

    /** Shown in debug mode on a block whose view has no single root element. */
    var ROOT_WARNING = 'HexaBlock: this block view must have a single root element, which carries get_block_wrapper_attributes(). It is wrapped in an extra element in the editor until it does.';

    /** Debug mode: EditorRuntime sets it from WP_DEBUG, before this script. */
    function isDebug() {
        return !!(root.hexablock && root.hexablock.debug);
    }

    /** Wait after an attribute change before asking for a new preview. */
    var REFRESH_DELAY = 200;

    /**
     * The tag, self-closing or not. The browser's HTML parser does not know
     * self-closing custom tags: <InnerBlocks /> would swallow what follows it,
     * so the first tag is rewritten to an element with an explicit end.
     */
    var TAG = /<InnerBlocks\b([^>]*?)\s*(?:\/>|>\s*<\/InnerBlocks\s*>)/gi;
    var SLOT = 'hexablock-inner-blocks-slot';

    /** Attribute names the HTML parser lowercased, back to their React props. */
    var PROP_NAMES = {
        'class': 'className',
        classname: 'className',
        'for': 'htmlFor',
        allowedblocks: 'allowedBlocks',
        defaultblock: 'defaultBlock',
        directinsert: 'directInsert',
        prioritizedinserterblocks: 'prioritizedInserterBlocks',
        templatelock: 'templateLock',
        templateinsertupdatesselection: 'templateInsertUpdatesSelection',
        accesskey: 'accessKey',
        autocomplete: 'autoComplete',
        autofocus: 'autoFocus',
        colspan: 'colSpan',
        contenteditable: 'contentEditable',
        crossorigin: 'crossOrigin',
        datetime: 'dateTime',
        enctype: 'encType',
        frameborder: 'frameBorder',
        maxlength: 'maxLength',
        minlength: 'minLength',
        novalidate: 'noValidate',
        readonly: 'readOnly',
        referrerpolicy: 'referrerPolicy',
        rowspan: 'rowSpan',
        srcset: 'srcSet',
        tabindex: 'tabIndex',
        usemap: 'useMap'
    };

    /** HTML attributes whose mere presence means true. */
    var BOOLEAN_PROPS = ['allowFullScreen', 'autoFocus', 'checked', 'controls', 'default', 'defer', 'disabled', 'hidden', 'loop', 'multiple', 'muted', 'noValidate', 'open', 'playsInline', 'readOnly', 'required', 'reversed', 'selected'];

    /** Elements that never have children. */
    var VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    function camelCase(name) {
        return name.replace(/-([a-z])/g, function (match, letter) {
            return letter.toUpperCase();
        });
    }

    function propName(name) {
        if (PROP_NAMES[name]) {
            return PROP_NAMES[name];
        }

        // data-* and aria-* keep their names; SVG's stroke-width and the like
        // become the camelCase React expects.
        return /^(data|aria)-/.test(name) ? name : camelCase(name);
    }

    function styleObject(css) {
        var style = {};

        css.split(';').forEach(function (declaration) {
            var colon = declaration.indexOf(':');

            if (colon < 1) {
                return;
            }

            var property = declaration.slice(0, colon).trim();
            var value = declaration.slice(colon + 1).trim();

            // Custom properties (--x) keep their names.
            style[property.indexOf('--') === 0 ? property : camelCase(property)] = value;
        });

        return style;
    }

    /** A value on the <InnerBlocks> tag: JSON for arrays and objects, booleans for "true"/"false". */
    function slotValue(value) {
        var trimmed = value.trim();

        if (trimmed === 'true' || trimmed === 'false') {
            return trimmed === 'true';
        }

        if (trimmed.charAt(0) === '[' || trimmed.charAt(0) === '{') {
            try {
                return JSON.parse(trimmed);
            } catch (error) {
                // eslint-disable-next-line no-console
                console.warn('HexaBlock: <InnerBlocks> attribute is not valid JSON', value);
            }
        }

        return value;
    }

    function props(element, isSlot, key) {
        var result = { key: key };

        Array.prototype.forEach.call(element.attributes, function (attribute) {
            var name = attribute.name;

            // Event handlers written as strings cannot run as React props.
            if (name.indexOf('on') === 0) {
                return;
            }

            var prop = propName(name);

            if (prop === 'style') {
                result.style = styleObject(attribute.value);
            } else if (isSlot) {
                result[prop] = slotValue(attribute.value);
            } else if (attribute.value === '' && BOOLEAN_PROPS.indexOf(prop) !== -1) {
                result[prop] = true;
            } else {
                result[prop] = attribute.value;
            }
        });

        return result;
    }

    /** The classes of both lists, each once, in order. */
    function mergeClassNames(first, second) {
        var classes = [];

        ((first || '') + ' ' + (second || '')).split(/\s+/).forEach(function (name) {
            if (name !== '' && classes.indexOf(name) === -1) {
                classes.push(name);
            }
        });

        return classes.join(' ');
    }

    /**
     * The props of the view's root element with the block props on top: classes deduplicated, styles merged (the
     * server's CSS string is already an object here; the editor's values win, as they follow unsaved changes first),
     * everything else (ref, id, data-, aria-, tabIndex...) from the block props.
     */
    function mergeProps(serverProps, blockProps) {
        var result = {};

        Object.keys(serverProps).forEach(function (name) {
            result[name] = serverProps[name];
        });

        Object.keys(blockProps).forEach(function (name) {
            if (name === 'className') {
                result.className = mergeClassNames(serverProps.className, blockProps.className);
            } else if (name === 'style') {
                result.style = Object.assign({}, serverProps.style || {}, blockProps.style || {});
            } else {
                result[name] = blockProps[name];
            }
        });

        return result;
    }

    /**
     * Where the view wrote <InnerBlocks />: the editable inner blocks, in the page's wrapper. When the tag is the view's
     * root, the wrapper is the block's element too, and carries the block props.
     */
    function InnerBlocksSlot(slotProps) {
        var wrapperProps = { className: slotProps.className || DEFAULT_CLASS, style: slotProps.style };
        var options = {};

        Object.keys(slotProps).forEach(function (name) {
            if (name !== 'className' && name !== 'style' && name !== 'blockProps') {
                options[name] = slotProps[name];
            }
        });

        if (slotProps.blockProps) {
            wrapperProps = mergeProps(wrapperProps, slotProps.blockProps);
        }

        return el('div', useInnerBlocksProps(wrapperProps, options));
    }

    /** The element for a node; `blockProps`, given for the view's root only, are merged onto it. */
    function toElement(node, key, blockProps) {
        if (node.nodeType === 3) {
            return node.nodeValue;
        }

        if (node.nodeType !== 1) {
            return null;
        }

        var tag = node.nodeName.toLowerCase();

        // A script in a preview would run in the editor: left out.
        if (tag === 'script') {
            return null;
        }

        if (tag === SLOT) {
            var slotProps = props(node, true, key);

            if (blockProps) {
                slotProps.blockProps = blockProps;
            }

            return el(InnerBlocksSlot, slotProps);
        }

        var elementProps = blockProps ? mergeProps(props(node, false, key), blockProps) : props(node, false, key);

        if (tag === 'style') {
            elementProps.dangerouslySetInnerHTML = { __html: node.textContent };

            return el(tag, elementProps);
        }

        if (VOID_ELEMENTS.indexOf(tag) !== -1) {
            return el(tag, elementProps);
        }

        return el.apply(null, [tag, elementProps].concat(toElements(node.childNodes)));
    }

    function toElements(nodes) {
        return Array.prototype.map.call(nodes, function (node, index) {
            return toElement(node, index);
        });
    }

    /**
     * The body of a preview's HTML, the first <InnerBlocks /> marked as the slot of the editable inner blocks. Gutenberg
     * keeps one list of inner blocks per block: any further tag is dropped, as on the page.
     */
    function toBody(html) {
        var isFirst = true;
        var marked = html.replace(TAG, function (match, attributes) {
            if (!isFirst) {
                // eslint-disable-next-line no-console
                console.warn('HexaBlock: a block view holds more than one <InnerBlocks />; only the first is kept.');

                return '';
            }

            isFirst = false;

            return '<' + SLOT + (attributes || '') + '></' + SLOT + '>';
        });
        return new window.DOMParser().parseFromString('<!DOCTYPE html><body>' + marked + '</body>', 'text/html').body;
    }

    /**
     * The single root element of a view, or null when it has none or several. Blank text and comments around it do
     * not count, nor scripts, which the editor leaves out.
     */
    function rootOf(body) {
        var viewRoot = null;

        for (var index = 0; index < body.childNodes.length; index++) {
            var node = body.childNodes[index];

            if (node.nodeType === 8 || (node.nodeType === 3 && node.nodeValue.trim() === '')) {
                continue;
            }

            if (node.nodeType === 1 && node.nodeName.toLowerCase() === 'script') {
                continue;
            }

            if (node.nodeType !== 1 || viewRoot !== null) {
                return null;
            }

            viewRoot = node;
        }

        return viewRoot;
    }

    /**
     * Elements for a preview's HTML, the first <InnerBlocks /> as the editable inner blocks. Given block props, they
     * are merged onto the view's root element; parse() then returns null when the view has no single root.
     */
    function parse(html, blockProps) {
        var body = toBody(html);

        if (!blockProps) {
            return toElements(body.childNodes);
        }

        var viewRoot = rootOf(body);

        return viewRoot ? [toElement(viewRoot, 0, blockProps)] : null;
    }

    /**
     * The post being edited, when there is one: the preview renders in its context. The block renderer route takes an
     * integer post_id, and rejects the whole request otherwise: a template in the site editor ("theme//home") or a
     * widget area has no such ID, and renders without a post.
     */
    function currentPostId(select) {
        var editor = select('core/editor');
        var id = editor && editor.getCurrentPostId ? editor.getCurrentPostId() : null;

        return typeof id === 'number' && id > 0 ? id : null;
    }

    function edit(metadata) {
        function Edit(editProps) {
            var blockProps = blockEditor.useBlockProps();
            var state = useState(null);
            var html = state[0];
            var setHtml = state[1];
            var errorState = useState(null);
            var error = errorState[0];
            var setError = errorState[1];
            var serialized = JSON.stringify(editProps.attributes);
            var postId = wp.data.useSelect(currentPostId, []);

            useEffect(function () {
                var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
                var timer = window.setTimeout(function () {
                    var data = { attributes: editProps.attributes, context: 'edit' };

                    if (postId) {
                        data.post_id = postId;
                    }

                    wp.apiFetch({
                        path: '/wp/v2/block-renderer/' + metadata.name,
                        method: 'POST',
                        data: data,
                        signal: controller ? controller.signal : undefined
                    }).then(function (response) {
                        setError(null);
                        setHtml(response && typeof response.rendered === 'string' ? response.rendered : '');
                    }).catch(function (reason) {
                        if (!reason || reason.name !== 'AbortError') {
                            setError(reason && reason.message ? reason.message : 'Error');
                        }
                    });
                }, html === null ? 0 : REFRESH_DELAY);

                return function () {
                    window.clearTimeout(timer);

                    if (controller) {
                        controller.abort();
                    }
                };
            }, [serialized, postId]);

            var body = useMemo(function () {
                return html === null ? null : toBody(html);
            }, [html]);
            var viewRoot = useMemo(function () {
                return body === null ? null : rootOf(body);
            }, [body]);

            // The error of the last preview wins over an older HTML: the block shows what is wrong now.
            if (error !== null || body === null) {
                return el('div', blockProps, error !== null
                    ? el(wp.components.Notice, { status: 'error', isDismissible: false }, error)
                    : el(wp.components.Spinner));
            }

            // Rebuilt on every render, not memoized: the block props change with the selection, and carry the ref.
            if (viewRoot) {
                return toElement(viewRoot, 0, blockProps);
            }

            var children = toElements(body.childNodes);

            if (isDebug()) {
                children.unshift(el(wp.components.Notice, { key: 'hexablock-root', status: 'warning', isDismissible: false }, ROOT_WARNING));
            }

            return el.apply(null, ['div', blockProps].concat(children));
        }

        Edit.displayName = 'HexaBlockEdit(' + metadata.name + ')';

        return Edit;
    }

    /**
     * Store the inner blocks in the post: the page renders the block from its
     * view, with the inner blocks in place of <InnerBlocks />. A block
     * without inner blocks saves nothing, as with save: () => null.
     */
    function save() {
        return el(blockEditor.InnerBlocks.Content);
    }

    root.hexablock = root.hexablock || {};
    root.hexablock.blocks = {
        edit: edit,
        save: save,
        parse: parse
    };
}(window.wp, window));
