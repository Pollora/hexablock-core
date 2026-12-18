<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Infrastructure\Editor\BlockEditor;
use Pollora\HexaBlock\Core\Infrastructure\Editor\EditorRuntime;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RenderCallback;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

/*
 * Blocks whose view is a plain PHP file, rendered by the real WordPress: through the core block renderer REST route
 * (the editor's preview) and on the page. Each is registered as a project registers it: its directory, and the render
 * callback of the editor for its override block. acme/card puts get_block_wrapper_attributes() on its root;
 * acme/broken throws; acme/shell renders an acme/card inside its view; acme/context prints its block context.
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

function editorFixture(string $name): OverridableBlock
{
    return new OverridableBlock('acme/'.$name, dirname(__DIR__).'/Fixtures/editor/acme-'.$name);
}

beforeEach(function (): void {
    if (! WP_Block_Type_Registry::get_instance()->is_registered('acme/card')) {
        $editor = (new BlockEditor(errors: new IntegrationErrorReporter, isDebug: false))->listen();

        foreach (['card', 'broken', 'shell', 'context'] as $name) {
            $block = editorFixture($name);
            register_block_type($block->directory, ['render_callback' => $editor->renderCallback($block)]);
        }

        // A block that provides acme/tone to its inner blocks, as a parent block of a project would.
        register_block_type('acme/toned', ['attributes' => ['tone' => ['type' => 'string']], 'provides_context' => ['acme/tone' => 'tone']]);

        // WordPress adds the attributes of block supports (style, backgroundColor...) on init, which has run by now.
        WP_Block_Supports::init();
    }

    IntegrationErrorReporter::$contexts = [];
    wp_set_current_user(1);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $params  other parameters of the request (post_id...)
 */
function previewOf(string $block, array $attributes = [], array $params = []): WP_REST_Response
{
    $request = new WP_REST_Request('POST', '/wp/v2/block-renderer/'.$block);
    $request->set_body_params(['context' => 'edit', 'attributes' => $attributes, ...$params]);

    return rest_ensure_response(rest_do_request($request));
}

function renderedOf(WP_REST_Response $response): string
{
    $data = $response->get_data();

    return is_array($data) && is_string($data['rendered'] ?? null) ? $data['rendered'] : '';
}

/**
 * A preview without its token (the comment that opens it and the marker's attribute), drawn for each render.
 */
function unsigned(string $html): string
{
    return (string) preg_replace(['/^<!--hexablock-slot:[a-f0-9]{32}-->/', '/ data-hexablock-token="[a-f0-9]{32}"/'], '', $html);
}

function slotMarker(string $class): string
{
    return unsigned(InnerBlocksTag::mark('<InnerBlocks class="'.$class.'" />'));
}

it('marks the inner blocks in the editor preview, on a root that carries the block wrapper attributes', function (): void {
    $response = previewOf('acme/card', ['title' => 'Hello', 'style' => ['spacing' => ['padding' => ['top' => '12px']]]]);
    $html = unsigned(renderedOf($response));

    expect($response->get_status())->toBe(200)
        ->and(renderedOf($response))->toMatch('/^<!--hexablock-slot:([a-f0-9]{32})-->.*<InnerBlocks [^>]*data-hexablock-token="\\1"/s')
        ->and($html)->toMatch('/^\s*<section [^>]*\bclass="[^"]*\bwp-block-acme-card\b[^"]*"[^>]*>/')
        ->toMatch('/^\s*<section [^>]*\bclass="[^"]*\bis-preview\b[^"]*"[^>]*>/')
        ->toMatch('/^\s*<section [^>]*\bstyle="padding-top:12px;?"[^>]*>/')
        ->toEndWith('><h2>Hello</h2>'.slotMarker('card__body')."</section>\n");
});

