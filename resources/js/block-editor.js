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
 * The server reads the tag's attributes (Domain/Editor/InnerBlocksTag.php) and, in the preview, writes a marker that
 * holds them in place of the tag: the attributes of the inner blocks' wrapper and the options of useInnerBlocksProps.
 * The editor renders that wrapper with those attributes as they are, so the page and the editor get the same one.
 *
 * A view has one root element, which carries get_block_wrapper_attributes() on the page. In the editor, the props of
 * useBlockProps() (its ref, classes, styles, data- and aria- attributes) are merged onto that root, so the editor shows
 * the same markup as the page, with no extra wrapper. Styles, links, meta and scripts beside the root do not count. A
 * view with several roots cannot be merged: it is wrapped in a div that carries the block props, which the elements of
 * the view then no longer repeat, and debug mode (WP_DEBUG) says so on the block.
 *
 * Inline styles are applied as the server wrote them (style.cssText), not through React's style objects, which split
 * data: URLs and drop !important.
 *
 * Plain JavaScript on the wp.* globals: hexablock-core ships it without a build, as the inline script of the
 * "hexablock-block-editor" handle (Infrastructure/Editor/EditorRuntime.php).
 */
(function (wp, root) {
    'use strict';

    var el = wp.element.createElement;
    var useEffect = wp.element.useEffect;
    var useLayoutEffect = wp.element.useLayoutEffect;
    var useMemo = wp.element.useMemo;
    var useRef = wp.element.useRef;
    var useState = wp.element.useState;
    var useMergeRefs = wp.compose.useMergeRefs;
    var blockEditor = wp.blockEditor;
    var useInnerBlocksProps = blockEditor.useInnerBlocksProps || blockEditor.__experimentalUseInnerBlocksProps;

    /** Attribute of the server's marker of the inner blocks (InnerBlocksTag::SLOT_ATTRIBUTE). */
    var SLOT_ATTRIBUTE = 'data-hexablock-slot';

    /** Shown in debug mode on a block whose view has no single root element. */
    var ROOT_WARNING = 'HexaBlock: this block view must have a single root element, which carries get_block_wrapper_attributes(). It is wrapped in an extra element in the editor until it does.';

    /** Shown in debug mode on a block whose view rendered no element. */
    var EMPTY_WARNING = 'HexaBlock: this block view rendered no element: the block shows nothing on the page.';

    /** Elements beside the view's root that do not count as a second root. */
    var BESIDE_ROOT = ['base', 'embed', 'link', 'meta', 'noscript', 'object', 'script', 'style', 'template'];

    /**
     * Elements left out of the editor: a script would run there; base changes every URL of the editor, meta can
     * refresh it, object and embed load active content. The page keeps them.
     */
    var DROPPED_ELEMENTS = ['base', 'embed', 'meta', 'object', 'script'];

    /** Attributes whose value is a URL the editor would load or follow. */
    var URL_ATTRIBUTES = ['action', 'data', 'formaction', 'href', 'poster', 'src', 'xlink:href'];

    var HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    var SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** SVG animations, which can set another attribute of their parent, such as a link's href. */
    var ANIMATIONS = ['animate', 'animatemotion', 'animatetransform', 'discard', 'set'];

    /** The attributes of an animation whose values the animated attribute takes. */
    var ANIMATED_VALUES = ['by', 'from', 'to', 'values'];

    /** The attribute of the marker that carries the token of the preview (InnerBlocksTag::TOKEN_ATTRIBUTE). */
    var TOKEN_ATTRIBUTE = 'data-hexablock-token';

    /** The comment that opens a signed preview, then its token (InnerBlocksTag::TOKEN_COMMENT). */
    var TOKEN_COMMENT = /^hexablock-slot:([a-f0-9]{32})$/;

    /** The preview being rendered: its token, and whether its marker was taken. */
    var slotState = null;

    /** Context keys the block renderer route takes from post_id only, which WordPress checks the permission of. */
    var POST_CONTEXT = ['postId', 'postType'];

    /** Parameter of the preview request that holds the rest of the block's context (RestBlockPreview::CONTEXT_PARAMETER). */
    var CONTEXT_PARAMETER = 'hexablock_context';

    /** Debug mode: EditorRuntime sets it from WP_DEBUG, before this script. */
    function isDebug() {
        return !!(root.hexablock && root.hexablock.debug);
    }

    /** Wait after an attribute change before asking for a new preview. */
    var REFRESH_DELAY = 200;

    /**
     * Attribute names React knows under another name: the HTML ones the parser lowercased, and the SVG ones written
     * with a dash. Any other name is passed as it is (x-data, hx-get, data-*, aria-*), which React writes as it is.
     */
    var PROP_NAMES = {
        'class': 'className',
        classname: 'className',
        'for': 'htmlFor',
        'accept-charset': 'acceptCharset',
        'http-equiv': 'httpEquiv',
        'clip-path': 'clipPath',
        'clip-rule': 'clipRule',
        'fill-opacity': 'fillOpacity',
        'fill-rule': 'fillRule',
        'font-family': 'fontFamily',
        'font-size': 'fontSize',
        'font-weight': 'fontWeight',
        'stop-color': 'stopColor',
        'stop-opacity': 'stopOpacity',
        'stroke-dasharray': 'strokeDasharray',
        'stroke-dashoffset': 'strokeDashoffset',
        'stroke-linecap': 'strokeLinecap',
        'stroke-linejoin': 'strokeLinejoin',
        'stroke-miterlimit': 'strokeMiterlimit',
        'stroke-opacity': 'strokeOpacity',
        'stroke-width': 'strokeWidth',
        'text-anchor': 'textAnchor',
        'xlink:href': 'xlinkHref',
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

    /** Attribute names React reserves: never passed as props (InnerBlocksTag drops them from the wrapper too). */
    var RESERVED = ['ref', 'key', 'children', 'dangerouslysetinnerhtml', 'is'];

    /** HTML attributes whose mere presence means true. */
    var BOOLEAN_PROPS = ['allowFullScreen', 'autoFocus', 'checked', 'controls', 'default', 'defer', 'disabled', 'hidden', 'loop', 'multiple', 'muted', 'noValidate', 'open', 'playsInline', 'readOnly', 'required', 'reversed', 'selected'];

    /** Elements that never have children. */
    var VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** CSS properties whose numbers take no unit, as React reads them. */
    var UNITLESS = ['animationIterationCount', 'aspectRatio', 'columnCount', 'columns', 'flex', 'flexGrow', 'flexShrink', 'fontWeight', 'gridColumn', 'gridRow', 'lineHeight', 'opacity', 'order', 'orphans', 'scale', 'widows', 'zIndex', 'zoom'];

    /** Attribute names React can write (InnerBlocksTag drops the others from the wrapper too, such as @click). */
    var VALID_NAME = /^[A-Za-z_:][-A-Za-z0-9_:.]*$/;

    /**
     * The data: URLs the editor keeps anywhere: raster images (PNG, JPEG, GIF, WebP, AVIF), whose type is followed by
     * its parameters or its data.
     */
    var RASTER_DATA_URL = /^data:image\/(?:png|jpeg|gif|webp|avif)(?:[;,]|$)/;

    /**
     * An SVG image as a data: URL: a document, which can run scripts once a link, a frame or an object opens it. It is
     * kept only where the browser loads it as an image, where no script of it runs (see isImageUrl()).
     */
    var SVG_DATA_URL = /^data:image\/svg\+xml(?:[;,]|$)/;

    /**
     * Whether an attribute of an element holds a URL the browser loads as an image only: the src of an HTML img, the
     * poster of a video, the href of an SVG image (in the SVG namespace only: a MathML image is no SVG image).
     */
    function isImageUrl(tag, namespace, attribute) {
        if (!namespace || namespace === HTML_NAMESPACE) {
            return (tag === 'img' && attribute === 'src') || (tag === 'video' && attribute === 'poster');
        }

        return namespace === SVG_NAMESPACE && tag === 'image' && (attribute === 'href' || attribute === 'xlink:href');
    }

    /**
     * Whether the editor may keep a URL: relative, an anchor, or of the http, https, mailto or tel scheme, or a data:
     * URL of a raster image, or of an SVG image where `isImage` says the URL is loaded as an image. Every blank and
     * control character is left out before the scheme is read, wherever it stands (stricter than a browser, which
     * ignores only tabs and newlines inside the URL: "java script:" is refused too), and the scheme and the type are
     * read in any case.
     */
    function isSafeUrl(value, isImage) {
        var url = String(value).replace(/[\u0000-\u0020\u007f]+/g, '').toLowerCase();
        var scheme = /^([a-z][a-z0-9+.-]*):/.exec(url);

        if (scheme === null) {
            return true;
        }

        return ['http', 'https', 'mailto', 'tel'].indexOf(scheme[1]) !== -1 || RASTER_DATA_URL.test(url)
            || (isImage === true && SVG_DATA_URL.test(url));
    }

    function propName(name) {
        return Object.prototype.hasOwnProperty.call(PROP_NAMES, name) ? PROP_NAMES[name] : name;
    }

    /**
     * The props of an element from its attributes, as [name, value] pairs, and its inline style apart, as CSS text.
     * `tag` and `namespace` name the element, whose attributes may load an image (isImageUrl()); without them, the
     * attributes load no image.
     */
    function toProps(pairs, key, isAnimation, tag, namespace) {
        var props = {};
        var css = '';

        if (key !== undefined) {
            props.key = key;
        }

        pairs.forEach(function (pair) {
            var name = pair[0];
            var value = pair[1];
            var lower = name.toLowerCase();

            // Event handlers written as strings cannot run as React props.
            if (lower.indexOf('on') === 0 || RESERVED.indexOf(lower) !== -1 || !VALID_NAME.test(name)) {
                return;
            }

            // A document in an attribute, or a URL that runs code (javascript:...): not in the editor.
            if (lower === 'srcdoc' || (URL_ATTRIBUTES.indexOf(lower) !== -1 && !isSafeUrl(value, tag !== undefined && isImageUrl(tag, namespace, lower)))) {
                return;
            }

            // What an animation gives the attribute it animates: an unsafe URL there would end in a link.
            if (isAnimation && ANIMATED_VALUES.indexOf(lower) !== -1 && !String(value).split(';').every(function (part) {
                return isSafeUrl(part, false);
            })) {
                return;
            }

            if (lower === 'style') {
                css = value;

                return;
            }

            var prop = propName(name);

            props[prop] = value === '' && BOOLEAN_PROPS.indexOf(prop) !== -1 ? true : value;
        });

        return { props: props, css: css };
    }

    function attributePairs(node) {
        return Array.prototype.map.call(node.attributes, function (attribute) {
            return [attribute.name, attribute.value];
        });
    }

    /**
     * The declarations of CSS text, each with its property (lowercased, unless a custom property) and its text. A ';'
     * inside quotes, parentheses (a data: URL) or a comment does not end a declaration.
     */
    function declarations(css) {
        var result = [];
        var start = 0;
        var depth = 0;
        var quote = null;

        function push(end) {
            var text = css.slice(start, end).trim();
            var colon = text.indexOf(':');

            if (colon > 0) {
                var property = text.slice(0, colon).trim();

                result.push({ property: property.indexOf('--') === 0 ? property : property.toLowerCase(), text: text });
            }
        }

        for (var index = 0; index < css.length; index++) {
            var character = css.charAt(index);

            if (quote !== null) {
                if (character === '\\') {
                    index++;
                } else if (character === quote) {
                    quote = null;
                }
            } else if (character === '"' || character === '\'') {
                quote = character;
            } else if (character === '/' && css.charAt(index + 1) === '*') {
                var end = css.indexOf('*/', index + 2);

                index = end === -1 ? css.length : end + 1;
            } else if (character === '(') {
                depth++;
            } else if (character === ')') {
                depth = Math.max(0, depth - 1);
            } else if (character === ';' && depth === 0) {
                push(index);
                start = index + 1;
            }
        }

        push(css.length);

        return result;
    }

    /** A style object of React (the editor's block props) as CSS text. */
    function styleText(style) {
        return Object.keys(style || {}).filter(function (name) {
            return style[name] !== undefined && style[name] !== null && style[name] !== '' && style[name] !== false;
        }).map(function (name) {
            var value = style[name];
            var property = name.indexOf('--') === 0 ? name : name.replace(/[A-Z]/g, function (letter) {
                return '-' + letter.toLowerCase();
            }).replace(/^ms-/, '-ms-');

            if (typeof value === 'number' && value !== 0 && name.indexOf('--') !== 0 && UNITLESS.indexOf(name) === -1) {
                value = value + 'px';
            }

            return property + ':' + value;
        }).join(';');
    }

    /** CSS texts one after the other: a later declaration wins, as in a single style attribute. */
    function joinCss(first, second) {
        return [first, second].map(function (css) {
            return (css || '').trim().replace(/;+$/, '');
        }).filter(function (css) {
            return css !== '';
        }).join(';');
    }

    /** Says what is wrong with a view, in debug mode only. */
    function warn(message, value) {
        if (isDebug()) {
            // eslint-disable-next-line no-console
            root.console.warn('HexaBlock: ' + message, value);
        }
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
                warn('an <InnerBlocks> attribute is not valid JSON', value);
            }
        }

        return value;
    }

    function isNameList(value) {
        return Array.isArray(value) && value.every(function (item) {
            return typeof item === 'string';
        });
    }

    /** A template: a list of [name, attributes?, inner template?]. */
    function isTemplate(value) {
        return Array.isArray(value) && value.every(function (item) {
            return Array.isArray(item) && typeof item[0] === 'string'
                && (item[1] === undefined || (item[1] !== null && typeof item[1] === 'object' && !Array.isArray(item[1])))
                && (item[2] === undefined || isTemplate(item[2]));
        });
    }

    function isObject(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value);
    }

    /** The forms useInnerBlocksProps accepts for each option a tag may set. */
    var OPTION_FORMS = {
        allowedBlocks: function (value) {
            return value === true || isNameList(value);
        },
        defaultBlock: function (value) {
            return isObject(value) && typeof value.name === 'string';
        },
        directInsert: function (value) {
            return typeof value === 'boolean';
        },
        layout: isObject,
        orientation: function (value) {
            return value === 'horizontal' || value === 'vertical';
        },
        prioritizedInserterBlocks: isNameList,
        renderAppender: function (value) {
            return value === false;
        },
        template: isTemplate,
        templateInsertUpdatesSelection: function (value) {
            return typeof value === 'boolean';
        },
        templateLock: function (value) {
            return value === false || value === 'all' || value === 'insert' || value === 'contentOnly';
        }
    };

    /** The options of the tag in the forms Gutenberg accepts: any other value is left out, with a warning in debug mode. */
    function innerBlocksOptions(options) {
        var result = {};

        Object.keys(options).forEach(function (name) {
            var value = slotValue(String(options[name]));

            if (OPTION_FORMS[name] && OPTION_FORMS[name](value)) {
                result[name] = value;
            } else {
                warn('the <InnerBlocks> option "' + name + '" is left out, its value is not one Gutenberg accepts', options[name]);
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

    /** The block props apart: their ref and style, and the rest. */
    function splitBlockProps(blockProps) {
        var props = {};

        Object.keys(blockProps).forEach(function (name) {
            if (name !== 'ref' && name !== 'style') {
                props[name] = blockProps[name];
            }
        });

        return { props: props, ref: blockProps.ref, css: styleText(blockProps.style) };
    }

    /**
     * The props of the view's root element with the block props on top (their ref and style apart): classes
     * deduplicated, everything else (id, data-, aria-, tabIndex...) from the block props. The root's id gives way to the
     * editor's block-<clientId>, which Gutenberg looks the block up by (drag and drop, multi-selection, layout styles).
     */
    function mergeProps(serverProps, blockProps) {
        var result = {};

        Object.keys(serverProps).forEach(function (name) {
            result[name] = serverProps[name];
        });

        Object.keys(blockProps).forEach(function (name) {
            result[name] = name === 'className' ? mergeClassNames(serverProps.className, blockProps.className) : blockProps[name];
        });

        return result;
    }

    /** Sets the CSS text on the node behind `node` (a ref), as written, once React has rendered it. */
    function useCssText(node, css) {
        useLayoutEffect(function () {
            if (node.current) {
                node.current.style.cssText = css;
            }
        }, [css]);
    }

    /**
     * An element of the view whose inline style is CSS text: the view's own, and the block props' on the root.
     */
    function ViewElement(elementProps) {
        var node = useRef(null);
        var ref = useMergeRefs([node, elementProps.elementRef]);

        useCssText(node, elementProps.css);

        return el.apply(null, [elementProps.tag, Object.assign({}, elementProps.props, { ref: ref })].concat(elementProps.content));
    }

    /**
     * Where the view wrote <InnerBlocks />: the editable inner blocks, in the wrapper whose attributes the server read.
     * When the tag is the view's root, the wrapper is the block's element too, and carries the block props.
     */
    function InnerBlocksSlot(slotProps) {
        var attributes = slotProps.slot.attributes || {};
        var options = slotProps.slot.options || {};
        var wrapper = toProps(Object.keys(attributes).map(function (name) {
            return [name, String(attributes[name])];
        }));
        var props = wrapper.props;
        var css = wrapper.css;
        var blockRef = null;

        if (slotProps.blockProps) {
            var block = splitBlockProps(slotProps.blockProps);

            props = mergeProps(props, block.props);
            css = joinCss(css, block.css);
            blockRef = block.ref;
        }

        var serializedOptions = JSON.stringify(options);
        var innerOptions = useMemo(function () {
            return innerBlocksOptions(options);
        }, [serializedOptions]);
        var node = useRef(null);
        var ref = useMergeRefs([node, blockRef]);

        useCssText(node, css);

        return el('div', useInnerBlocksProps(Object.assign({}, props, { ref: ref }), innerOptions));
    }

    /**
     * Whether an SVG animation targets a link or an event handler of its parent (attributeName="href", "onclick"...):
     * such an animation is left out.
     */
    function isUnsafeAnimation(node) {
        return Array.prototype.some.call(node.attributes, function (attribute) {
            var target = attribute.value.replace(/\s+/g, '').toLowerCase();

            return attribute.name.toLowerCase() === 'attributename'
                && (target === 'href' || target === 'xlink:href' || target.indexOf('on') === 0);
        });
    }

    /**
     * Runs `render` with the token of a preview: the one of the comment that opens it, which the server drew for it.
     * Only the first marker that carries this token becomes the inner blocks; without the comment, none does.
     */
    function withSlotOf(body, render) {
        var first = body.childNodes[0];
        var match = first && first.nodeType === 8 ? TOKEN_COMMENT.exec(first.nodeValue) : null;
        var outer = slotState;

        slotState = { token: match ? match[1] : null, isTaken: false };

        try {
            return render();
        } finally {
            slotState = outer;
        }
    }

    /** The slot of a marker of the preview being rendered, or null for any other innerblocks element. */
    function takeSlot(node) {
        if (!slotState || slotState.isTaken || !slotState.token || node.getAttribute(TOKEN_ATTRIBUTE) !== slotState.token) {
            return null;
        }

        var slot = slotOf(node);

        slotState.isTaken = slot !== null;

        return slot;
    }

    function slotOf(node) {
        if (!node.hasAttribute(SLOT_ATTRIBUTE)) {
            return null;
        }

        try {
            var slot = JSON.parse(node.getAttribute(SLOT_ATTRIBUTE));

            return slot && typeof slot === 'object' ? slot : null;
        } catch (error) {
            return null;
        }
    }

    /** Removes from an element's own classes and style what the fallback wrapper carries already. */
    function without(converted, carried) {
        var props = Object.assign({}, converted.props);

        if (props.className) {
            props.className = props.className.split(/\s+/).filter(function (name) {
                return name !== '' && carried.classes.indexOf(name) === -1;
            }).join(' ');
        }

        var css = declarations(converted.css).filter(function (declaration) {
            return carried.properties.indexOf(declaration.property) === -1;
        }).map(function (declaration) {
            return declaration.text;
        }).join(';');

        return { props: props, css: css };
    }

    /**
     * The element for a node. `blockProps`, given for the view's root only, are merged onto it; `carried`, given for
     * the elements of a view the fallback wrapper holds, lists the classes and style properties it carries already.
     */
    function toElement(node, key, blockProps, carried) {
        if (node.nodeType === 3) {
            return node.nodeValue;
        }

        if (node.nodeType !== 1) {
            return null;
        }

        // An SVG or MathML element keeps the case of its name (linearGradient, foreignObject).
        var isHtml = !node.namespaceURI || node.namespaceURI === HTML_NAMESPACE;
        var tag = isHtml ? node.nodeName.toLowerCase() : node.nodeName;

        if (DROPPED_ELEMENTS.indexOf(tag.toLowerCase()) !== -1) {
            return null;
        }

        if (tag === 'innerblocks') {
            var slot = takeSlot(node);

            return slot ? el(InnerBlocksSlot, { key: key, slot: slot, blockProps: blockProps }) : null;
        }

        var isAnimation = !isHtml && ANIMATIONS.indexOf(tag.toLowerCase()) !== -1;

        if (isAnimation && isUnsafeAnimation(node)) {
            return null;
        }

        var converted = toProps(attributePairs(node), undefined, isAnimation, tag, node.namespaceURI);

        if (carried) {
            converted = without(converted, carried);
        }

        // Nothing of the view is ever set as HTML: React would parse it again, and an SVG style or template, whose
        // text the parser decoded, would become live elements.

        // An HTML style's text, as a text child.
        if (isHtml && tag === 'style') {
            return el(tag, Object.assign({ key: key }, converted.props), node.textContent);
        }

        // An HTML template renders empty: its content is not shown on the page either, and only a script, which does
        // not run in the editor, would use it.
        if (isHtml && tag === 'template') {
            return el(tag, Object.assign({ key: key }, converted.props));
        }

        var content = VOID_ELEMENTS.indexOf(tag) !== -1 ? [] : toElements(node.childNodes);

        if (!blockProps && converted.css === '') {
            return el.apply(null, [tag, Object.assign({ key: key }, converted.props)].concat(content));
        }

        var props = converted.props;
        var css = converted.css;
        var elementRef = null;

        if (blockProps) {
            var block = splitBlockProps(blockProps);

            props = mergeProps(props, block.props);
            css = joinCss(css, block.css);
            elementRef = block.ref;
        }

        return el(ViewElement, { key: key, tag: tag, props: props, css: css, elementRef: elementRef, content: content });
    }

    function toElements(nodes) {
        return Array.prototype.map.call(nodes, function (node, index) {
            return toElement(node, index);
        });
    }

    /** The body of a preview's HTML. */
    function toBody(html) {
        return new root.DOMParser().parseFromString('<!DOCTYPE html><body>' + html + '</body>', 'text/html').body;
    }

    function isBesideRoot(node) {
        return node.nodeType === 8
            || (node.nodeType === 3 && node.nodeValue.trim() === '')
            || (node.nodeType === 1 && BESIDE_ROOT.indexOf(node.nodeName.toLowerCase()) !== -1);
    }

    /**
     * The single root element of a view, or null when it has none or several. Blank text, comments, and the styles,
     * links, meta and scripts around it do not count.
     */
    function rootOf(body) {
        var viewRoot = null;

        for (var index = 0; index < body.childNodes.length; index++) {
            var node = body.childNodes[index];

            if (isBesideRoot(node)) {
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
     * What the block shows for a preview: the view's root with the block props merged onto it, and the styles and links
     * beside it; or, for a view with several roots, a wrapper with the block props around the view's elements, which
     * no longer repeat its classes and styles.
     */
    function render(body, blockProps) {
        return withSlotOf(body, function () {
            return renderBody(body, blockProps);
        });
    }

    function renderBody(body, blockProps) {
        var viewRoot = rootOf(body);

        if (viewRoot) {
            return Array.prototype.map.call(body.childNodes, function (node, index) {
                if (node === viewRoot) {
                    return toElement(node, index, blockProps);
                }

                return node.nodeType === 1 ? toElement(node, index) : null;
            });
        }

        var block = splitBlockProps(blockProps);
        var carried = {
            classes: (block.props.className || '').split(/\s+/).filter(Boolean),
            properties: declarations(block.css).map(function (declaration) {
                return declaration.property;
            })
        };
        var content = Array.prototype.map.call(body.childNodes, function (node, index) {
            return toElement(node, index, null, carried);
        });

        if (isDebug()) {
            var isEmpty = Array.prototype.every.call(body.childNodes, isBesideRoot);

            content.unshift(el(wp.components.Notice, { key: 'hexablock-root', status: 'warning', isDismissible: false }, isEmpty ? EMPTY_WARNING : ROOT_WARNING));
        }

        return el(ViewElement, { key: 'hexablock-wrapper', tag: 'div', props: block.props, css: block.css, elementRef: block.ref, content: content });
    }

    /**
     * Elements for a preview's HTML, the server's marker as the editable inner blocks. Given block props, what the block
     * shows (see render()).
     */
    function parse(html, blockProps) {
        var body = toBody(html);

        return blockProps ? render(body, blockProps) : withSlotOf(body, function () {
            return toElements(body.childNodes);
        });
    }

    function positiveInteger(value) {
        return typeof value === 'number' && value > 0 && Math.floor(value) === value ? value : null;
    }

    /**
     * The data of the preview request. The view renders with the block's post: the postId of its context (a query
     * loop's post), else the post being edited. The block renderer route takes an integer post_id, and rejects the
     * whole request otherwise: a template in the site editor ("theme//home") or a widget area has no such ID, and
     * renders without a post. The rest of the block's context (queryId, query, a parent block's values) goes along.
     */
    function previewData(attributes, context, editedPostId) {
        var data = { attributes: attributes, context: 'edit' };
        var postId = positiveInteger(context && context.postId) || positiveInteger(editedPostId);
        var extra = {};
        var hasExtra = false;

        if (postId) {
            data.post_id = postId;
        }

        Object.keys(context || {}).forEach(function (name) {
            if (POST_CONTEXT.indexOf(name) === -1 && context[name] !== undefined) {
                extra[name] = context[name];
                hasExtra = true;
            }
        });

        if (hasExtra) {
            data[CONTEXT_PARAMETER] = extra;
        }

        return data;
    }

    /**
     * The data of the request to make again when the server refuses the block's post (a 403: a query loop shows a post
     * the user may not edit, which the block renderer route refuses): the same block with the edited post, or null
     * when it would be the same request.
     */
    function fallbackData(attributes, context, editedPostId) {
        var withoutPost = {};

        Object.keys(context || {}).forEach(function (name) {
            if (POST_CONTEXT.indexOf(name) === -1) {
                withoutPost[name] = context[name];
            }
        });

        var data = previewData(attributes, withoutPost, editedPostId);

        return JSON.stringify(data) === JSON.stringify(previewData(attributes, context, editedPostId)) ? null : data;
    }

    function isForbidden(reason) {
        return Boolean(reason && reason.data && reason.data.status === 403);
    }

    /** The post being edited, when there is one. */
    function currentPostId(select) {
        var editor = select('core/editor');

        return editor && editor.getCurrentPostId ? editor.getCurrentPostId() : null;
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
            var editedPostId = wp.data.useSelect(currentPostId, []);
            var request = JSON.stringify({
                data: previewData(editProps.attributes, editProps.context, editedPostId),
                fallback: fallbackData(editProps.attributes, editProps.context, editedPostId)
            });

            useEffect(function () {
                var controller = typeof root.AbortController === 'function' ? new root.AbortController() : null;
                var datas = JSON.parse(request);

                function fetchPreview(data) {
                    return wp.apiFetch({
                        path: '/wp/v2/block-renderer/' + metadata.name,
                        method: 'POST',
                        data: data,
                        signal: controller ? controller.signal : undefined
                    });
                }

                var timer = root.setTimeout(function () {
                    fetchPreview(datas.data).catch(function (reason) {
                        // A post the user may not edit: the block with the edited post rather than an error.
                        if (datas.fallback !== null && isForbidden(reason)) {
                            return fetchPreview(datas.fallback);
                        }

                        throw reason;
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
                    root.clearTimeout(timer);

                    if (controller) {
                        controller.abort();
                    }
                };
            }, [request]);

            var body = useMemo(function () {
                return html === null ? null : toBody(html);
            }, [html]);

            // The error of the last preview wins over an older HTML: the block shows what is wrong now.
            if (error !== null || body === null) {
                return el('div', blockProps, error !== null
                    ? el(wp.components.Notice, { status: 'error', isDismissible: false }, error)
                    : el(wp.components.Spinner));
            }

            // Rebuilt on every render, not memoized: the block props change with the selection, and carry the ref.
            return render(body, blockProps);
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
        parse: parse,
        previewData: previewData,
        fallbackData: fallbackData
    };
}(window.wp, window));
