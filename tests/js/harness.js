'use strict';

/*
 * Runs resources/js/block-editor.js under Node, without a browser and without npm packages:
 *
 * - a small HTML parser stands for the browser's DOMParser (elements, text, comments, raw text elements, void
 *   elements, entities, a template's content apart in template.content, the SVG and MathML namespaces, where style
 *   and template are ordinary elements whose content is markup, and innerHTML; no implied end tags and no moving of
 *   misplaced table content: the HTML of the tests is well-formed);
 * - wp.element is a minimal React: createElement builds plain objects, and mount() renders them to plain nodes, running
 *   components with their hooks, attaching refs, then running layout effects, in React's order. Each prop becomes the
 *   attribute React writes: className as class, strokeWidth as stroke-width, an unknown name as it is, lowercased by
 *   the HTML DOM (xData becomes xdata), a name React rejects dropped. A root (createRoot()) keeps the state of
 *   useState and runs useEffect, with its cleanup, when its dependencies change;
 * - wp.blockEditor.useInnerBlocksProps marks the element it is given, so a test finds the inner blocks' wrapper;
 * - load() can take the timers and apiFetch of a test, to drive the Edit component.
 *
 * What the browser does beyond this (CSS parsing of style.cssText, React's reconciliation) is checked in a real editor.
 */

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SCRIPT = path.join(__dirname, '../../resources/js/block-editor.js');
const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];
const RAW_TEXT = ['script', 'style', 'textarea', 'title'];
/** React props written under another attribute name (react-dom's property table, the names the tests use). */
const REACT_ATTRIBUTES = {
    className: 'class',
    htmlFor: 'for',
    tabIndex: 'tabindex',
    acceptCharset: 'accept-charset',
    httpEquiv: 'http-equiv',
    clipPath: 'clip-path',
    fillRule: 'fill-rule',
    strokeWidth: 'stroke-width',
    strokeLinecap: 'stroke-linecap',
    xlinkHref: 'xlink:href',
};
/** The attribute names React writes; it drops the others, with a warning (react-dom's isAttributeNameSafe). */
const REACT_VALID_NAME = /^[:A-Z_a-z\u00C0-\u00D6\u00D8-\u00F6\u00F8-\u02FF\u0370-\u037D\u037F-\u1FFF\u200C-\u200D\u2070-\u218F\u2C00-\u2FEF\u3001-\uD7FF\uF900-\uFDCF\uFDF0-\uFFFD][:A-Z_a-z\u00C0-\u00D6\u00D8-\u00F6\u00F8-\u02FF\u0370-\u037D\u037F-\u1FFF\u200C-\u200D\u2070-\u218F\u2C00-\u2FEF\u3001-\uD7FF\uF900-\uFDCF\uFDF0-\uFFFD\-.0-9\u00B7\u0300-\u036F\u203F-\u2040]*$/;
const SVG = ['svg', 'path', 'circle', 'g', 'use', 'rect', 'line', 'polyline', 'polygon', 'ellipse', 'text', 'a', 'animate', 'set', 'discard', 'animateMotion', 'animateTransform'];

/** The name of the attribute React writes for a prop on an element, or null when it drops it. */
function attributeName(prop, tag) {
    if (Object.prototype.hasOwnProperty.call(REACT_ATTRIBUTES, prop)) {
        return REACT_ATTRIBUTES[prop];
    }

    if (!REACT_VALID_NAME.test(prop)) {
        return null;
    }

    // React calls setAttribute(prop): the HTML DOM lowercases the name on an HTML element, not on an SVG one.
    return SVG.includes(tag) ? prop : prop.toLowerCase();
}

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'', nbsp: ' ' };

function decode(text) {
    return text.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, (match, entity) => {
        if (entity[0] === '#') {
            return String.fromCodePoint(entity[1].toLowerCase() === 'x' ? parseInt(entity.slice(2), 16) : parseInt(entity.slice(1), 10));
        }

        return ENTITIES[entity.toLowerCase()] ?? match;
    });
}

