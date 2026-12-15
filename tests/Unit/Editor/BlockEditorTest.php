<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\Editor\BlockEditor;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

beforeEach(function (): void {
    Functions\when('get_block_wrapper_attributes')->alias(
        static fn (array $extra = []): string => sprintf('class="wp-block-acme-card %s"', $extra['class'] ?? ''),
    );
});

it('renders a plain PHP view by default, with the inner blocks on the page', function (): void {
    $callback = (new BlockEditor)->renderCallback(dirname(__DIR__, 2).'/Fixtures/editor/acme-card/render.php');

    expect(trim($callback(['title' => 'Hello'], '<p>Inner</p>', new stdClass)))
        ->toBe('<section class="wp-block-acme-card card"><h2>Hello</h2><div class="card__body"><p>Inner</p></div></section>');
});

it('keeps the tag while the block renderer route runs', function (): void {
    $start = null;
    $end = null;

    Functions\when('did_action')->justReturn(0);
    Filters\expectAdded('rest_request_before_callbacks')->once()->whenHappen(function (callable $callback) use (&$start): void {
        $start = $callback;
    });
    Filters\expectAdded('rest_request_after_callbacks')->once()->whenHappen(function (callable $callback) use (&$end): void {
        $end = $callback;
    });
    Actions\expectAdded('init')->once();

    $editor = (new BlockEditor)->listen();
    $callback = $editor->renderCallback(dirname(__DIR__, 2).'/Fixtures/editor/acme-card/render.php');

    expect($start)->toBeCallable()->and($end)->toBeCallable();

    $start(null, null, new WP_REST_Request('POST', RestBlockPreview::RENDERER_ROUTE.'acme/card'));
    $preview = $callback(['title' => 'Hello'], '');
    $end(null);

    expect($preview)->toContain('<InnerBlocks class="card__body" />', 'is-preview')
        ->and($callback(['title' => 'Hello'], 'x'))->toContain('<div class="card__body">x</div>');
});

it('renders through the engine it is given', function (): void {
    $engine = new class implements ViewRenderer
    {
        public function render(string $path, ViewContext $context): string
        {
            return basename($path).':<InnerBlocks />';
        }
    };

    expect((new BlockEditor($engine))->renderer()->render('card.blade.php', content: 'x'))
        ->toBe('card.blade.php:<div class="hexablock-inner-blocks">x</div>');
});

it('answers a failed preview with a REST error, and renders it as nothing on the page', function (): void {
    $start = null;
    $end = null;
    $errors = new RecordingErrorReporter;

    Functions\when('did_action')->justReturn(1);
    Functions\when('wp_script_is')->justReturn(true);
    Filters\expectAdded('rest_request_before_callbacks')->whenHappen(function (callable $callback) use (&$start): void {
        $start = $callback;
    });
    Filters\expectAdded('rest_request_after_callbacks')->whenHappen(function (callable $callback) use (&$end): void {
        $end = $callback;
    });

    $callback = (new BlockEditor(errors: $errors, isDebug: false))->listen()
        ->renderCallback(dirname(__DIR__, 2).'/Fixtures/views/throws.php');

    expect($start)->toBeCallable()->and($end)->toBeCallable();

    $start(null, null, new WP_REST_Request('POST', RestBlockPreview::RENDERER_ROUTE.'acme/broken'));
    $preview = $callback([], '', namedBlock('acme/broken'));
    $response = $end(['rendered' => $preview]);

    expect($preview)->toBe('')
        ->and($response)->toBeInstanceOf(WP_Error::class)
        ->and($response->get_error_code())->toBe(RestBlockPreview::ERROR_CODE)
        ->and($response->get_error_message())->toBe('The block "acme/broken" could not be rendered.')
        ->and($response->get_error_data())->toBe(['status' => 500])
        ->and($callback([], '', namedBlock('acme/broken')))->toBe('')
        ->and($errors->reports)->toHaveCount(2);
});

it('shows a failed view as a warning on the page in debug mode', function (): void {
    $callback = (new BlockEditor(errors: new RecordingErrorReporter, isDebug: true))
        ->renderCallback(dirname(__DIR__, 2).'/Fixtures/views/throws.php');

    expect($callback([], '', namedBlock('acme/broken')))
        ->toStartWith('<div class="hexablock-render-error" role="alert">The block &quot;acme/broken&quot; could not be rendered.')
        ->toContain('The view broke.');
});
