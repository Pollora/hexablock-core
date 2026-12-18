<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableInnerBlocksTagException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewNotFoundException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewRenderingException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\View\PhpViewRenderer;

require_once __DIR__.'/EditorDoubles.php';

beforeEach(function (): void {
    Functions\when('get_block_wrapper_attributes')->alias(
        static fn (array $extra = []): string => sprintf('class="wp-block-acme-card %s"', $extra['class'] ?? ''),
    );
});

it('puts the inner blocks in place of the tag on the page', function (): void {
    $html = blockRenderer()->render(editorBlock('card'), ['title' => 'Hello'], '<p>Inner</p>');

    expect(trim($html))->toBe('<section class="wp-block-acme-card card"><h2>Hello</h2><div class="card__body"><p>Inner</p></div></section>');
});

it('marks the inner blocks in the editor preview of the block, and tells the view', function (): void {
    $html = blockRenderer('acme/card')->render(editorBlock('card'), ['title' => 'Hello'], '', namedBlock('acme/card'));

    expect(withoutToken(trim($html)))->toBe('<section class="wp-block-acme-card card is-preview"><h2>Hello</h2>'
        .'<InnerBlocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;card__body&quot;},&quot;options&quot;:{}}"></InnerBlocks></section>');
});

it('renders a block as on the page during the preview of another block', function (): void {
    $html = blockRenderer('acme/other')->render(editorBlock('card'), ['title' => 'Hello'], '<p>Inner</p>', namedBlock('acme/card'));

    expect($html)->toContain('<div class="card__body"><p>Inner</p></div>')->not->toContain('is-preview', 'InnerBlocks');
});

it('renders a block nested in the previewed one as on the page, with its inner blocks', function (string $nestedName): void {
    $engine = new class implements ViewRenderer
    {
        public ?Closure $nested = null;

        public function render(string $path, ViewContext $context): string
        {
            if (str_contains($path, 'acme-shell')) {
                return '<section><aside>'.($this->nested)().'</aside><InnerBlocks class="outer" /></section>';
            }

            return sprintf('<div data-preview="%s"><InnerBlocks class="nested" /></div>', $context->isPreview ? 'yes' : 'no');
        }
    };
    $renderer = blockRenderer('acme/shell', $engine);
    $engine->nested = static fn (): string => $renderer->render(
        editorBlock('card'),
        content: '<p>Inner</p>',
        instance: namedBlock($nestedName),
    );

    $html = $renderer->render(editorBlock('shell'), instance: namedBlock('acme/shell'));

    expect(withoutToken($html))->toBe('<section><aside><div data-preview="no"><div class="nested"><p>Inner</p></div></div></aside>'
        .'<InnerBlocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;outer&quot;},&quot;options&quot;:{}}"></InnerBlocks></section>');
})->with([
    'another block' => 'acme/card',
    'a block of the same name' => 'acme/shell',
]);

it('renders the view the override chain finds: a theme override first', function (): void {
    $html = blockRenderer(theme: editorFixtures().'/theme')->render(editorBlock('themed'), content: '<p>x</p>');

    expect(trim($html))->toBe('<div class="from-theme" data-preview="no"><div class="body"><p>x</p></div></div>');
});

it('works with any engine the registry gives, and passes it the whole context', function (?string $previewed, string $expected): void {
    $engine = new class implements ViewRenderer
    {
        public ?ViewContext $context = null;

        public function render(string $path, ViewContext $context): string
        {
            $this->context = $context;

            return '<div>{{ twig }}<InnerBlocks /></div>';
        }
    };
    $block = namedBlock('acme/card');

    $html = blockRenderer($previewed, $engine)->render(editorBlock('card'), ['a' => 1], 'inner', $block, ['posts' => [1, 2]]);

    expect(withoutToken($html))->toBe($expected)
        ->and($engine->context?->variables())->toBe([
            'posts' => [1, 2],
            'attributes' => ['a' => 1],
            'content' => 'inner',
            'block' => $block,
            'isPreview' => $previewed !== null,
        ]);
})->with([
    'on the page' => [null, '<div>{{ twig }}<div class="hexablock-inner-blocks">inner</div></div>'],
    'in the editor' => ['acme/card', '<div>{{ twig }}<InnerBlocks data-hexablock-slot="{&quot;attributes&quot;:{&quot;class&quot;:&quot;hexablock-inner-blocks&quot;},&quot;options&quot;:{}}"></InnerBlocks></div>'],
]);

it('reports a block without a view, and renders it as nothing', function (): void {
    $errors = new RecordingErrorReporter;

    $html = blockRenderer(errors: $errors)->render(new OverridableBlock('acme/missing', editorFixtures().'/missing'));

    expect($html)->toBe('')
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['error'])->toBeInstanceOf(ViewNotFoundException::class)
        ->and($errors->reports[0]['context'])->toBe(['block' => 'acme/missing']);
});

it('renders a failed view as nothing on the page outside debug mode, and reports it', function (): void {
    $errors = new RecordingErrorReporter;
    $level = ob_get_level();

    $html = blockRenderer(errors: $errors)->render(editorBlock('broken'), instance: namedBlock('acme/broken'));

    expect($html)->toBe('')
        ->and(ob_get_level())->toBe($level)
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['error'])->toBeInstanceOf(ViewRenderingException::class)
        ->and($errors->reports[0]['context'])->toBe(['block' => 'acme/broken', 'view' => editorFixtures().'/acme-broken/render.php']);
});