const HTML_NS = 'http://www.w3.org/1999/xhtml';
const SVG_NS = 'http://www.w3.org/2000/svg';
const MATHML_NS = 'http://www.w3.org/1998/Math/MathML';

/** SVG element names a browser writes in camelCase (the HTML parser's table, the names the tests use). */
const SVG_NAMES = {
    animatemotion: 'animateMotion',
    animatetransform: 'animateTransform',
    clippath: 'clipPath',
    foreignobject: 'foreignObject',
    lineargradient: 'linearGradient',
    radialgradient: 'radialGradient',
    textpath: 'textPath',
};

function escapeText(text) {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\u00a0/g, '&nbsp;');
}

/** A node as innerHTML writes it. */
function serializeNode(node) {
    if (node.nodeType === 3) {
        return node.raw ? node.nodeValue : escapeText(node.nodeValue);
    }

    if (node.nodeType === 8) {
        return '<!--' + node.nodeValue + '-->';
    }

    const name = node.nodeName.toLowerCase();
    const attributes = node.attributes.map((item) => ' ' + item.name + '="' + item.value.replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '"').join('');

    return '<' + name + attributes + '>' + (node.namespaceURI === HTML_NS && VOID.includes(name) ? '' : node.innerHTML + '</' + name + '>');
}

function textNode(value) {
    return { nodeType: 3, nodeName: '#text', nodeValue: value, childNodes: [], get textContent() { return value; } };
}

function element(name, attributes, namespace = HTML_NS) {
    return {
        nodeType: 1,
        // As in a browser: an HTML element's name in capitals, a foreign one as written.
        nodeName: namespace === HTML_NS ? name.toUpperCase() : name,
        namespaceURI: namespace,
        attributes,
        childNodes: [],
        get innerHTML() {
            return this.template !== undefined ? this.template : this.childNodes.map(serializeNode).join('');
        },
        getAttribute(attribute) {
            const found = attributes.find((item) => item.name === attribute);

            return found ? found.value : null;
        },
        hasAttribute(attribute) {
            return attributes.some((item) => item.name === attribute);
        },
        get textContent() {
            return this.childNodes.map((child) => child.nodeType === 8 ? '' : child.textContent).join('');
        },
    };
}

