<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewRenderingException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\View\PhpViewRenderer;

final class FakeEditorPreview implements EditorPreview
{
    /** @var list<string> */
    public array $failures = [];

    public function __construct(private readonly bool $isActive) {}

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function fail(string $message): void
    {
        $this->failures[] = $message;
    }
}

final class RecordingErrorReporter implements ErrorReporter
{
    /** @var list<array{error: Throwable, context: array<string, string>}> */
    public array $reports = [];

    public function report(Throwable $error, array $context = []): void
    {
        $this->reports[] = ['error' => $error, 'context' => $context];
    }
}

function cardView(): string
{
    return dirname(__DIR__, 2).'/Fixtures/editor/acme-card/render.php';
}

function throwingView(): string
{
    return dirname(__DIR__, 2).'/Fixtures/views/throws.php';
}

function namedBlock(string $name): object
{
    $block = new stdClass;
    $block->name = $name;

    return $block;
}

beforeEach(function (): void {
    Functions\when('get_block_wrapper_attributes')->alias(
        static fn (array $extra = []): string => sprintf('class="wp-block-acme-card %s"', $extra['class'] ?? ''),
    );
});

it('puts the inner blocks in place of the tag on the page', function (): void {
    $html = (new BlockRenderer(new PhpViewRenderer, new FakeEditorPreview(false), new RecordingErrorReporter))
        ->render(cardView(), ['title' => 'Hello'], '<p>Inner</p>');

    expect(trim($html))->toBe('<section class="wp-block-acme-card card"><h2>Hello</h2><div class="card__body"><p>Inner</p></div></section>');
});

it('keeps the tag in the editor preview, and tells the view', function (): void {
    $html = (new BlockRenderer(new PhpViewRenderer, new FakeEditorPreview(true), new RecordingErrorReporter))
        ->render(cardView(), ['title' => 'Hello'], '<p>Inner</p>');

    expect(trim($html))->toBe('<section class="wp-block-acme-card card is-preview"><h2>Hello</h2><InnerBlocks class="card__body" /></section>');
});

it('works with any engine, and passes it the whole context', function (bool $isPreview, string $expected): void {
    $engine = new class implements ViewRenderer
    {
        public ?ViewContext $context = null;

        public function render(string $path, ViewContext $context): string
        {
            $this->context = $context;

            return '<div>{{ twig }}<InnerBlocks /></div>';
        }
    };
    $block = new stdClass;

    $html = (new BlockRenderer($engine, new FakeEditorPreview($isPreview), new RecordingErrorReporter))
        ->render('card.twig', ['a' => 1], 'inner', $block, ['posts' => [1, 2]]);

    expect($html)->toBe($expected)
        ->and($engine->context?->variables())->toBe([
            'posts' => [1, 2],
            'attributes' => ['a' => 1],
            'content' => 'inner',
            'block' => $block,
            'isPreview' => $isPreview,
        ]);
})->with([
    'on the page' => [false, '<div>{{ twig }}<div class="hexablock-inner-blocks">inner</div></div>'],
    'in the editor' => [true, '<div>{{ twig }}<InnerBlocks /></div>'],
]);

it('renders a failed view as nothing on the page outside debug mode, and reports it', function (): void {
    $errors = new RecordingErrorReporter;
    $level = ob_get_level();

    $html = (new BlockRenderer(new PhpViewRenderer, new FakeEditorPreview(false), $errors))
        ->render(throwingView(), block: namedBlock('acme/broken'));

    expect($html)->toBe('')
        ->and(ob_get_level())->toBe($level)
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['error'])->toBeInstanceOf(ViewRenderingException::class)
        ->and($errors->reports[0]['context'])->toBe(['block' => 'acme/broken', 'view' => throwingView()]);
});

it('renders a failed view as an escaped warning in debug mode', function (): void {
    $engine = new class implements ViewRenderer
    {
        public function render(string $path, ViewContext $context): string
        {
            throw new RuntimeException('<script>alert(1)</script>');
        }
    };

    $html = (new BlockRenderer($engine, new FakeEditorPreview(false), new RecordingErrorReporter, isDebug: true))
        ->render('card.php', block: namedBlock('acme/card'));

    expect($html)->toBe(
        '<div class="hexablock-render-error" role="alert">The block &quot;acme/card&quot; could not be rendered. '
        .'RuntimeException: &lt;script&gt;alert(1)&lt;/script&gt;</div>',
    );
});

it('fails the editor preview with a message that names the error in debug mode only', function (bool $isDebug, string $message): void {
    $preview = new FakeEditorPreview(true);
    $errors = new RecordingErrorReporter;

    $html = (new BlockRenderer(new PhpViewRenderer, $preview, $errors, $isDebug))
        ->render(throwingView(), block: namedBlock('acme/broken'));

    expect($html)->toBe('')
        ->and($preview->failures)->toBe([$message])
        ->and($errors->reports)->toHaveCount(1);
})->with([
    'production' => [false, 'The block "acme/broken" could not be rendered.'],
    'debug' => [true, 'The block "acme/broken" could not be rendered. '.ViewRenderingException::class.': The view "'.throwingView().'" failed: The view broke.'],
]);

it('catches an invalid context as any other failure', function (): void {
    $errors = new RecordingErrorReporter;

    $html = (new BlockRenderer(new PhpViewRenderer, new FakeEditorPreview(false), $errors))
        ->render(cardView(), context: ['content' => 'reserved']);

    expect($html)->toBe('')
        ->and($errors->reports)->toHaveCount(1)
        ->and($errors->reports[0]['context'])->toBe(['view' => cardView()]);
});