it('puts the inner blocks in place of the tag on the page', function (): void {
    $html = do_blocks('<!-- wp:acme/card {"title":"Hello"} --><!-- wp:paragraph --><p>Inner</p><!-- /wp:paragraph --><!-- /wp:acme/card -->');

    expect($html)->toMatch('/<section class="[^"]*\bwp-block-acme-card\b[^"]*"><h2>Hello<\/h2><div class="card__body">/')
        ->toContain('>Inner</p></div></section>')
        ->not->toContain('InnerBlocks', 'is-preview');
});

it('renders a block nested in the view of the previewed block as on the page, and marks the inner blocks of the previewed one only', function (): void {
    $html = unsigned(renderedOf(previewOf('acme/shell')));

    // WordPress 7.0+ adds a class to paragraphs: the inner paragraph is matched with any attributes.
    expect($html)->toMatch('/<aside><section class="[^"]*\bwp-block-acme-card\b[^"]*"><h2>Nested<\/h2><div class="card__body"><p[^>]*>Nested inner<\/p><\/div><\/section>\s*<\/aside>/')
        ->toEndWith('</aside>'.slotMarker('shell__body')."</section>\n")
        ->toMatch('/^\s*<section class="[^"]*\bshell is-preview\b/')
        ->and(substr_count($html, 'is-preview'))->toBe(1)
        ->and(substr_count($html, 'InnerBlocks'))->toBe(2); // the marker's start and end tags
});

it('renders a block nested in the view of another on the page', function (): void {
    $html = do_blocks('<!-- wp:acme/shell --><!-- wp:paragraph --><p>Outer inner</p><!-- /wp:paragraph --><!-- /wp:acme/shell -->');

    expect($html)->toMatch('/<aside><section class="[^"]*\bwp-block-acme-card\b[^"]*"><h2>Nested<\/h2><div class="card__body"><p[^>]*>Nested inner<\/p><\/div><\/section>\s*<\/aside>/')
        ->toMatch('/<\/aside><div class="shell__body"><p[^>]*>Outer inner<\/p><\/div><\/section>/')
        ->not->toContain('InnerBlocks', 'is-preview');
});

it("renders the theme's override of the view on the page and in the preview, over the render of block.json", function (): void {
    $theme = static fn (): string => dirname(__DIR__).'/Fixtures/editor/theme';
    add_filter('stylesheet_directory', $theme);
    add_filter('template_directory', $theme);

    try {
        // A theme is active before blocks register, on init: the block registers once it is.
        $editor = (new BlockEditor(errors: new IntegrationErrorReporter))->listen();
        $block = editorFixture('themed');
        $type = register_block_type($block->directory, ['render_callback' => $editor->renderCallback($block)]);

        expect($type instanceof WP_Block_Type ? $type->render_callback : null)->toBeInstanceOf(RenderCallback::class)
            ->and(do_blocks('<!-- wp:acme/themed --><!-- wp:paragraph --><p>Inner</p><!-- /wp:paragraph --><!-- /wp:acme/themed -->'))
            ->toContain('<div class="from-theme" data-preview="no"><div class="body">')
            ->toContain('>Inner</p></div></div>')
            ->not->toContain('from-block', 'InnerBlocks')
            ->and(unsigned(renderedOf(previewOf('acme/themed'))))->toBe('<div class="from-theme" data-preview="yes">'.slotMarker('body')."</div>\n");
    } finally {
        remove_filter('stylesheet_directory', $theme);
        remove_filter('template_directory', $theme);
        unregister_block_type('acme/themed');
    }
});

it('previews a block with the post and the context it has in the editor, for the keys its block type uses', function (): void {
    $post = wp_insert_post(['post_title' => 'Looped post', 'post_status' => 'publish']);
    $html = renderedOf(previewOf('acme/context', params: [
        'post_id' => $post,
        RestBlockPreview::CONTEXT_PARAMETER => ['queryId' => 7, 'acme/tone' => 'dark', 'postId' => 999999, 'extra' => 'x'],
    ]));

    expect($html)->toBe('<p class="context">postId='.$post.';postType=post;queryId=7;tone=dark;extra=;comment=;title=Looped post</p>'."\n");
});

