'use strict';

/*
 * Tests of the editor runtime (resources/js/block-editor.js), run by `node --test` from tests/Unit/Editor/EditorRuntimeScriptTest.php.
 * The comparison with the page's HTML, which PHP renders, is in tests/Unit/Editor/EditorParityTest.php.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const harness = require('./harness.js');

const { nodes, innerBlocks, createClock, createApiFetch, settle } = harness;

/** The token of the previews of these tests, which the server draws at random for each preview. */
const TOKEN = 'ab'.repeat(16);

/** The runtime, rendering each HTML as a preview the server signed with TOKEN; raw() renders it as it is. */
function load(options) {
    const runtime = harness.load(options);

    return Object.assign({}, runtime, {
        render: (html, props) => runtime.render('<!--hexablock-slot:' + TOKEN + '-->' + html, props),
        raw: runtime.render,
    });
}

/** The marker the server writes in a preview in place of <InnerBlocks /> (InnerBlocksTag::mark()). */
function slot(attributes, options = {}, token = TOKEN) {
    const json = JSON.stringify({ attributes, options }).replace(/&/g, '&amp;').replace(/"/g, '&quot;');

    return '<InnerBlocks data-hexablock-slot="' + json + '" data-hexablock-token="' + token + '"></InnerBlocks>';
}

/** Block props as useBlockProps() gives them: the editor's classes and id, and the styles of the block supports. */
function blockProps(extra = {}) {
    return Object.assign({
        className: 'block-editor-block-list__block wp-block-acme-card has-background',
        id: 'block-1',
        'data-block': '1',
        tabIndex: 0,
        style: { paddingTop: '12px' },
    }, extra);
}

function classes(tree) {
    return nodes(tree).flatMap((node) => (node.attributes.class || '').split(/\s+/).filter(Boolean));
}

function count(list, value) {
    return list.filter((item) => item === value).length;
}

test('merges the block props onto the root of the view, with its ref', () => {
    let attached = null;
    const tree = load().render('<section class="card wp-block-acme-card" style="padding-top:12px"><h2>T</h2>' + slot({ class: 'card__body' }) + '</section>', blockProps({
        ref: (node) => {
            attached = node;
        },
    }));

    assert.equal(tree.length, 1);
    assert.equal(tree[0].tag, 'section');
    assert.equal(tree[0].attributes.class, 'card wp-block-acme-card block-editor-block-list__block has-background');
    assert.equal(tree[0].attributes['data-block'], '1');
    assert.equal(attached.tag, 'section');
    assert.equal(innerBlocks(tree).attributes.class, 'card__body');
});

test('keeps a data: URL and !important in an inline style, written as CSS text', () => {
    const css = 'background:url(data:image/png;base64,iVBORw0KGgo=);color:red !important';
    const tree = load().render('<section style="' + css + '"><p style="' + css + '">x</p></section>', blockProps());
    const [section, paragraph] = nodes(tree);

    assert.equal(section.attributes.style, css + ';padding-top:12px');
    assert.equal(paragraph.attributes.style, css);
    assert.ok(nodes(tree).every((node) => node.styleProp === undefined), 'no React style object');
});

test('does not count styles, links, meta and scripts beside the root as a second root; meta and scripts are left out', () => {
    const html = '<style>.card{}</style><link rel="stylesheet" href="card.css"><script>run()</script>'
        + '<section class="wp-block-acme-card has-background" style="padding-top:12px">' + slot({ class: 'b' }) + '</section><meta name="x" content="y">';
    const tree = load({ debug: true }).render(html, blockProps());

    assert.deepEqual(tree.map((node) => node.tag), ['style', 'link', 'section']);
    assert.deepEqual(tree[0].children, ['.card{}']);
    assert.equal(count(classes(tree), 'wp-block-acme-card'), 1);
    assert.equal(tree[2].attributes.style, 'padding-top:12px;padding-top:12px', 'the root keeps its own style, then the editor value on top');
    assert.ok(nodes(tree).every((node) => node.tag !== 'notice'), 'no warning');
});

test('wraps a view with several roots without repeating its classes and styles', () => {
    const html = '<section class="card wp-block-acme-card has-background" style="padding-top:12px;background:url(data:a;b)">A</section><aside class="side">B</aside>';
    const tree = load().render(html, blockProps());
    const [wrapper, section, aside] = nodes(tree);

    assert.equal(tree.length, 1);
    assert.equal(wrapper.tag, 'div');
    assert.equal(wrapper.attributes.class, 'block-editor-block-list__block wp-block-acme-card has-background');
    assert.equal(wrapper.attributes.style, 'padding-top:12px');
    assert.equal(section.attributes.class, 'card');
    assert.equal(section.attributes.style, 'background:url(data:a;b)');
    assert.equal(aside.attributes.class, 'side');
    assert.equal(count(classes(tree), 'wp-block-acme-card'), 1);
    assert.equal(count(classes(tree), 'has-background'), 1);
});

test('says a view has several roots in debug mode only', () => {
    const html = '<p>A</p><p>B</p>';

    assert.equal(nodes(load({ debug: true }).render(html, blockProps()))[1].tag, 'notice');
    assert.ok(nodes(load().render(html, blockProps())).every((node) => node.tag !== 'notice'));
});

test('renders the inner blocks wrapper with the attributes the server read, and hands the options over', () => {
    const tree = load().render('<section>' + slot(
        { class: 'grid', style: '--cols:3;background:url(data:x;y)', id: 'list', 'data-columns': '3', 'aria-label': 'Items', hidden: '' },
        { allowedBlocks: '["core/paragraph"]', templateLock: 'all', renderAppender: 'false', orientation: 'horizontal' },
    ) + '</section>', blockProps());
    const wrapper = innerBlocks(tree);

    assert.deepEqual(wrapper.attributes, { class: 'grid', id: 'list', 'data-columns': '3', 'aria-label': 'Items', hidden: '', style: '--cols:3;background:url(data:x;y)' });
    assert.deepEqual(wrapper.innerBlocks, { allowedBlocks: ['core/paragraph'], templateLock: 'all', renderAppender: false, orientation: 'horizontal' });
});

test('merges the block props onto the inner blocks wrapper when it is the root', () => {
    let attached = null;
    const tree = load().render(slot({ class: 'wp-block-acme-card grid', style: 'gap:1rem', id: 'anchor', 'data-x': '1' }), blockProps({
        ref: (node) => {
            attached = node;
        },
    }));

    assert.equal(tree.length, 1);
    assert.equal(tree[0].innerBlocks !== undefined, true);
    assert.equal(tree[0].attributes.class, 'wp-block-acme-card grid block-editor-block-list__block has-background');
    assert.equal(tree[0].attributes.style, 'gap:1rem;padding-top:12px');
    assert.equal(tree[0].attributes['data-x'], '1');
    assert.equal(attached.tag, 'div');
});

test("gives the root the editor's block id and label, which Gutenberg needs; an inner blocks wrapper keeps its own", () => {
    const tree = load().render('<section id="faq" aria-label="FAQ" data-x="1">' + slot({ class: 'b', id: 'faq-items' }) + '</section>', blockProps({ 'aria-label': 'Block: Card' }));

    assert.equal(tree[0].attributes.id, 'block-1');
    assert.equal(tree[0].attributes['aria-label'], 'Block: Card');
    assert.equal(tree[0].attributes['data-x'], '1');
    assert.equal(innerBlocks(tree).attributes.id, 'faq-items');
});

test('drops scripts, event handlers and a tag the server did not mark', () => {
    const tree = load().render('<section onclick="x()"><script>alert(1)</script><innerblocks class="raw"></innerblocks><p>kept</p></section>', blockProps());

    assert.deepEqual(nodes(tree).map((node) => node.tag), ['section', 'p']);
    assert.equal(tree[0].attributes.onclick, undefined);
    assert.equal(innerBlocks(tree), undefined);
});

test('renders the post of the block context, else the edited post', () => {
    const { previewData } = load().blocks;
    const attributes = { title: 'T' };
    const plain = (value) => JSON.parse(JSON.stringify(value));

    assert.deepEqual(plain(previewData(attributes, { postId: 12, postType: 'post', queryId: 3, query: { perPage: 2 } }, 5)), {
        attributes,
        context: 'edit',
        post_id: 12,
        hexablock_context: { queryId: 3, query: { perPage: 2 } },
    });
    assert.deepEqual(plain(previewData(attributes, { postId: 'theme//home', postType: 'wp_template' }, 5)), { attributes, context: 'edit', post_id: 5 });
    assert.deepEqual(plain(previewData(attributes, {}, 'theme//home')), { attributes, context: 'edit' });
    assert.deepEqual(plain(previewData(attributes, undefined, null)), { attributes, context: 'edit' });
    assert.deepEqual(plain(previewData(attributes, { postId: 0 }, 1.5)), { attributes, context: 'edit' });
});

test('writes the attribute names of the view as they are: x-data, hx-get, x-cloak; React names for class and the SVG ones', () => {
    const tree = load().render('<section x-cloak itemscope hx-get="/x" data-a="1"><svg stroke-width="2" viewBox="0 0 1 1"></svg>'
        + slot({ class: 'b', 'x-data': '{a:1}', 'hx-get': '/y', 'x-on:click': 'go()', itemscope: '' }) + '</section>', blockProps());
    const [section, svg] = nodes(tree);

    assert.deepEqual(Object.keys(section.attributes).filter((name) => !['class', 'id', 'tabindex', 'data-block', 'style'].includes(name)), ['x-cloak', 'itemscope', 'hx-get', 'data-a']);
    assert.deepEqual(svg.attributes, { 'stroke-width': '2', viewbox: '0 0 1 1' });
    assert.deepEqual(innerBlocks(tree).attributes, { class: 'b', 'x-data': '{a:1}', 'hx-get': '/y', 'x-on:click': 'go()', itemscope: '' });
});

test('drops an attribute name React cannot write, such as @click', () => {
    const tree = load().render('<section @click="go()" data-a="1"></section>', blockProps());

    assert.equal(tree[0].attributes['@click'], undefined);
    assert.equal(tree[0].attributes['data-a'], '1');
});

test('renders a template empty, its content neither shown nor parsed again, and does not count it as a root', () => {
    const tree = load({ debug: true }).render('<template id="row"><li class="row">x</li></template><section><noscript>No JS</noscript></section><noscript>No JS</noscript>', blockProps());

    assert.deepEqual(tree.map((node) => node.tag), ['template', 'section', 'noscript']);
    assert.equal(tree[0].html, undefined);
    assert.deepEqual(tree[0].children, []);
    assert.deepEqual(tree[0].attributes, { id: 'row' });
    assert.equal(tree[1].attributes.id, 'block-1', 'the section is the root');
    assert.ok(nodes(tree).every((node) => node.tag !== 'notice'), 'no warning');
});

test('says a view rendered no element, rather than that it has several roots', () => {
    const warning = (html) => nodes(load({ debug: true }).render(html, blockProps())).find((node) => node.tag === 'notice');

    assert.match(warning('').children[0], /rendered no element/);
    assert.match(warning('  <!-- nothing --> ').children[0], /rendered no element/);
    assert.match(warning('<style>.a{}</style>').children[0], /rendered no element/);
    assert.match(warning('<p>A</p><p>B</p>').children[0], /single root/);
    assert.equal(nodes(load().render('', blockProps())).find((node) => node.tag === 'notice'), undefined);
});

test('hands over the options Gutenberg accepts and leaves out the others, with a warning in debug mode', () => {
    const valid = {
        allowedBlocks: '["core/paragraph"]', template: '[["core/heading",{"level":2}],["core/group",{},[["core/paragraph"]]]]',
        templateLock: 'contentOnly', renderAppender: 'false', orientation: 'vertical', directInsert: 'true',
        defaultBlock: '{"name":"core/paragraph"}', layout: '{"type":"flex"}', prioritizedInserterBlocks: '["core/image"]',
        templateInsertUpdatesSelection: 'false',
    };
    const invalid = {
        allowedBlocks: '"core/paragraph"', template: 'core/paragraph', templateLock: 'yes', renderAppender: 'true',
        orientation: 'diagonal', directInsert: '1', defaultBlock: '"core/paragraph"', layout: '[]',
        prioritizedInserterBlocks: '[1]', templateInsertUpdatesSelection: 'null',
    };
    const warnings = [];

    assert.deepEqual(innerBlocks(load().render('<section>' + slot({ class: 'b' }, valid) + '</section>', blockProps())).innerBlocks, {
        allowedBlocks: ['core/paragraph'], template: [['core/heading', { level: 2 }], ['core/group', {}, [['core/paragraph']]]],
        templateLock: 'contentOnly', renderAppender: false, orientation: 'vertical', directInsert: true,
        defaultBlock: { name: 'core/paragraph' }, layout: { type: 'flex' }, prioritizedInserterBlocks: ['core/image'],
        templateInsertUpdatesSelection: false,
    });
    assert.deepEqual(innerBlocks(load({ debug: true, warnings }).render('<section>' + slot({ class: 'b' }, invalid) + '</section>', blockProps())).innerBlocks, {});
    assert.equal(warnings.length, 10);
    assert.match(warnings[0], /option "allowedBlocks"/);
    assert.deepEqual(innerBlocks(load().render('<section>' + slot({ class: 'b' }, { allowedBlocks: 'true', templateLock: 'false' }) + '</section>', blockProps())).innerBlocks, { allowedBlocks: true, templateLock: false });

    const quiet = [];

    load({ warnings: quiet }).render('<section>' + slot({ class: 'b' }, invalid) + '</section>', blockProps());
    assert.deepEqual(quiet, [], 'no warning without debug mode');
});

/** The Edit component of acme/card in a root, with a clock and an apiFetch the test drives. */
function editor(props = {}, options = {}) {
    const clock = createClock();
    const apiFetch = createApiFetch();
    const runtime = load(Object.assign({ clock, apiFetch, editedPostId: 5 }, options));
    const root = runtime.editor({ name: 'acme/card' }, Object.assign({ attributes: { title: 'T' }, context: {} }, props));

    return { clock, apiFetch, root };
}

test('shows a spinner, then asks the block renderer route for the preview at once, and shows it', async () => {
    const { clock, apiFetch, root } = editor();

    assert.equal(nodes(root.render())[1].tag, 'spinner');
    assert.equal(apiFetch.calls.length, 0);
    clock.tick(0);
    assert.equal(apiFetch.calls.length, 1);
    assert.deepEqual(JSON.parse(JSON.stringify(apiFetch.calls[0].options.data)), { attributes: { title: 'T' }, context: 'edit', post_id: 5 });
    assert.equal(apiFetch.calls[0].options.path, '/wp/v2/block-renderer/acme/card');
    assert.equal(apiFetch.calls[0].options.method, 'POST');

    apiFetch.calls[0].resolve({ rendered: '<section class="card"><h2>T</h2></section>' });
    await settle();

    const tree = root.render();

    assert.equal(tree[0].tag, 'section');
    assert.equal(tree[0].children[0].children[0], 'T');
});

test('waits 200 ms after a change before asking again, and aborts the request it replaces', async () => {
    const clock = createClock();
    const apiFetch = createApiFetch();
    const runtime = load({ clock, apiFetch, editedPostId: 5 });
    const props = { attributes: { title: 'A' }, context: {} };
    const root = runtime.editor({ name: 'acme/card' }, props);

    root.render();
    clock.tick(0);
    apiFetch.calls[0].resolve({ rendered: '<p>A</p>' });
    await settle();
    root.render();

    props.attributes = { title: 'B' };
    root.isDirty = true;
    root.render();
    clock.tick(199);
    assert.equal(apiFetch.calls.length, 1, 'not before 200 ms');
    clock.tick(1);
    assert.equal(apiFetch.calls.length, 2);

    props.attributes = { title: 'C' };
    root.isDirty = true;
    root.render();
    assert.equal(apiFetch.calls[1].aborted, true, 'the older request is aborted');
    await settle();
    assert.equal(nodes(root.render()).some((node) => node.tag === 'notice'), false, 'an abort is not an error');
    clock.tick(200);
    apiFetch.calls[2].resolve({ rendered: '<p>C</p>' });
    await settle();
    assert.equal(root.render()[0].children[0], 'C');

    root.unmount();
    assert.equal(clock.pending, 0);
});

test('shows the error of the last request, over an older preview', async () => {
    const { clock, apiFetch, root } = editor();

    root.render();
    clock.tick(0);
    apiFetch.calls[0].reject({ message: 'The view failed.', data: { status: 500 } });
    await settle();

    const notice = nodes(root.render()).find((node) => node.tag === 'notice');

    assert.equal(notice.attributes.status, 'error');
    assert.equal(notice.children[0], 'The view failed.');
    assert.equal(apiFetch.calls.length, 1, 'a 500 is not asked again');
});

test('asks again with the edited post when the server refuses the post of the context (403)', async () => {
    const { clock, apiFetch, root } = editor({ context: { postId: 12, postType: 'post', queryId: 3 } });

    root.render();
    clock.tick(0);
    assert.equal(apiFetch.calls[0].options.data.post_id, 12);
    apiFetch.calls[0].reject({ code: 'block_cannot_read', message: 'Sorry, you are not allowed to read blocks of this post.', data: { status: 403 } });
    await settle();

    assert.equal(apiFetch.calls.length, 2);
    assert.deepEqual(JSON.parse(JSON.stringify(apiFetch.calls[1].options.data)), { attributes: { title: 'T' }, context: 'edit', post_id: 5, hexablock_context: { queryId: 3 } });
    apiFetch.calls[1].resolve({ rendered: '<p>edited post</p>' });
    await settle();
    assert.equal(root.render()[0].children[0], 'edited post');
});

test('shows the 403 when the request already used the edited post', async () => {
    const { clock, apiFetch, root } = editor({ context: { postId: 5 } });

    root.render();
    clock.tick(0);
    apiFetch.calls[0].reject({ message: 'Forbidden', data: { status: 403 } });
    await settle();

    assert.equal(apiFetch.calls.length, 1);
    assert.equal(nodes(root.render()).find((node) => node.tag === 'notice').children[0], 'Forbidden');
});

/** Whether a mounted tree sets HTML from the view anywhere (dangerouslySetInnerHTML), or keeps an event handler. */
function unsafeNodes(tree) {
    return nodes(tree).filter((node) => node.html !== undefined || Object.keys(node.attributes).some((name) => /^on/i.test(name)));
}

test('renders the text of a style in SVG as text: an escaped value of the view never becomes markup in the editor', () => {
    // What <svg><style>.a{fill:<?= esc_html($color) ?>}</style></svg> writes for the colour "red}</style><image href=x onerror=…>".
    const html = '<section><svg><style>.a{fill:red}&lt;/style&gt;&lt;image href=x onerror=go()&gt;}</style></svg></section>';
    const tree = load().render(html, blockProps());
    const style = nodes(tree).find((node) => node.tag === 'style');

    assert.deepEqual(unsafeNodes(tree), []);
    assert.deepEqual(style.children, ['.a{fill:red}</style><image href=x onerror=go()>}']);
    assert.equal(nodes(tree).some((node) => node.tag === 'image'), false);
});

test('renders a template in SVG as an ordinary element, its handlers dropped', () => {
    const tree = load().render('<section><svg><template><image href="y" onerror="go()"></image></template></svg></section>', blockProps());

    assert.deepEqual(unsafeNodes(tree), []);
    assert.deepEqual(nodes(tree).map((node) => node.tag), ['section', 'svg', 'template', 'image']);
    assert.deepEqual(nodes(tree)[3].attributes, { href: 'y' });
});

test('renders an HTML style as a text child, never as HTML', () => {
    const tree = load().render('<style>.a::after{content:"</p><img src=x onerror=go()>"}</style><section></section>', blockProps());

    assert.deepEqual(unsafeNodes(tree), []);
    assert.deepEqual(tree[0].children, ['.a::after{content:"</p><img src=x onerror=go()>"}']);
});

test('keeps URLs of the safe schemes only, and drops srcdoc', () => {
    const links = ['https://example.com/a', 'http://example.com', '/relative', 'page.html', '#anchor', '?q=1', 'mailto:a@b.c', 'tel:+331', 'data:image/png;base64,iVBO', '//cdn.example.com/x.css'];
    const unsafe = ['javascript:go()', ' JavaScript:go()', 'java\tscript:go()', 'java&#10;script:go()', 'data:text/html,<script>go()</script>', 'vbscript:go()', 'data:image', 'blob:https://example.com/1', 'java script:go()'];
    const html = '<section>' + links.map((url) => '<a href="' + url + '">k</a>').join('') + unsafe.map((url) => '<a class="bad" href="' + url + '">u</a>').join('')
        + '<iframe srcdoc="<script>go()</script>" src="javascript:go()"></iframe><form action="javascript:go()"><button formaction="javascript:go()">b</button></form>'
        + '<img src="javascript:go()" alt="i"><video poster="javascript:go()"></video><svg><a xlink:href="javascript:go()">s</a><use href="#ok"></use></svg>'
        + slot({ class: 'b', 'data-href': 'javascript:kept-as-data' }) + '</section>';
    const all = nodes(load().render(html, blockProps()));

    assert.deepEqual(all.filter((node) => node.tag === 'a' && node.attributes.class !== 'bad' && node.children[0] === 'k').map((node) => node.attributes.href), links);
    assert.deepEqual(all.filter((node) => node.attributes.class === 'bad').map((node) => node.attributes.href), unsafe.map(() => undefined));
    ['iframe', 'form', 'button', 'img', 'video'].forEach((tag) => {
        const attributes = all.find((node) => node.tag === tag).attributes;

        assert.deepEqual(Object.keys(attributes).filter((name) => ['srcdoc', 'src', 'action', 'formaction', 'poster'].includes(name)), [], tag);
    });
    assert.equal(all.find((node) => node.tag === 'img').attributes.alt, 'i');
    assert.equal(all.find((node) => node.tag === 'a' && node.children[0] === 's').attributes['xlink:href'], undefined);
    assert.equal(all.find((node) => node.tag === 'use').attributes.href, '#ok');
    assert.equal(innerBlocks(all).attributes['data-href'], 'javascript:kept-as-data');
});

test('drops the URLs of unsafe schemes from the inner blocks wrapper too', () => {
    const tree = load().render('<section>' + slot({ class: 'b', href: 'javascript:go()', src: 'https://ok' }) + '</section>', blockProps());

    assert.deepEqual(innerBlocks(tree).attributes, { class: 'b', src: 'https://ok' });
});

test('drops base, meta, object and embed from the editor, and does not count them as a root', () => {
    const tree = load({ debug: true }).render('<base href="https://evil.example/"><meta http-equiv="refresh" content="0;url=https://evil.example">'
        + '<section><object data="https://evil.example/x.swf"><p>fallback</p></object><embed src="https://evil.example/x"></section>', blockProps());

    assert.deepEqual(nodes(tree).map((node) => node.tag), ['section']);
});

test('takes only the marker that carries the token of the preview, once, and drops any other', () => {
    const forged = slot({ class: 'forged' }, { templateLock: 'all', template: '[["core/html",{"content":"<img src=x onerror=go()>"}]]' }, 'ffffffffffffffffffffffffffffffff');
    const runtime = load();

    assert.equal(innerBlocks(runtime.render('<section>' + forged + slot({ class: 'real' }) + '</section>', blockProps())).attributes.class, 'real');
    assert.deepEqual(nodes(runtime.render('<section>' + slot({ class: 'real' }) + slot({ class: 'again' }) + '</section>', blockProps())).filter((node) => node.innerBlocks).map((node) => node.attributes.class), ['real']);
    assert.equal(innerBlocks(runtime.raw('<section>' + slot({ class: 'real' }) + '</section>', blockProps())), undefined, 'no token comment');
    assert.equal(innerBlocks(runtime.raw('<section><!--hexablock-slot:' + TOKEN + '-->' + slot({ class: 'real' }) + '</section>', blockProps())), undefined, 'the comment must open the preview');
    assert.equal(innerBlocks(runtime.render('<section>' + slot({ class: 'real' }, {}, '') + '</section>', blockProps())), undefined, 'an empty token');
    assert.deepEqual(nodes(runtime.render('<section>' + forged + '</section>', blockProps())).map((node) => node.tag), ['section']);
});

test('drops an SVG animation that sets a link or an event handler, and URLs of unsafe schemes in animated values', () => {
    const html = '<section><svg>'
        + '<a href="#" id="a1"><set attributeName="href" to="javascript:go()"></set><rect></rect></a>'
        + '<a href="#" id="a2"><animate attributeName=" xlink:HREF " values="#;javascript:go()"></animate></a>'
        + '<a href="#" id="a3"><animate attributeName="href" to="&#x6A;avascript:go()" dur="1s"></animate></a>'
        + '<rect id="r1"><set attributeName="onclick" to="go()"></set><animateTransform attributeName="transform" type="rotate" from="0" to="90"></animateTransform></rect>'
        + '<discard attributeName="onbegin"></discard><animateMotion attributeName="href" by="x"></animateMotion>'
        + '<rect id="r2"><animate attributeName="fill" from="javascript:go()" to="red" by="data:text/html,x" values="red;javascript:go();blue"></animate></rect>'
        + '</svg></section>';
    const all = nodes(load().render(html, blockProps()));

    assert.deepEqual(all.map((node) => node.tag), ['section', 'svg', 'a', 'rect', 'a', 'a', 'rect', 'animateTransform', 'rect', 'animate']);
    assert.deepEqual(all.find((node) => node.tag === 'animateTransform').attributes, { attributename: 'transform', type: 'rotate', from: '0', to: '90' });
    assert.deepEqual(all.find((node) => node.tag === 'animate').attributes, { attributename: 'fill', to: 'red' });
});

test('keeps data: URLs of raster images only, whatever their case, on links, frames and animated values', () => {
    const png = 'data:image/png;base64,iVBORw0KGgo=';
    const kept = [png, 'DATA:IMAGE/PNG;base64,iVBO', 'data:image/jpeg;base64,/9j/', 'data:image/gif,GIF89a', 'data:image/webp;base64,UklG', 'data:Image/Avif;base64,AAAA', ' data:image/png,x'];
    const dropped = ['data:image/svg+xml;base64,PHN2Zz4=', 'data:image/svg+xml,<svg onload=go()></svg>', 'DATA:IMAGE/SVG+XML,<svg/>', 'data:image/png+xml,x',
        'data:image/pngx,x', 'data:image/x-icon,x', 'data:,x', 'data:text/html,<script>go()</script>', 'data:application/pdf,x', 'data:image/svg&#43;xml,<svg/>'];
    const html = '<section>' + kept.map((url) => '<a class="kept" href="' + url + '">k</a>').join('')
        + dropped.map((url) => '<a class="dropped" href="' + url + '">d</a>').join('')
        + '<iframe class="kept" src="' + png + '"></iframe><iframe class="dropped" src="data:image/svg+xml,<svg/>"></iframe>'
        + '<svg><rect id="r1"><animate attributeName="fill" from="' + png + '" to="data:image/svg+xml,<svg/>" values="red;' + png + '"></animate></rect>'
        + '<rect id="r2"><animate attributeName="fill" values="red;data:image/svg+xml;base64,PHN2Zz4=" by="data:image/gif,x"></animate></rect></svg></section>';
    const all = nodes(load().render(html, blockProps()));

    assert.deepEqual(all.filter((node) => node.tag === 'a' && node.attributes.class === 'kept').map((node) => node.attributes.href), kept);
    assert.deepEqual(all.filter((node) => node.tag === 'a' && node.attributes.class === 'dropped').map((node) => node.attributes.href), dropped.map(() => undefined));
    assert.deepEqual(all.filter((node) => node.tag === 'iframe').map((node) => node.attributes.src), [png, undefined]);
    assert.deepEqual(all.filter((node) => node.tag === 'animate').map((node) => node.attributes), [
        { attributename: 'fill', from: png, values: 'red;' + png },
        { attributename: 'fill', by: 'data:image/gif,x' },
    ]);
});

test('keeps an SVG data: URL where the browser loads it as an image only: img src, video poster, SVG image href', () => {
    const svg = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E';
    const base64 = 'DATA:IMAGE/SVG+XML;base64,PHN2Zz4=';
    const kept = '<img id="k1" src="' + svg + '" alt=""><img id="k2" src="' + base64 + '" alt=""><video id="k3" poster="' + svg + '"></video>'
        + '<svg><image id="k4" href="' + svg + '"></image><image id="k5" xlink:href="' + base64 + '"></image></svg>';
    const dropped = '<a id="d1" href="' + svg + '">a</a><map><area id="d2" href="' + svg + '"></map><iframe id="d3" src="' + svg + '"></iframe>'
        + '<form id="d4" action="' + svg + '"><button id="d5" formaction="' + svg + '">b</button><input id="d6" type="image" src="' + svg + '"></form>'
        + '<video id="d7" src="' + svg + '"><source id="d8" src="' + svg + '"></video><audio id="d9" src="' + svg + '"></audio>'
        + '<img id="d10" src="data:text/html,x" alt=""><video id="d11" poster="data:text/html,x"></video>'
        + '<svg><a id="d12" href="' + svg + '"><text>t</text></a><use id="d13" href="' + svg + '"></use><image id="d14" href="data:text/html,x"></image>'
        + '<rect id="d15"><animate attributeName="fill" to="' + svg + '" values="red;' + svg + '"></animate></rect></svg>'
        + '<math><image id="d16" href="' + svg + '"></image></math>';
    const all = nodes(load().render('<section>' + kept + dropped + '<object data="' + svg + '"></object><embed src="' + svg + '"></section>', blockProps()));
    const url = (id) => {
        const attributes = all.find((node) => node.attributes.id === id).attributes;

        return attributes.src || attributes.href || attributes['xlink:href'] || attributes.poster || attributes.action || attributes.formaction;
    };

    assert.deepEqual(['k1', 'k2', 'k3', 'k4', 'k5'].map(url), [svg, base64, svg, svg, base64]);
    assert.deepEqual(['d1', 'd2', 'd3', 'd4', 'd5', 'd6', 'd7', 'd8', 'd9', 'd10', 'd11', 'd12', 'd13', 'd14', 'd16'].map(url), Array(15).fill(undefined));
    assert.deepEqual(all.find((node) => node.tag === 'animate').attributes, { attributename: 'fill' });
    assert.deepEqual(all.filter((node) => ['object', 'embed'].includes(node.tag)), []);
});

test('gives a signed marker its options and its style, never a handler or an unsafe URL, even when its tag was forged by the view', () => {
    const tree = load().render('<section>' + slot(
        { class: 'forged', style: 'color:red', onclick: 'go()', ONMOUSEOVER: 'go()', href: 'javascript:go()', src: 'data:image/svg+xml,<svg/>' },
        { template: '[["core/heading"]]', allowedBlocks: '["core/heading"]' },
    ) + '</section>', blockProps());

    assert.deepEqual(innerBlocks(tree).attributes, { class: 'forged', style: 'color:red' });
    assert.deepEqual(innerBlocks(tree).innerBlocks, { template: [['core/heading']], allowedBlocks: ['core/heading'] });
    assert.deepEqual(nodes(tree).map((node) => node.tag), ['section', 'div']);
});
