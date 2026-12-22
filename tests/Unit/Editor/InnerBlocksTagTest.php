<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;

require_once __DIR__.'/EditorDoubles.php';

/**
 * The attributes the preview's marker holds, decoded as the browser decodes them.
 *
 * @return array{attributes: array<string, string>, options: array<string, string>}
 */
function markerOf(string $html): array
{
    preg_match('/<InnerBlocks data-hexablock-slot="([^"]*)" data-hexablock-token="[a-f0-9]{32}"><\/InnerBlocks>/', $html, $match);

    /** @var array{attributes: array<string, string>, options: array<string, string>} */
    return json_decode(html_entity_decode($match[1] ?? 'null', ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
}

it('puts the inner blocks where the tag stands, in the default wrapper', function (): void {
    expect(InnerBlocksTag::replace('<section><h2>Title</h2><InnerBlocks /></section>', '<p>Inner</p>'))
        ->toBe('<section><h2>Title</h2><div class="hexablock-inner-blocks"><p>Inner</p></div></section>');
});

it('takes the wrapper class from the tag', function (string $tag): void {
    expect(InnerBlocksTag::replace($tag, 'x'))->toBe('<div class="card__body">x</div>');
})->with([
    'class' => '<InnerBlocks class="card__body" />',
    'className, single quotes' => "<InnerBlocks className='card__body' />",
    'unquoted' => '<InnerBlocks class=card__body />',
    'after an option' => '<InnerBlocks allowedBlocks="[&quot;core/paragraph&quot;]" class="card__body"/>',
    'with an end tag' => '<InnerBlocks class="card__body"></InnerBlocks>',
    'uppercase name' => '<InnerBlocks CLASS="card__body" />',
    'extra spaces' => "<InnerBlocks class =  \"  card__body \"\n/>",
]);

it('never reads another attribute as the class', function (string $tag, string $expected): void {
    expect(InnerBlocksTag::replace($tag, 'x'))->toBe($expected);
})->with([
    'data-class' => ['<InnerBlocks data-class="x" />', '<div class="hexablock-inner-blocks" data-class="x">x</div>'],
    'aria-classname' => ['<InnerBlocks aria-classname="x" />', '<div class="hexablock-inner-blocks" aria-classname="x">x</div>'],
    'subclass' => ['<InnerBlocks subclass="x" class="y" />', '<div class="y" subclass="x">x</div>'],
]);

it('puts every attribute of the tag on the wrapper, the class first', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks style="--cols:3" id="list" data-columns="3" aria-label="Items" class="grid" hidden />', 'x'))
        ->toBe('<div class="grid" style="--cols:3" id="list" data-columns="3" aria-label="Items" hidden="">x</div>');
});

it('keeps what get_block_wrapper_attributes() writes when the tag is the root', function (): void {
    $attributes = 'class="wp-block-acme-card has-background" style="padding-top:12px;background-color:#fff" id="cards" data-wp-interactive="acme" aria-label="Cards &amp; more"';

    expect(InnerBlocksTag::replace("<InnerBlocks {$attributes} />", 'x'))->toBe("<div {$attributes}>x</div>");
});

it('reads values as an HTML parser: decoded, the first of two names, a quoted >', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks title="a &gt; b > c" data-json=\'{"a":1}\' class="one" class="two" />', 'x'))
        ->toBe('<div class="one" title="a &gt; b &gt; c" data-json="{&quot;a&quot;:1}">x</div>');
});

it('keeps a data: URL and !important in the style', function (): void {
    $style = 'background:url(&quot;data:image/png;base64,iVBORw0KGgo=&quot;);color:red !important';

    expect(InnerBlocksTag::replace("<InnerBlocks style=\"{$style}\" />", 'x'))
        ->toBe("<div class=\"hexablock-inner-blocks\" style=\"{$style}\">x</div>");
});

it('leaves the options of the inner blocks out of the HTML', function (): void {
    $tag = '<InnerBlocks class="b" allowedBlocks="[&quot;core/paragraph&quot;]" template="[]" templateLock="all" orientation="horizontal" '
        .'defaultBlock="{}" directInsert="true" prioritizedInserterBlocks="[]" renderAppender="false" templateInsertUpdatesSelection="false" layout="{}" />';

    expect(InnerBlocksTag::replace($tag, 'x'))->toBe('<div class="b">x</div>');
});

it('drops event handlers, the names React reserves and invalid names', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks onclick="alert(1)" ONLOAD="x" key="k" ref="r" children="c" is="x-y" @click="go" class="c" />', 'x'))
        ->toBe('<div class="c">x</div>');
});

it('falls back to the default wrapper class when the tag names an empty one', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks class="  " />', 'x'))->toBe('<div class="hexablock-inner-blocks">x</div>');
});

it('escapes the wrapper attributes', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks class="a&quot;&gt;b" data-x=\'"><script>\' />', 'x'))
        ->toBe('<div class="a&quot;&gt;b" data-x="&quot;&gt;&lt;script&gt;">x</div>');
});

