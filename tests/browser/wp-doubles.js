/*
 * Doubles of the wp.* globals the editor runtime (resources/js/block-editor.js) uses, for tests/browser/runtime.html.
 *
 * wp.element renders to the real DOM of the browser, and writes every prop it is given as an attribute, with
 * setAttribute(), where React would refuse some (a string event handler, a javascript: URL in React 19): what the
 * runtime hands React is what the page gets, so an unsafe attribute the runtime let through would show here. Hooks run
 * once per render, in React's order: the nodes, then the refs, then the layout effects. Effects that wait for a request
 * (useEffect) do not run: the tests render previews, not the Edit component.
 *
 * wp.blockEditor.useInnerBlocksProps marks the element it is given (data-test-inner-blocks, with its options as JSON),
 * so a test finds the inner blocks' wrapper.
 */
(function (root) {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg';
    var MATHML = 'http://www.w3.org/1998/Math/MathML';
    var XLINK = 'http://www.w3.org/1999/xlink';

    /** Attribute names of the React props the runtime writes under another name (react-dom's property table). */
    var ATTRIBUTES = {
        className: 'class',
        htmlFor: 'for',
        acceptCharset: 'accept-charset',
        httpEquiv: 'http-equiv',
        clipPath: 'clip-path',
        clipRule: 'clip-rule',
        fillOpacity: 'fill-opacity',
        fillRule: 'fill-rule',
        fontFamily: 'font-family',
        fontSize: 'font-size',
        fontWeight: 'font-weight',
        stopColor: 'stop-color',
        stopOpacity: 'stop-opacity',
        strokeDasharray: 'stroke-dasharray',
        strokeDashoffset: 'stroke-dashoffset',
        strokeLinecap: 'stroke-linecap',
        strokeLinejoin: 'stroke-linejoin',
        strokeMiterlimit: 'stroke-miterlimit',
        strokeOpacity: 'stroke-opacity',
        strokeWidth: 'stroke-width',
        textAnchor: 'text-anchor',
        xlinkHref: 'xlink:href',
        tabIndex: 'tabindex'
    };

    var refs = [];
    var layoutEffects = [];

    function createElement(type, props) {
        var children = Array.prototype.slice.call(arguments, 2);

        return { type: type, props: Object.assign({}, props || {}, children.length ? { children: children } : {}) };
    }

    function namespaceOf(tag, parentNamespace) {
        if (tag === 'svg') {
            return SVG;
        }

        if (tag === 'math') {
            return MATHML;
        }

        return parentNamespace;
    }

    function childNamespace(node) {
        return node.namespaceURI === SVG && node.localName === 'foreignObject' ? null : (node.namespaceURI === SVG || node.namespaceURI === MATHML ? node.namespaceURI : null);
    }

    function setAttribute(node, name, value) {
        if (value === null || value === undefined || value === false) {
            return;
        }

        var attribute = Object.prototype.hasOwnProperty.call(ATTRIBUTES, name) ? ATTRIBUTES[name] : name;
        var text = value === true ? '' : String(value);

        if (attribute === 'xlink:href') {
            node.setAttributeNS(XLINK, attribute, text);
        } else {
            node.setAttribute(attribute, text);
        }
    }

    function attachRef(ref, node) {
        if (typeof ref === 'function') {
            ref(node);
        } else if (ref) {
            ref.current = node;
        }
    }

    function mount(item, parent, namespace) {
        if (item === null || item === undefined || item === false || item === true) {
            return;
        }

        if (Array.isArray(item)) {
            item.forEach(function (child) {
                mount(child, parent, namespace);
            });

            return;
        }

        if (typeof item === 'string' || typeof item === 'number') {
            parent.appendChild(document.createTextNode(String(item)));

            return;
        }

        if (typeof item.type === 'function') {
            mount(item.type(item.props), parent, namespace);

            return;
        }

        var tag = item.type;
        var ns = namespaceOf(tag, namespace);
        var node = ns ? document.createElementNS(ns, tag) : document.createElement(tag);

        Object.keys(item.props).forEach(function (name) {
            if (name !== 'children' && name !== 'key' && name !== 'ref') {
                setAttribute(node, name, item.props[name]);
            }
        });

        parent.appendChild(node);

        if (item.props.ref) {
            refs.push(function () {
                attachRef(item.props.ref, node);
            });
        }

        mount(item.props.children, node, childNamespace(node));
    }

    /** Renders elements into a container, as React mounts them. */
    function render(elements, container) {
        refs = [];
        layoutEffects = [];
        mount(elements, container, null);
        refs.forEach(function (attach) {
            attach();
        });
        layoutEffects.forEach(function (effect) {
            effect();
        });
    }

    root.wp = {
        element: {
            createElement: createElement,
            useEffect: function () {},
            useLayoutEffect: function (effect) {
                layoutEffects.push(effect);
            },
            useMemo: function (factory) {
                return factory();
            },
            useRef: function (value) {
                return { current: value === undefined ? null : value };
            },
            useState: function (value) {
                return [value, function () {}];
            }
        },
        compose: {
            useMergeRefs: function (list) {
                return function (node) {
                    list.forEach(function (ref) {
                        attachRef(ref, node);
                    });
                };
            }
        },
        blockEditor: {
            useBlockProps: function () {
                return {};
            },
            useInnerBlocksProps: function (props, options) {
                return Object.assign({}, props, { 'data-test-inner-blocks': JSON.stringify(options || {}) });
            },
            InnerBlocks: { Content: function () {
                return null;
            } }
        },
        components: {
            Notice: function (props) {
                return createElement('div', { className: 'components-notice' }, props.children);
            },
            Spinner: function () {
                return createElement('span', { className: 'components-spinner' });
            }
        },
        data: {
            useSelect: function () {
                return null;
            }
        },
        apiFetch: function () {
            return new Promise(function () {});
        }
    };

    /** Renders a preview's HTML as the editor shows it, into a new container of the page, and returns that container. */
    root.renderPreview = function (html, blockProps) {
        var container = document.createElement('div');

        container.className = 'test-preview';
        document.body.appendChild(container);
        render(root.hexablock.blocks.parse(html, blockProps), container);

        return container;
    };
}(window));