it('renders a failed view as an escaped warning in debug mode', function (): void {
    $engine = new class implements ViewRenderer
    {
        public function render(string $path, ViewContext $context): string
        {
            throw new RuntimeException('<script>alert(1)</script>');
        }
    };

    $html = blockRenderer(engine: $engine, isDebug: true)->render(editorBlock('card'), instance: namedBlock('acme/card'));

    expect($html)->toBe(
        '<div class="hexablock-render-error" role="alert">The block &quot;acme/card&quot; could not be rendered. '
        .'RuntimeException: &lt;script&gt;alert(1)&lt;/script&gt;</div>',
    );
});

it('fails the editor preview with a message that names the error in debug mode only', function (bool $isDebug, string $message): void {
    $preview = new FakeEditorPreview('acme/broken');
    $errors = new RecordingErrorReporter;
    $renderer = new BlockRenderer(new PhpViewRenderer, editorResolver(), $preview, $errors, $isDebug);

    $html = $renderer->render(editorBlock('broken'), instance: namedBlock('acme/broken'));

    expect($html)->toBe('')
        ->and($preview->failures)->toBe([$message])
        ->and($errors->reports)->toHaveCount(1);
})->with([
    'production' => [false, 'The block "acme/broken" could not be rendered.'],
    'debug' => [true, 'The block "acme/broken" could not be rendered. '.ViewRenderingException::class.': The view "'.dirname(__DIR__, 2).'/Fixtures/editor/acme-broken/render.php" failed: The view broke.'],
]);

it('renders a failed block nested in the preview as on the page, without failing the preview', function (): void {
    $preview = new FakeEditorPreview('acme/shell');
    $engine = new class implements ViewRenderer
    {
        public ?Closure $nested = null;

        public function render(string $path, ViewContext $context): string
        {
            if (str_contains($path, 'acme-shell')) {
                return '<section>'.($this->nested)().'<InnerBlocks /></section>';
            }

            throw new RuntimeException('nested failure');
        }
    };
    $renderer = new BlockRenderer($engine, editorResolver(engine: $engine), $preview, new RecordingErrorReporter);
    $engine->nested = static fn (): string => $renderer->render(editorBlock('broken'), instance: namedBlock('acme/broken'));

    expect(withoutToken($renderer->render(editorBlock('shell'), instance: namedBlock('acme/shell'))))->toStartWith('<section><InnerBlocks data-hexablock-slot=')
        ->and($preview->failures)->toBe([]);
});

it('takes the block name of the override block when WordPress gives no block', function (): void {
    expect(blockRenderer('acme/card')->render(editorBlock('card'), ['title' => 'T']))->toContain('data-hexablock-slot');
});

it('catches an invalid context as any other failure', function (): void {
    $errors = new RecordingErrorReporter;

    $html = blockRenderer(errors: $errors)->render(editorBlock('card'), context: ['content' => 'reserved']);

    expect($html)->toBe('')
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['context'])->toBe(['block' => 'acme/card', 'view' => editorFixtures().'/acme-card/render.php']);
});

it('keeps the HTML of the view and reports the error when PCRE fails on the tag', function (bool $isPreview): void {
    $errors = new RecordingErrorReporter;
    $renderer = blockRenderer($isPreview ? 'acme/card' : null, errors: $errors);
    $block = editorBlock('card');
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        $html = $renderer->render($block, ['title' => 'T'], '<p>x</p>', namedBlock('acme/card'));
    } finally {
        ini_set('pcre.jit', (string) $jit);
        ini_set('pcre.backtrack_limit', (string) $limit);
    }

    expect($html)->toContain('<h2>T</h2><InnerBlocks class="card__body" />')
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['error'])->toBeInstanceOf(UnreadableInnerBlocksTagException::class)
        ->and($errors->reports[0]['context'])->toBe(['block' => 'acme/card', 'view' => editorFixtures().'/acme-card/render.php']);
})->with(['on the page' => false, 'in a preview' => true]);

it('previews the next block after a view that threw: the depth goes back to zero', function (): void {
    $engine = new class implements ViewRenderer
    {
        public int $calls = 0;

        public function render(string $path, ViewContext $context): string
        {
            if ($this->calls++ === 0) {
                throw new RuntimeException('first render fails');
            }

            return '<div><InnerBlocks /></div>';
        }
    };
    $renderer = blockRenderer('acme/card', $engine);

    expect($renderer->render(editorBlock('card'), instance: namedBlock('acme/card')))->toBe('')
        ->and($renderer->render(editorBlock('card'), instance: namedBlock('acme/card')))->toContain('data-hexablock-slot');
});

it('looks the view up once per block, then reads the cache of the override chain', function (): void {
    $files = new CountingFiles;
    $resolver = editorResolver(files: $files);
    $renderer = new BlockRenderer(new PhpViewRenderer, $resolver, new FakeEditorPreview, new RecordingErrorReporter);

    $renderer->render(editorBlock('card'), ['title' => 'A']);
    $lookups = $files->lookups;
    $html = $renderer->render(editorBlock('card'), ['title' => 'B']);

    expect($lookups)->toBeGreaterThan(0)
        ->and($files->lookups)->toBe($lookups)
        ->and($html)->toContain('<h2>B</h2>');
});