it('takes from the editor only the context keys a registered block provides, even when the block uses another', function (): void {
    $post = wp_insert_post(['post_title' => 'Commented', 'post_status' => 'publish']);
    $comment = wp_insert_comment(['comment_post_ID' => $post, 'comment_content' => 'Pending', 'comment_approved' => '0']);
    $html = renderedOf(previewOf('acme/context', params: [
        'post_id' => $post,
        RestBlockPreview::CONTEXT_PARAMETER => ['queryId' => 7, 'commentId' => $comment],
    ]));

    // core/query provides queryId; no block provides commentId (a comment template sets it while it renders).
    expect($html)->toContain('queryId=7;')
        ->and($html)->toContain('comment=;');
});

it('never gives the context sent by the editor to a block the engine does not render', function (): void {
    $post = wp_insert_post(['post_title' => 'Commented', 'post_status' => 'publish']);
    $comment = wp_insert_comment(['comment_post_ID' => $post, 'comment_content' => 'Secret pending comment', 'comment_approved' => '0']);
    $contributor = wp_insert_user(['user_login' => 'pr36-contributor-'.wp_generate_password(6, false), 'user_pass' => 'x', 'role' => 'contributor']);
    wp_set_current_user(is_int($contributor) ? $contributor : 0);

    $response = previewOf('core/comment-content', params: [RestBlockPreview::CONTEXT_PARAMETER => ['commentId' => $comment]]);

    expect($response->get_status())->toBe(200)
        ->and(renderedOf($response))->not->toContain('Secret pending comment');
});

it('lets WordPress refuse the preview with a post the user may not edit', function (): void {
    $post = wp_insert_post(['post_title' => 'Not yours', 'post_status' => 'publish', 'post_author' => 1]);
    $author = wp_insert_user(['user_login' => 'pr36-author-'.wp_generate_password(6, false), 'user_pass' => 'x', 'role' => 'author']);
    wp_set_current_user(is_int($author) ? $author : 0);

    expect(previewOf('acme/context', params: ['post_id' => $post])->get_status())->toBe(403)
        ->and(previewOf('acme/context')->get_status())->toBe(200);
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
        ->and(IntegrationErrorReporter::$contexts)->toBe([['block' => 'acme/broken', 'view' => dirname(__DIR__).'/Fixtures/editor/acme-broken/render.php']]);
});

it('follows WP_DEBUG when no debug mode is given: a warning on the page with it, nothing without', function (): void {
    if (! WP_Block_Type_Registry::get_instance()->is_registered('acme/debugged')) {
        $block = new OverridableBlock('acme/debugged', dirname(__DIR__).'/Fixtures/editor/acme-broken');
        register_block_type('acme/debugged', ['render_callback' => (new BlockEditor(errors: new IntegrationErrorReporter))->renderCallback($block)]);
    }

    $html = do_blocks('<!-- wp:acme/debugged /-->');

    expect($html)->toBe(WP_DEBUG
        ? '<div class="hexablock-render-error" role="alert">The block &quot;acme/debugged&quot; could not be rendered. '
            .'Pollora\\HexaBlock\\Core\\Domain\\Exceptions\\ViewRenderingException: The view &quot;'.dirname(__DIR__).'/Fixtures/editor/acme-broken/render.php&quot; failed: The view broke.</div>'
        : '')
        ->and(IntegrationErrorReporter::$contexts)->toHaveCount(1);
});

it('registers the editor runtime as an inline script, debug mode first', function (): void {
    $before = wp_scripts()->get_data(EditorRuntime::HANDLE, 'before');
    $after = wp_scripts()->get_data(EditorRuntime::HANDLE, 'after');

    expect(wp_script_is(EditorRuntime::HANDLE, 'registered'))->toBeTrue()
        ->and(wp_scripts()->registered[EditorRuntime::HANDLE]->deps)->toContain('wp-compose')
        ->and(is_array($before) ? implode("\n", $before) : '')->toContain('window.hexablock.debug = false;')
        ->and(is_array($after) ? implode("\n", $after) : '')->toContain('root.hexablock.blocks = {');
});
