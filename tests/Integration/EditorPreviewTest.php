<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Infrastructure\Editor\BlockEditor;
use Pollora\HexaBlock\Core\Infrastructure\Editor\EditorRuntime;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

/*
 * Blocks whose view is a plain PHP file, rendered by the real WordPress: through the core block renderer REST route
 * (the editor's preview) and on the page. acme/card puts get_block_wrapper_attributes() on its root; acme/broken throws.
 */
final class IntegrationErrorReporter implements ErrorReporter
{
    /** @var list<array<string, string>> */
    public static array $contexts = [];

    public function report(Throwable $error, array $context = []): void
    {
        self::$contexts[] = $context;
    }
}

beforeEach(function (): void {
    $fixtures = dirname(__DIR__).'/Fixtures';

    if (! WP_Block_Type_Registry::get_instance()->is_registered('acme/card')) {
        $editor = (new BlockEditor(errors: new IntegrationErrorReporter, isDebug: false))->listen();

        register_block_type($fixtures.'/editor/acme-card', ['render_callback' => $editor->renderCallback($fixtures.'/editor/acme-card/render.php')]);
        register_block_type('acme/broken', ['render_callback' => $editor->renderCallback($fixtures.'/views/throws.php')]);

        // WordPress adds the attributes of block supports (style, backgroundColor...) on init, which has run by now.
        WP_Block_Supports::init();
    }

    IntegrationErrorReporter::$contexts = [];
    wp_set_current_user(1);
});

function previewOf(string $block, array $attributes = []): WP_REST_Response
{
    $request = new WP_REST_Request('POST', '/wp/v2/block-renderer/'.$block);
    $request->set_body_params(['context' => 'edit', 'attributes' => $attributes]);

    return rest_ensure_response(rest_do_request($request));
}

it('keeps <InnerBlocks /> in the editor preview, on a root that carries the block wrapper attributes', function (): void {
    $response = previewOf('acme/card', ['title' => 'Hello', 'style' => ['spacing' => ['padding' => ['top' => '12px']]]]);
    $data = $response->get_data();
    $html = is_array($data) && is_string($data['rendered'] ?? null) ? $data['rendered'] : '';

    expect($response->get_status())->toBe(200)
        ->and($html)->toMatch('/^\s*<section [^>]*\bclass="[^"]*\bwp-block-acme-card\b[^"]*"[^>]*>/')
        ->toMatch('/^\s*<section [^>]*\bclass="[^"]*\bis-preview\b[^"]*"[^>]*>/')
        ->toMatch('/^\s*<section [^>]*\bstyle="padding-top:12px;?"[^>]*>/')
        ->toMatch('/><h2>Hello<\/h2><InnerBlocks class="card__body" \/><\/section>\s*$/');
});

it('puts the inner blocks in place of the tag on the page', function (): void {
    $html = do_blocks('<!-- wp:acme/card {"title":"Hello"} --><!-- wp:paragraph --><p>Inner</p><!-- /wp:paragraph --><!-- /wp:acme/card -->');

    expect($html)->toMatch('/<section class="[^"]*\bwp-block-acme-card\b[^"]*"><h2>Hello<\/h2><div class="card__body">/')
        ->toContain('>Inner</p></div></section>')
        ->not->toContain('InnerBlocks', 'is-preview');
});

it('answers the preview of a failed view with an error that names no file', function (): void {
    $response = previewOf('acme/broken');
    $data = $response->get_data();

    expect($response->get_status())->toBe(500)
        ->and(is_array($data) ? $data['code'] : null)->toBe(RestBlockPreview::ERROR_CODE)
        ->and(is_array($data) ? $data['message'] : null)->toBe('The block "acme/broken" could not be rendered.')
        ->and(IntegrationErrorReporter::$contexts)->toHaveCount(1);
});

it('renders a failed view as nothing on the page, and reports it', function (): void {
    expect(do_blocks('<p>before</p><!-- wp:acme/broken /--><p>after</p>'))->toBe('<p>before</p><p>after</p>')
        ->and(IntegrationErrorReporter::$contexts)->toBe([['block' => 'acme/broken', 'view' => dirname(__DIR__).'/Fixtures/views/throws.php']]);
});

it('registers the editor runtime as an inline script, debug mode first', function (): void {
    $before = wp_scripts()->get_data(EditorRuntime::HANDLE, 'before');
    $after = wp_scripts()->get_data(EditorRuntime::HANDLE, 'after');

    expect(wp_script_is(EditorRuntime::HANDLE, 'registered'))->toBeTrue()
        ->and(is_array($before) ? implode("\n", $before) : '')->toContain('window.hexablock.debug = false;')
        ->and(is_array($after) ? implode("\n", $after) : '')->toContain('root.hexablock.blocks = {');
});
