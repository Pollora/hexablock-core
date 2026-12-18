<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

require_once __DIR__.'/EditorDoubles.php';

/*
 * The editor and the page render the same view: PHP renders the page and the editor's preview (BlockRenderer), and the
 * editor runtime (resources/js/block-editor.js, run by Node through tests/js/render-preview.js) turns the preview into
 * what the block shows in the editor. Both must give the inner blocks the same wrapper.
 */

/** Block props as useBlockProps() gives them: the editor's classes and id, and the styles of the block supports. */
const EDITOR_BLOCK_PROPS = [
    'className' => 'block-editor-block-list__block wp-block-acme-card has-background',
    'id' => 'block-1',
    'data-block' => '1',
    'style' => ['paddingTop' => '12px'],
];

/**
 * What the editor runtime shows for each preview, mounted (see tests/js/harness.js).
 *
 * @param  list<array{html: string, blockProps?: array<string, mixed>}>  $cases
 * @return list<list<mixed>>
 */
function renderInEditor(array $cases): array
{
    $process = @proc_open(['node', dirname(__DIR__, 2).'/js/render-preview.js'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Node.js (the node command) is needed to run the editor runtime in the tests.');
    }

    fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    $code = proc_close($process);

    if ($code !== 0) {
        throw new RuntimeException(sprintf('The editor runtime failed under Node (exit %d): %s', $code, $errors));
    }

    /** @var list<list<mixed>> */
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The node of a mounted tree that holds the inner blocks, or null.
 *
 * @param  list<mixed>  $tree
 * @return array<string, mixed>|null
 */
function innerBlocksNode(array $tree): ?array
{
    foreach ($tree as $node) {
        if (! is_array($node)) {
            continue;
        }

        if (array_key_exists('innerBlocks', $node)) {
            return $node;
        }

        $found = innerBlocksNode($node['children']);

        if ($found !== null) {
            return $found;
        }
    }

    return null;
}

/**
 * The attributes of the page's inner blocks wrapper, the `div` that holds `$content`, decoded.
 *
 * @return array<string, string>
 */
function pageWrapper(string $page, string $content): array
{
    preg_match('/<div((?: [a-z_:][a-z0-9_:.-]*="[^"]*")*)>'.preg_quote($content, '/').'<\/div>/', $page, $match);
    preg_match_all('/ ([^=]+)="([^"]*)"/', $match[1] ?? '', $pairs, PREG_SET_ORDER);
    $attributes = [];

    foreach ($pairs as $pair) {
        $attributes[$pair[1]] = html_entity_decode($pair[2], ENT_QUOTES | ENT_HTML5);
    }

    ksort($attributes);

    return $attributes;
}

/**
 * The renderer of a block whose view is `$view`, previewed or on the page.
 */
function viewRenderer(string $view, bool $isPreview): BlockRenderer
{
    $engine = new readonly class($view) implements ViewRenderer
    {
        public function __construct(private string $view) {}

        public function render(string $path, ViewContext $context): string
        {
            return $this->view;
        }
    };

    return blockRenderer($isPreview ? 'acme/card' : null, $engine);
}

/**
 * The page's and the editor's attributes of the inner blocks wrapper, for a view.
 *
 * @return array{page: array<string, string>, editor: array<string, string>, tree: list<mixed>}
 */
function bothWrappers(string $view): array
{
    $page = viewRenderer($view, false)->render(editorBlock('card'), content: '<p>x</p>', instance: namedBlock('acme/card'));
    $preview = viewRenderer($view, true)->render(editorBlock('card'), instance: namedBlock('acme/card'));
    $tree = renderInEditor([['html' => $preview, 'blockProps' => EDITOR_BLOCK_PROPS]])[0];
    $node = innerBlocksNode($tree);
    /** @var array<string, string> $editor */
    $editor = is_array($node) && is_array($node['attributes']) ? $node['attributes'] : [];
    ksort($editor);

    return ['page' => pageWrapper($page, '<p>x</p>'), 'editor' => $editor, 'tree' => $tree];
}

beforeEach(function (): void {
    Functions\when('get_block_wrapper_attributes')->justReturn('class="wp-block-acme-card"');
});

it('gives the inner blocks the same wrapper in the editor as on the page', function (string $tag): void {
    $wrappers = bothWrappers('<section class="card">'.$tag.'</section>');

    expect($wrappers['page'])->not->toBe([])
        ->and($wrappers['editor'])->toBe($wrappers['page']);
})->with([
    'class and style' => '<InnerBlocks class="grid" style="--cols:3;gap:1rem" />',
    'id, data- and aria-' => '<InnerBlocks class="list" id="items" data-columns="3" data-wp-interactive="acme" aria-label="Items &amp; more" />',
    'data-class and an unquoted class' => '<InnerBlocks data-class="x" class=grid />',
    'className, no class' => '<InnerBlocks className="body" />',
    'no attribute' => '<InnerBlocks />',
    'options' => '<InnerBlocks class="b" allowedBlocks="[&quot;core/paragraph&quot;]" templateLock="all" orientation="horizontal" renderAppender="false" />',
    'boolean, entities, quoted >' => '<InnerBlocks class="b" hidden title="a &gt; b > c" data-json=\'{"a":1}\' />',
    'event handler and reserved names' => '<InnerBlocks class="b" onclick="x()" key="k" ref="r" is="x-y" />',
    'data: URL and !important' => '<InnerBlocks class="b" style="background:url(&quot;data:image/png;base64,iVBORw0KGgo=&quot;);color:red !important" />',
    'after a commented tag' => '<!-- <InnerBlocks class="old" /> --><InnerBlocks class="real" />',
    'dashed names of Alpine and htmx, @click dropped' => '<InnerBlocks class="b" x-data="{open: false}" x-on:click="open = true" hx-get="/items" x-cloak itemscope @click="go()" />',
]);

it('keeps the dashed attribute names of the view root in the editor, as on the page', function (): void {
    $view = '<section class="wp-block-acme-card" x-data="{open: false}" hx-get="/items" hx-swap="outerHTML" x-cloak data-wp-interactive="acme"><InnerBlocks class="b" /></section>';
    $tree = renderInEditor([['html' => viewRenderer($view, true)->render(editorBlock('card'), instance: namedBlock('acme/card')), 'blockProps' => EDITOR_BLOCK_PROPS]])[0];

    expect($tree[0]['attributes'])->toMatchArray([
        'x-data' => '{open: false}',
        'hx-get' => '/items',
        'hx-swap' => 'outerHTML',
        'x-cloak' => '',
        'data-wp-interactive' => 'acme',
    ]);
});

it('keeps on the editor root, the tag, everything get_block_wrapper_attributes() writes on the page but the id', function (): void {
    $wrappers = bothWrappers('<InnerBlocks class="wp-block-acme-card has-background card" style="padding-top:12px;color:red" id="cards" data-x="1" aria-label="Cards" />');

    expect($wrappers['page'])->toBe([
        'aria-label' => 'Cards',
        'class' => 'wp-block-acme-card has-background card',
        'data-x' => '1',
        'id' => 'cards',
        'style' => 'padding-top:12px;color:red',
    ])->and($wrappers['editor'])->toBe([
        'aria-label' => 'Cards',
        'class' => 'wp-block-acme-card has-background card block-editor-block-list__block',
        'data-block' => '1',
        'data-x' => '1',
        // Gutenberg finds the block by this id (drag and drop, multi-selection, layout styles).
        'id' => 'block-1',
        'style' => 'padding-top:12px;color:red;padding-top:12px',
    ])->and($wrappers['tree'])->toHaveCount(1);
});

it('puts the editable inner blocks of the previewed block where its own tag stands, a nested block rendered as on the page', function (string $nestedName): void {
    $engine = new class implements ViewRenderer
    {
        public ?Closure $nested = null;

        public function render(string $path, ViewContext $context): string
        {
            if (str_contains($path, 'acme-shell')) {
                return '<section class="shell"><aside>'.($this->nested)().'</aside><InnerBlocks class="outer" /></section>';
            }

            return '<div class="card"><InnerBlocks class="nested" /></div>';
        }
    };
    $renderer = blockRenderer('acme/shell', $engine);
    $engine->nested = static fn (): string => $renderer->render(editorBlock('card'), content: '<p>Inner</p>', instance: namedBlock($nestedName));

    $tree = renderInEditor([['html' => $renderer->render(editorBlock('shell'), instance: namedBlock('acme/shell')), 'blockProps' => EDITOR_BLOCK_PROPS]])[0];

    expect($tree)->toHaveCount(1)
        ->and($tree[0]['tag'])->toBe('section')
        ->and($tree[0]['children'][0])->toBe([
            'tag' => 'aside',
            'attributes' => [],
            'children' => [[
                'tag' => 'div',
                'attributes' => ['class' => 'card'],
                'children' => [['tag' => 'div', 'attributes' => ['class' => 'nested'], 'children' => [['tag' => 'p', 'attributes' => [], 'children' => ['Inner']]]]],
            ]],
        ])
        ->and($tree[0]['children'][1]['attributes'])->toBe(['class' => 'outer'])
        ->and($tree[0]['children'][1])->toHaveKey('innerBlocks');
})->with([
    'another block' => 'acme/card',
    'a block of the same name' => 'acme/shell',
]);

it('never takes a marker the view forged for the inner blocks, from the server to the editor', function (string $forged): void {
    $view = '<section class="wp-block-acme-card">'.$forged.'<InnerBlocks class="real" /></section>';
    $tree = renderInEditor([['html' => viewRenderer($view, true)->render(editorBlock('card'), instance: namedBlock('acme/card')), 'blockProps' => EDITOR_BLOCK_PROPS]])[0];

    expect(innerBlocksNode($tree)['attributes']['class'] ?? null)->toBe('real')
        ->and(substr_count(json_encode($tree, JSON_THROW_ON_ERROR), '"innerBlocks"'))->toBe(1);
})->with([
    'in the content' => '<p><innerblocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;forged&quot;},&quot;options&quot;:{}}">.</innerblocks></p>',
    'in an SVG style' => '<svg><style><InnerBlocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;forged&quot;},&quot;options&quot;:{}}" /></style></svg>',
]);