it('matches the tag whatever its attributes, over several lines', function (): void {
    $view = "<InnerBlocks\n    allowedBlocks=\"[&quot;core/paragraph&quot;]\"\n    templateLock=\"all\"\n/>";

    expect(InnerBlocksTag::replace($view, 'x'))->toBe('<div class="hexablock-inner-blocks">x</div>');
});

it('keeps "$1" and backslashes of the inner blocks as text', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks />', 'costs $1 \\1 \\\\'))
        ->toBe('<div class="hexablock-inner-blocks">costs $1 \\1 \\\\</div>');
});

it('gives the inner blocks to the first tag and drops the others', function (): void {
    expect(InnerBlocksTag::replace('<InnerBlocks /><hr><InnerBlocks class="b" />', 'x'))
        ->toBe('<div class="hexablock-inner-blocks">x</div><hr>');
});

it('leaves a tag in a comment or in raw text alone, and takes the first real one', function (string $before): void {
    expect(InnerBlocksTag::replace($before.'<InnerBlocks class="real" />', 'x'))->toBe($before.'<div class="real">x</div>');
})->with([
    'comment' => '<!-- <InnerBlocks class="old" /> -->',
    'comment over lines' => "<!--\n<InnerBlocks />\n-->",
    'script' => '<script>const tag = "<InnerBlocks />";</script>',
    'style' => '<style>/* <InnerBlocks /> */</style>',
    'textarea' => '<textarea><InnerBlocks /></textarea>',
]);

it('leaves a view without the tag as it is', function (string $html): void {
    expect(InnerBlocksTag::replace($html, 'x'))->toBe($html);
})->with([
    'another tag of the same prefix' => '<div>content</div><InnerBlocksList />',
    'a custom element' => '<InnerBlocks-x class="a" />',
    'an element named like a raw text one' => '<style-guide><p>a</p></style-guide>',
    'an unclosed comment' => '<p>a</p><!-- <InnerBlocks />',
]);

it('tells whether the HTML holds the tag, whatever its case', function (string $html, bool $isPresent): void {
    expect(InnerBlocksTag::isPresentIn($html))->toBe($isPresent);
})->with([
    'self-closing' => ['<InnerBlocks />', true],
    'lowercase' => ['<innerblocks/>', true],
    'another tag of the same prefix' => ['<InnerBlocksList />', false],
    'in a comment' => ['<!-- <InnerBlocks /> -->', false],
    'none' => ['<div></div>', false],
]);

it('marks the first tag in a preview with the attributes it gives the wrapper, and drops the others', function (): void {
    $html = InnerBlocksTag::mark('<!-- <InnerBlocks /> --><section><InnerBlocks data-class="x" class=grid style="--a:1" templateLock="all" allowedBlocks="[&quot;core/paragraph&quot;]" onclick="x()" /><InnerBlocks /></section>');

    expect(withoutToken($html))->toStartWith('<!-- &lt;innerblocks /> --><section><InnerBlocks data-hexablock-slot="')
        ->toEndWith('"></InnerBlocks></section>')
        ->and(markerOf($html))->toBe([
            'attributes' => ['class' => 'grid', 'data-class' => 'x', 'style' => '--a:1'],
            'options' => ['templateLock' => 'all', 'allowedBlocks' => '["core/paragraph"]'],
        ]);
});

it('gives the marker and the page the same wrapper attributes', function (string $tag): void {
    preg_match('/^<div((?: [a-z_:][a-z0-9_:.-]*="[^"]*")*)>x<\/div>$/', InnerBlocksTag::replace($tag, 'x'), $page);
    preg_match_all('/ ([^=]+)="([^"]*)"/', $page[1] ?? '', $pairs, PREG_SET_ORDER);
    $attributes = [];

    foreach ($pairs as $pair) {
        $attributes[$pair[1]] = html_entity_decode($pair[2], ENT_QUOTES | ENT_HTML5);
    }

    expect($attributes)->not->toBe([])->toBe(markerOf(InnerBlocksTag::mark($tag))['attributes']);
})->with([
    'class and style' => '<InnerBlocks class="g" style="--cols:3" />',
    'root' => '<InnerBlocks class="wp-block-acme-card" style="padding:1px" id="a" data-x="1" aria-label="A &amp; B" />',
    'unquoted, boolean, data-class' => '<InnerBlocks data-class="x" class=grid hidden />',
    'none' => '<InnerBlocks />',
]);

it('keeps the empty options of a marker as an object', function (): void {
    expect(withoutToken(InnerBlocksTag::mark('<InnerBlocks />')))
        ->toBe('<InnerBlocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;hexablock-inner-blocks&quot;},&quot;options&quot;:{}}"></InnerBlocks>');
});