function parseAttributes(source) {
    const attributes = [];
    const pattern = /([^\s"'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g;
    let match;

    while ((match = pattern.exec(source)) !== null) {
        const name = match[1].toLowerCase();

        if (!attributes.some((attribute) => attribute.name === name)) {
            attributes.push({ name, value: decode(match[2] ?? match[3] ?? match[4] ?? '') });
        }
    }

    return attributes;
}

/** Where the template whose content starts at `from` ends: its closing tag, nested templates counted. */
function closingTemplate(html, from) {
    const tags = /<(\/?)template(?=[\s\/>])[^>]*>/gi;
    let depth = 1;
    let match;

    tags.lastIndex = from;

    while ((match = tags.exec(html)) !== null) {
        depth += match[1] === '' ? 1 : -1;

        if (depth === 0) {
            return { start: match.index, after: tags.lastIndex };
        }
    }

    return { start: html.length, after: html.length };
}

/** The body of an HTML document, as DOMParser gives it (without implied end tags). */
function parseHtml(html) {
    const body = element('body', []);
    const stack = [body];
    const tag = /<!--([\s\S]*?)(?:-->|$)|<!doctype[^>]*>|<\/([a-z][^\s\/>]*)\s*>|<([a-z][^\s\/>]*)((?:[^>"']|"[^"]*"|'[^']*')*)>/gi;
    let index = 0;
    let match;
    const top = () => stack[stack.length - 1];

    while ((match = tag.exec(html)) !== null) {
        if (match.index > index) {
            top().childNodes.push(textNode(decode(html.slice(index, match.index))));
        }

        index = tag.lastIndex;

        if (match[1] !== undefined) {
            top().childNodes.push({ nodeType: 8, nodeName: '#comment', nodeValue: match[1], childNodes: [], textContent: match[1] });
        } else if (match[2] !== undefined) {
            const name = match[2].toLowerCase();

            if (name !== 'body' && name !== 'html') {
                const at = stack.map((node) => node.nodeName.toLowerCase()).lastIndexOf(name);

                if (at > 0) {
                    stack.length = at;
                }
            }
        } else if (match[3] !== undefined) {
            const name = match[3].toLowerCase();

            if (name === 'body' || name === 'html') {
                continue;
            }

            const parent = top();
            const namespace = parent.namespaceURI === HTML_NS || parent.nodeName === 'foreignObject'
                ? (name === 'svg' ? SVG_NS : name === 'math' ? MATHML_NS : HTML_NS)
                : parent.namespaceURI;
            const node = element(namespace === SVG_NS ? (SVG_NAMES[name] || name) : name, parseAttributes(match[4]), namespace);

            parent.childNodes.push(node);

            if (namespace !== HTML_NS) {
                // In SVG and MathML, "/>" closes the element; style, template and the rest are ordinary elements.
                if (!/\/\s*$/.test(match[4])) {
                    stack.push(node);
                }
            } else if (name === 'template') {
                // As in a browser: the template's content goes apart, in a fragment, and the element has no children.
                const end = closingTemplate(html, index);

                node.template = html.slice(index, end.start);
                node.content = parseHtml(node.template);
                tag.lastIndex = index = end.after;
            } else if (RAW_TEXT.includes(name)) {
                const end = html.toLowerCase().indexOf('</' + name, index);
                const stop = end === -1 ? html.length : end;

                node.childNodes.push(Object.assign(textNode(html.slice(index, stop)), { raw: true }));
                tag.lastIndex = index = stop;
            } else if (!VOID.includes(name)) {
                // As in HTML, "/>" does not close an element that is not void.
                stack.push(node);
            }
        }
    }

    if (index < html.length) {
        top().childNodes.push(textNode(decode(html.slice(index))));
    }

    return body;
}

class FakeDOMParser {
    parseFromString(html) {
        return { body: parseHtml(html) };
    }
}

/** A minimal React: renders elements to plain nodes, with hooks, refs and layout effects. */
function createReact() {
    let refs = [];
    let layoutEffects = [];
    let passiveEffects = [];
    // The hooks of the root being rendered: their slots by component path, and the component rendering now.
    let slots = null;
    let current = null;

    function slot(initial) {
        if (slots === null || current === null) {
            return { value: initial() };
        }

        const list = slots.get(current.path) || [];

        slots.set(current.path, list);

        if (list.length <= current.index) {
            list.push({ value: initial() });
        }

        return list[current.index++];
    }

    const react = {
        createElement(type, props, ...children) {
            return { type, props: props || {}, children };
        },
        useEffect(effect, deps) {
            const hook = slot(() => ({ deps: undefined, cleanup: null }));
            const changed = hook.value.deps === undefined || deps === undefined
                || deps.length !== hook.value.deps.length || deps.some((dep, index) => !Object.is(dep, hook.value.deps[index]));

            if (changed) {
                passiveEffects.push(() => {
                    if (typeof hook.value.cleanup === 'function') {
                        hook.value.cleanup();
                    }

                    hook.value.deps = deps;
                    hook.value.cleanup = effect();
                });
            }
        },
        useLayoutEffect(effect) {
            layoutEffects.push(effect);
        },
        useMemo(factory) {
            return factory();
        },
        useRef(value = null) {
            return { current: value };
        },
        useState(value) {
            const hook = slot(() => ({ state: value }));
            const owner = react.rendering;

            return [hook.value.state, (next) => {
                hook.value.state = typeof next === 'function' ? next(hook.value.state) : next;

                if (owner) {
                    owner.isDirty = true;
                }
            }];
        },
        useMergeRefs(list) {
            return (node) => list.forEach((ref) => {
                if (typeof ref === 'function') {
                    ref(node);
                } else if (ref) {
                    ref.current = node;
                }
            });
        },
        rendering: null,
    };

    function mountInto(item, parent, path) {
        if (item === null || item === undefined || item === false || item === true) {
            return;
        }

        if (Array.isArray(item)) {
            item.forEach((child, index) => mountInto(child, parent, path + '/' + index));

            return;
        }

        if (typeof item === 'string' || typeof item === 'number') {
            parent.children.push(String(item));

            return;
        }

        if (typeof item.type === 'function') {
            const props = Object.assign({}, item.props);
            const outer = current;

            if (item.children.length > 0) {
                props.children = item.children.length === 1 ? item.children[0] : item.children;
            }

            current = { path: path + ':' + (item.type.displayName || item.type.name), index: 0 };

            const rendered = item.type(props);

            current = outer;
            mountInto(rendered, parent, path + '>');

            return;
        }

        const node = { tag: item.type, attributes: {}, style: { cssText: '' }, children: [] };

        Object.keys(item.props).forEach((name) => {
            const value = item.props[name];

            if (name === 'key' || name === 'children') {
                return;
            }

            if (name === 'ref') {
                refs.push(() => value(node));
            } else if (name === '__innerBlocks') {
                node.innerBlocks = value;
            } else if (name === 'dangerouslySetInnerHTML') {
                node.html = value.__html;
            } else if (name === 'style') {
                node.styleProp = value; // React's style object: the runtime should not use it.
            } else if (value !== false && value !== null && value !== undefined) {
                const attribute = attributeName(name, item.type);

                if (attribute !== null) {
                    node.attributes[attribute] = value === true ? '' : String(value);
                }
            }
        });

        parent.children.push(node);
        mountInto(item.children, node, path + '/c');
        mountInto(item.props.children, node, path + '/p');
    }

    function serialize(node) {
        if (typeof node === 'string') {
            return node;
        }

        const attributes = Object.assign({}, node.attributes);

        if (node.style.cssText !== '') {
            attributes.style = node.style.cssText;
        }

        const result = { tag: node.tag, attributes, children: node.children.map(serialize) };

        if (node.innerBlocks) {
            result.innerBlocks = node.innerBlocks;
        }

        if (node.html !== undefined) {
            result.html = node.html;
        }

        if (node.styleProp !== undefined) {
            result.styleProp = node.styleProp;
        }

        return result;
    }

    function mountWith(elements, hookSlots) {
        const container = { children: [] };

        refs = [];
        layoutEffects = [];
        passiveEffects = [];
        slots = hookSlots;
        mountInto(elements, container, '');
        slots = null;
        refs.forEach((attach) => attach());
        layoutEffects.forEach((effect) => effect());

        // Plain data of this realm: the runtime runs in another context, whose objects have other prototypes.
        return { tree: JSON.parse(JSON.stringify(container.children.map(serialize))), effects: passiveEffects };
    }

    /** Renders elements as React would mount them: the nodes, then the refs, then the layout effects. */
    react.mount = (elements) => mountWith(elements, null).tree;

    /**
     * A root that keeps the state of its components: render() mounts the element, runs the effects whose dependencies
     * changed, and renders again while a state changed; unmount() runs the cleanups.
     */
    react.createRoot = (element) => {
        const hookSlots = new Map();
        const root = { isDirty: true, tree: [] };

        root.render = () => {
            while (root.isDirty) {
                root.isDirty = false;
                react.rendering = root;

                const mounted = mountWith(element, hookSlots);

                root.tree = mounted.tree;
                mounted.effects.forEach((effect) => effect());
                react.rendering = null;
            }

            return root.tree;
        };
        root.unmount = () => hookSlots.forEach((list) => list.forEach((hook) => {
            if (hook.value && typeof hook.value.cleanup === 'function') {
                hook.value.cleanup();
            }
        }));

        return root;
    };

    return react;
}

/** Timers a test moves forward by hand. */
function createClock() {
    let now = 0;
    let timers = [];
    let next = 1;

    return {
        setTimeout(callback, delay = 0) {
            timers.push({ id: next, at: now + delay, callback });

            return next++;
        },
        clearTimeout(id) {
            timers = timers.filter((timer) => timer.id !== id);
        },
        /** Moves the time forward, running the timers that fall due. */
        tick(milliseconds) {
            now += milliseconds;

            const due = timers.filter((timer) => timer.at <= now);

            timers = timers.filter((timer) => timer.at > now);
            due.forEach((timer) => timer.callback());
        },
        get pending() {
            return timers.length;
        },
    };
}

/**
 * An apiFetch a test answers by hand: each call is kept with its options, and settles when the test resolves or
 * rejects it. As window.fetch does, an aborted call rejects with an AbortError.
 */
function createApiFetch() {
    const calls = [];
    const apiFetch = (options) => new Promise((resolve, reject) => {
        const call = { options, resolve, reject, aborted: false };

        calls.push(call);

        if (options.signal) {
            options.signal.addEventListener('abort', () => {
                call.aborted = true;
                reject(Object.assign(new Error('The operation was aborted.'), { name: 'AbortError' }));
            });
        }
    });

    apiFetch.calls = calls;

    return apiFetch;
}

/** Lets the promises of the runtime settle. */
function settle() {
    return new Promise((resolve) => setImmediate(resolve));
}

/** Loads the runtime in a fresh context, with the given debug mode. */
function load({ debug = false, clock = null, apiFetch = null, editedPostId = null, warnings = null } = {}) {
    const react = createReact();
    const window = {
        DOMParser: FakeDOMParser,
        hexablock: { debug },
        setTimeout: clock ? clock.setTimeout : setTimeout,
        clearTimeout: clock ? clock.clearTimeout : clearTimeout,
        AbortController,
        console: warnings ? Object.assign({}, console, { warn: (...args) => warnings.push(args.map(String).join(' ')) }) : console,
        JSON,
        wp: {
            element: react,
            compose: { useMergeRefs: react.useMergeRefs },
            blockEditor: {
                useInnerBlocksProps: (props, options) => Object.assign({}, props, { __innerBlocks: options }),
                useBlockProps: () => ({}),
                InnerBlocks: { Content: 'InnerBlocks.Content' },
            },
            components: { Notice: 'notice', Spinner: 'spinner' },
            data: { useSelect: (selector) => selector(() => ({ getCurrentPostId: () => editedPostId })) },
            apiFetch: apiFetch || (() => Promise.resolve({ rendered: '' })),
        },
    };

    window.window = window;
    vm.runInNewContext(fs.readFileSync(SCRIPT, 'utf8'), window, { filename: SCRIPT });

    return {
        blocks: window.hexablock.blocks,
        /** What the block shows in the editor for a preview's HTML, mounted: a list of nodes. */
        render: (html, blockProps) => react.mount(window.hexablock.blocks.parse(html, blockProps)),
        /** A root holding the Edit component of a block, with the given props. */
        editor: (metadata, props) => react.createRoot(react.createElement(window.hexablock.blocks.edit(metadata), props)),
    };
}

/** The nodes of a tree, depth first. */
function nodes(tree) {
    return (Array.isArray(tree) ? tree : [tree]).flatMap((node) => typeof node === 'string' ? [] : [node, ...nodes(node.children)]);
}

/** The inner blocks' wrapper of a mounted tree. */
function innerBlocks(tree) {
    return nodes(tree).find((node) => node.innerBlocks !== undefined);
}

module.exports = { load, nodes, innerBlocks, parseHtml, createClock, createApiFetch, settle };
