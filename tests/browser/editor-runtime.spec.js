// @ts-check
'use strict';

/*
 * The sanitizing rules of the editor runtime (resources/js/block-editor.js), in a real browser: its HTML parser, its DOM,
 * its links, frames and SVG animations. The page (runtime.html) loads the runtime on doubles of the wp.* globals
 * (wp-doubles.js), which write every prop the runtime hands them as an attribute: what the runtime lets through, the
 * page gets. A payload calls go(), which counts its calls: a test checks that nothing called it, after loading,
 * animating and clicking what could run it. Controls render the same payloads as plain HTML, to show they do run.
 *
 * The tests of tests/js run the same runtime under Node, with a small parser and a React double.
 */
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test, expect } = require('@playwright/test');

const PAGE = pathToFileURL(path.join(__dirname, 'runtime.html')).href;

/** The token of the previews of these tests, which the server draws at random for each preview. */
const TOKEN = 'cd'.repeat(16);

/** Attributes whose value is a URL the editor would load or follow (block-editor.js, URL_ATTRIBUTES). */
const URL_ATTRIBUTES = ['action', 'data', 'formaction', 'href', 'poster', 'src', 'xlink:href'];

/** The marker the server writes in place of <InnerBlocks /> (InnerBlocksTag::mark()). */
function slot(attributes, options = {}, token = TOKEN) {
    const json = JSON.stringify({ attributes, options }).replace(/&/g, '&amp;').replace(/"/g, '&quot;');

    return '<InnerBlocks data-hexablock-slot="' + json + '" data-hexablock-token="' + token + '"></InnerBlocks>';
}

test.beforeEach(async ({ page }) => {
    await page.goto(PAGE);
    await page.evaluate(() => {
        window.calls = 0;
        window.go = () => {
            window.calls++;
        };
    });
});

/**
 * Renders the HTML of a preview the server signed, as the editor shows it (or, for a control, as plain HTML), then
 * waits for what could run on its own (an image that fails, a frame that loads, an animation that ends), clicks and
 * hovers every element but buttons (a form without an action would submit to the page and leave it), and waits again.
 *
 * @returns {Promise<{calls: number, elements: Array<{tag: string, attributes: Record<string, string>}>, text: string}>}
 */
async function preview(page, html, { plain = false, click = true } = {}) {
    return page.evaluate(async ({ html, plain, click, token }) => {
        const source = '<!--hexablock-slot:' + token + '-->' + html;
        let container;

        if (plain) {
            container = document.createElement('div');
            document.body.appendChild(container);
            // The control: the browser renders the HTML itself, which the runtime never lets it do.
            container.innerHTML = source;
        } else {
            container = window.renderPreview(source, { className: 'wp-block-acme-card', id: 'block-1' });
        }

        await new Promise((resolve) => setTimeout(resolve, 300));

        container.querySelectorAll(click ? ':not(button)' : ':not(*)').forEach((node) => {
            node.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
            node.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
        });

        await new Promise((resolve) => setTimeout(resolve, 300));

        const elements = Array.from(container.querySelectorAll('*')).map((node) => ({
            tag: node.localName,
            attributes: Object.fromEntries(Array.from(node.attributes).map((attribute) => [attribute.name, attribute.value])),
        }));

        return { calls: window.calls, elements, text: container.textContent };
    }, { html, plain, click, token: TOKEN });
}

function urlsOf(elements) {
    return elements.flatMap((element) => Object.entries(element.attributes)
        .filter(([name]) => URL_ATTRIBUTES.includes(name.toLowerCase()))
        .map(([name, value]) => ({ tag: element.tag, name, value })));
}

const JAVASCRIPT_URLS = [
    'javascript:go()',
    'JaVaScRiPt:go()',
    '  javascript:go()',
    'java&#9;script:go()',
    'java&#10;script:go()',
    '&#1;javascript:go()',
    '&#106;avascript:go()',
    '&#x6A;avascript:go()',
    'javascript&colon;go()',
    'jav&Tab;ascript:go()',
];

/** Every element and attribute that takes a URL, with a javascript: URL. */
function javascriptLinks() {
    return '<section>' + JAVASCRIPT_URLS.map((url) => '<a href="' + url + '">link</a>'
        + '<iframe src="' + url + '"></iframe>'
        + '<form action="' + url + '"><button formaction="' + url + '">send</button></form>'
        + '<img src="' + url + '" alt="">'
        + '<video poster="' + url + '"></video>'
        + '<object data="' + url + '"></object>'
        + '<embed src="' + url + '">'
        + '<svg><a href="' + url + '"><text>svg</text></a><a xlink:href="' + url + '"><text>xlink</text></a></svg>').join('')
        + '</section>';
}

test('the control: the payloads of these tests run when the browser renders them as HTML', async ({ page }) => {
    const result = await preview(page, '<img src="x" onerror="go()"><a href="javascript:go()">a</a>', { plain: true });

    expect(result.calls).toBeGreaterThanOrEqual(2);
});

test('drops javascript: URLs, whatever their case, blanks, controls and entities, from every attribute that takes a URL', async ({ page }) => {
    const result = await preview(page, javascriptLinks());

    expect(urlsOf(result.elements)).toEqual([]);
    expect(result.elements.filter((element) => ['object', 'embed', 'script'].includes(element.tag))).toEqual([]);
    expect(result.elements.filter((element) => element.tag === 'a')).toHaveLength(JAVASCRIPT_URLS.length * 3);
    expect(result.calls).toBe(0);
});

test('keeps the URLs of the safe schemes', async ({ page }) => {
    const urls = ['https://example.com/a', '/relative', '#anchor', '?q=1', 'mailto:a@example.com', 'tel:+331'];
    const result = await preview(page, '<section>' + urls.map((url) => '<a href="' + url + '">k</a>').join('') + '</section>', { click: false });

    expect(urlsOf(result.elements).map((url) => url.value)).toEqual(urls);
});

test('drops every event handler, written in any case, on HTML and SVG elements and on the inner blocks wrapper', async ({ page }) => {
    const html = '<section onclick="go()" ONMOUSEOVER="go()">'
        + '<img src="x" onerror="go()" alt=""><img src="x" OnError="go()" alt="">'
        + '<details open ontoggle="go()"><summary>s</summary></details>'
        + '<input autofocus onfocus="go()"><div tabindex="0" onfocusin="go()">f</div>'
        + '<svg onload="go()"><image href="x" onerror="go()"></image><rect onclick="go()"></rect></svg>'
        + slot({ class: 'items', onclick: 'go()' })
        + '</section>';
    const result = await preview(page, html);

    expect(result.elements.flatMap((element) => Object.keys(element.attributes).filter((name) => name.toLowerCase().startsWith('on')))).toEqual([]);
    expect(result.elements.find((element) => element.attributes['data-test-inner-blocks'] !== undefined)?.attributes.class).toBe('items');
    expect(result.calls).toBe(0);
});

test('the control: the event handlers of these tests run when the browser renders them as HTML', async ({ page }) => {
    const result = await preview(page, '<details open ontoggle="go()"><summary>s</summary></details><svg><image href="x" onerror="go()"></image><rect onclick="go()"></rect></svg>', { plain: true });

    expect(result.calls).toBeGreaterThanOrEqual(3);
});

test('drops the SVG animations that set a link or a handler, and unsafe URLs in animated values', async ({ page }) => {
    const html = '<section><svg>'
        + '<a href="#a1"><set attributeName="href" to="javascript:go()" begin="0s" fill="freeze"></set><text>1</text></a>'
        + '<a href="#a2"><animate attributeName=" xlink:HREF " values="#;javascript:go()" dur="10ms" fill="freeze"></animate><text>2</text></a>'
        + '<a href="#a3"><animate attributeName="href" to="&#x6A;avascript:go()" dur="10ms" fill="freeze"></animate><text>3</text></a>'
        + '<a href="#a4"><set attributeName="onclick" to="go()" begin="0s"></set><text>4</text></a>'
        + '<a href="#a5"><animate attributeName="fill" from="javascript:go()" to="data:image/svg+xml,x" values="red;javascript:go()" dur="10ms"></animate><text>5</text></a>'
        + '<rect><animateTransform attributeName="transform" type="rotate" from="0" to="90" dur="10ms"></animateTransform></rect>'
        + '<discard attributeName="onbegin"></discard>'
        + '</svg></section>';
    const result = await preview(page, html);

    expect(result.elements.map((element) => element.tag)).toEqual(['section', 'svg', 'a', 'text', 'a', 'text', 'a', 'text', 'a', 'text', 'a', 'animate', 'text', 'rect', 'animateTransform']);
    expect(result.elements.find((element) => element.tag === 'animate')?.attributes).toEqual({ attributeName: 'fill', dur: '10ms' });
    expect(result.elements.filter((element) => element.tag === 'a').map((element) => element.attributes.href)).toEqual(['#a1', '#a2', '#a3', '#a4', '#a5']);
    expect(result.calls).toBe(0);
});

test('the control: an animation that sets a link to javascript: runs it once clicked', async ({ page }) => {
    const result = await preview(page, '<svg><a href="#"><set attributeName="href" to="javascript:go()" begin="0s" fill="freeze"></set><text>x</text></a></svg>', { plain: true });

    expect(result.calls).toBeGreaterThanOrEqual(1);
});

test('keeps the text of a style as text, in HTML and in SVG: a value the view escaped never becomes markup', async ({ page }) => {
    // What <svg><style>.a{fill:<?= esc_html($color) ?>}</style></svg> writes for the colour "red}</style><image href=x onerror=go()>".
    const html = '<section><svg><style>.a{fill:red}&lt;/style&gt;&lt;image href=x onerror=go()&gt;}</style></svg>'
        + '<style>.b::after{content:"</p><img src=x onerror=go()>"}</style><p class="b">p</p></section>';
    const result = await preview(page, html);

    expect(result.elements.map((element) => element.tag)).toEqual(['section', 'svg', 'style', 'style', 'p']);
    expect(result.text).toContain('.a{fill:red}</style><image href=x onerror=go()>}');
    expect(result.text).toContain('.b::after{content:"</p><img src=x onerror=go()>"}');
    expect(result.calls).toBe(0);
});

test('the control: the text of that SVG style becomes an element, and runs, when set as HTML again', async ({ page }) => {
    const result = await page.evaluate(async () => {
        const parsed = new DOMParser().parseFromString('<svg><style>.a{fill:red}&lt;/style&gt;&lt;image href=x onerror=go()&gt;}</style></svg>', 'text/html');
        const container = document.createElement('div');

        document.body.appendChild(container);
        // What a runtime that sets the text of a style as its HTML (dangerouslySetInnerHTML) would do.
        container.innerHTML = '<svg><style>' + parsed.querySelector('style').textContent + '</style></svg>';
        await new Promise((resolve) => setTimeout(resolve, 300));

        return { images: container.querySelectorAll('image').length, calls: window.calls };
    });

    expect(result).toEqual({ images: 1, calls: 1 });
});

test('keeps data: URLs of raster images, whatever their case, on links, frames, images and animated values, and SVG ones on images only', async ({ page }) => {
    const png = 'data:image/png;base64,iVBORw0KGgo=';
    const kept = [png, 'DATA:IMAGE/PNG;base64,iVBO', 'data:image/jpeg;base64,/9j/', 'data:image/gif,GIF89a', 'data:image/webp;base64,UklG', 'data:Image/Avif;base64,AAAA'];
    const dropped = ['data:image/svg+xml;base64,PHN2Zz4=', 'data:image/svg+xml,&lt;svg onload=go()&gt;', 'DATA:IMAGE/SVG+XML,x', 'data:image/svg&#43;xml,x', 'data:text/html,x', 'data:,x'];
    const html = '<section>' + kept.map((url) => '<a class="kept" href="' + url + '">k</a>').join('')
        + dropped.map((url) => '<a class="dropped" href="' + url + '">d</a>').join('')
        + '<iframe src="' + png + '"></iframe><iframe src="data:image/svg+xml,&lt;svg onload=go()&gt;"></iframe>'
        + '<img src="' + png + '" alt=""><img src="data:image/svg+xml,x" alt="">'
        + '<svg><rect><animate attributeName="fill" from="' + png + '" to="data:image/svg+xml,x" dur="10ms"></animate></rect></svg></section>';
    const result = await preview(page, html);
    const links = (name) => result.elements.filter((element) => element.tag === 'a' && element.attributes.class === name).map((element) => element.attributes.href);

    expect(links('kept')).toEqual(kept);
    expect(links('dropped')).toEqual(dropped.map(() => undefined));
    expect(result.elements.filter((element) => element.tag === 'iframe').map((element) => element.attributes.src)).toEqual([png, undefined]);
    expect(result.elements.filter((element) => element.tag === 'img').map((element) => element.attributes.src)).toEqual([png, 'data:image/svg+xml,x']);
    expect(result.elements.find((element) => element.tag === 'animate')?.attributes).toEqual({ attributeName: 'fill', from: png, dur: '10ms' });
});

/** An SVG image as a data: URL whose script, if it ever runs, posts `name` to the page. */
function svgProbe(name) {
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="parent.postMessage(\'' + name + '\', \'*\')">'
        + '<script>parent.postMessage(\'' + name + '\', \'*\')</script><rect width="1" height="1"/></svg>';

    return 'data:image/svg+xml,' + encodeURIComponent(svg);
}

/** The elements that can load an SVG data: URL, each with a probe named after it. */
const SVG_LOADERS = {
    'img src': (url) => '<img src="' + url + '" alt="">',
    'video poster': (url) => '<video poster="' + url + '"></video>',
    'svg image href': (url) => '<svg><image href="' + url + '"></image></svg>',
    'svg image xlink:href': (url) => '<svg><image xlink:href="' + url + '"></image></svg>',
    'math image href': (url) => '<math><image href="' + url + '"></image></math>',
    'a href': (url) => '<a href="' + url + '">a</a>',
    'area href': (url) => '<map name="m"><area href="' + url + '" shape="default"></map>',
    'iframe src': (url) => '<iframe src="' + url + '"></iframe>',
    'object data': (url) => '<object data="' + url + '" type="image/svg+xml"></object>',
    'embed src': (url) => '<embed src="' + url + '" type="image/svg+xml">',
    'video src': (url) => '<video src="' + url + '"></video>',
    'video source src': (url) => '<video><source src="' + url + '"></video>',
    'audio src': (url) => '<audio src="' + url + '"></audio>',
    'input image src': (url) => '<input type="image" src="' + url + '" alt="">',
    'svg use href': (url) => '<svg><use href="' + url + '#r"></use></svg>',
    'svg a href': (url) => '<svg><a href="' + url + '"><text>a</text></a></svg>',
};

/** Renders each loader with its probe, as plain HTML or through the runtime, and gives the names whose script ran. */
async function probeSvgLoaders(page, plain) {
    return page.evaluate(async ({ loaders, plain, token }) => {
        const ran = new Set();

        window.addEventListener('message', (event) => ran.add(String(event.data)));
        Object.entries(loaders).forEach(([name, html]) => {
            const source = '<!--hexablock-slot:' + token + '--><section>' + html + '</section>';

            if (plain) {
                const container = document.createElement('div');

                document.body.appendChild(container);
                container.innerHTML = source;
            } else {
                window.renderPreview(source, { className: 'wp-block-acme-card', id: 'block-1' });
            }
        });
        await new Promise((resolve) => setTimeout(resolve, 1500));

        return Array.from(ran).sort();
    }, { loaders: Object.fromEntries(Object.entries(SVG_LOADERS).map(([name, loader]) => [name, loader(svgProbe(name))])), plain, token: TOKEN });
}

test('the probe: of the elements that take a URL, only a frame, an object and an embed run the script of an SVG data: URL', async ({ page }) => {
    expect(await probeSvgLoaders(page, true)).toEqual(['embed src', 'iframe src', 'object data']);
});

test('keeps an SVG data: URL where the browser loads it as an image only, and drops it everywhere else', async ({ page }) => {
    const ran = await probeSvgLoaders(page, false);
    const result = await preview(page, '<section>' + Object.entries(SVG_LOADERS).map(([name, loader]) => loader(svgProbe(name))).join('') + '</section>', { click: false });
    const svgUrls = urlsOf(result.elements).filter((url) => url.value.startsWith('data:image/svg+xml'));

    expect(ran).toEqual([]);
    expect(svgUrls.map((url) => url.tag + ' ' + url.name)).toEqual(['img src', 'video poster', 'image href', 'image xlink:href']);
});

test('takes only the signed marker as the inner blocks, and renders a forged one as nothing', async ({ page }) => {
    const forged = slot({ class: 'forged' }, { template: '[["core/html",{"content":"<img src=x onerror=go()>"}]]' }, 'ef'.repeat(16));
    const result = await preview(page, '<section>' + forged + slot({ class: 'real' }) + '</section>');
    const wrappers = result.elements.filter((element) => element.attributes['data-test-inner-blocks'] !== undefined);

    expect(wrappers.map((element) => element.attributes.class)).toEqual(['real']);
    expect(result.elements.filter((element) => element.tag === 'innerblocks')).toEqual([]);
});

test('loses the inner blocks when content stands before the signed comment, but not for an end tag the parser drops', async ({ page }) => {
    const wrappers = await page.evaluate(({ before, marker, token }) => before.map((html) => window.renderPreview(html + '<!--hexablock-slot:' + token + '--><section>' + marker + '</section>', {})
        .querySelectorAll('[data-test-inner-blocks]').length), { before: ['', '<div>Ad</div>', '\n', '</div>'], marker: slot({ class: 'items' }), token: TOKEN });

    // The server warns for the last three (RestBlockPreview): the last one is a false alarm.
    expect(wrappers).toEqual([1, 0, 0, 1]);
});