it('finds the tag after a large comment, style, script, textarea or title, on the page and in a preview', function (string $element, int $size): void {
    $before = sprintf($element, str_repeat('a<b ', intdiv($size, 4)));
    $html = '<section>'.$before.'<InnerBlocks class="body" /></section>';

    expect(InnerBlocksTag::replace($html, '<p>X</p>'))->toBe('<section>'.$before.'<div class="body"><p>X</p></div></section>')
        ->and(withoutToken(InnerBlocksTag::mark($html)))->toStartWith('<section>'.$before.'<InnerBlocks data-hexablock-slot=');
})->with([
    'comment' => '<!--%s-->',
    'style' => '<style>%s</style>',
    'script' => '<script>%s</script>',
    'textarea' => '<textarea>%s</textarea>',
    'title' => '<title>%s</title>',
])->with([
    '1 MB' => 1_000_000,
    '5 MB' => 5_000_000,
]);

it('reads a tag whose attribute holds a large value', function (): void {
    $value = str_repeat('a', 5_000_000);

    expect(InnerBlocksTag::replace('<InnerBlocks data-x="'.$value.'" />', 'X'))->toBe('<div class="hexablock-inner-blocks" data-x="'.$value.'">X</div>');
});

/**
 * The token of a preview: the one of its leading comment, which its marker must carry too.
 */
function previewToken(string $html): string
{
    preg_match('/^<!--hexablock-slot:([a-f0-9]{32})-->/', $html, $comment);
    preg_match_all('/<InnerBlocks [^>]*data-hexablock-token="([^"]*)"/', $html, $markers);

    expect($comment)->not->toBe([])
        ->and($markers[1])->toBe([$comment[1]]);

    return $comment[1];
}

it('signs the marker of a preview with a token of its own, in a comment that opens the preview', function (): void {
    $first = InnerBlocksTag::mark('<section><InnerBlocks class="b" /></section>');
    $second = InnerBlocksTag::mark('<section><InnerBlocks class="b" /></section>');

    expect(previewToken($first))->not->toBe(previewToken($second))
        ->and($first)->toMatch('/^<!--hexablock-slot:[a-f0-9]{32}--><section><InnerBlocks data-hexablock-slot="[^"]*" data-hexablock-token="[a-f0-9]{32}"><\/InnerBlocks><\/section>$/');
});

it('neutralizes every other innerblocks tag of a preview, wherever it stands', function (string $view): void {
    $html = InnerBlocksTag::mark($view);

    previewToken($html);
    expect(preg_match_all('/<innerblocks/i', $html))->toBe(1);
})->with([
    'a marker forged in the content' => '<section><InnerBlocks class="b" /><p><innerblocks data-hexablock-slot="{&quot;attributes&quot;:{},&quot;options&quot;:{&quot;templateLock&quot;:&quot;all&quot;}}">.</innerblocks></p></section>',
    'before the real tag' => '<section><innerblocks data-hexablock-slot="{}" data-hexablock-token="0">.</innerblocks><InnerBlocks class="b" /></section>',
    'in an SVG style, which the browser reads as markup' => '<section><svg><style><InnerBlocks data-hexablock-slot="{}" /></style></svg><InnerBlocks class="b" /></section>',
    'in an SVG title' => '<section><svg><title><innerblocks data-hexablock-slot="{}"></innerblocks></title></svg><InnerBlocks /></section>',
    'malformed' => '<section><InnerBlocks class="b" /><INNERBLOCKS data-hexablock-slot="{}">x</innerblocks foo><innerblocks\ndata-hexablock-slot="{}"</section>',
    'in a comment' => '<!-- <innerblocks data-hexablock-slot="{}"> --><section><InnerBlocks /></section>',
]);

it('neutralizes a forged marker in a preview without a tag of its own, and writes no token', function (): void {
    expect(InnerBlocksTag::mark('<p><innerblocks data-hexablock-slot="{}">.</innerblocks></p>'))
        ->toBe('<p>&lt;innerblocks data-hexablock-slot="{}">.</innerblocks></p>');
});

it('leaves the page as it was: only a preview is signed and neutralized', function (): void {
    expect(InnerBlocksTag::replace('<section><InnerBlocks class="b" /><svg><style><innerblocks x></style></svg></section>', 'X'))
        ->toBe('<section><div class="b">X</div><svg><style><innerblocks x></style></svg></section>');
});

it('reads a tag the view prints before its own as the first one: it sets the wrapper and the options, never a handler, and stays a div', function (): void {
    // What a view that prints a block attribute as raw HTML writes, when the attribute holds a tag.
    $forged = '<InnerBlocks class="forged" style="color:red" onclick="go()" onmouseover="go()" href="javascript:go()" '
        .'template="[[&quot;core/heading&quot;]]" allowedBlocks="[&quot;core/heading&quot;]" />';
    $view = '<section><p>'.$forged.'</p><InnerBlocks class="real" /></section>';
    $preview = InnerBlocksTag::mark($view);

    expect(InnerBlocksTag::replace($view, 'x'))->toBe('<section><p><div class="forged" style="color:red" href="javascript:go()">x</div></p></section>')
        ->and(markerOf($preview))->toBe([
            'attributes' => ['class' => 'forged', 'style' => 'color:red', 'href' => 'javascript:go()'],
            'options' => ['template' => '[["core/heading"]]', 'allowedBlocks' => '["core/heading"]'],
        ])
        ->and(preg_match_all('/<innerblocks/i', $preview))->toBe(1);
});
