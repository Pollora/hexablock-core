<?php

declare(strict_types=1);

use Pollora\Asset\Asset;
use Pollora\HexaBlock\Core\Infrastructure\Assets\BlockAssetHooksFactory;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;

/*
 * The block tests/Fixtures/assets/plugin/blocks/asset-card, overridden by a theme, registered in a real WordPress. The
 * iframed editor is what `_wp_get_iframed_editor_assets()` prints into its iframe (the `styles` of the editor settings);
 * the site is what a render of the block enqueues.
 */

function integration_assets(string $path = ''): string
{
    return dirname(__DIR__).'/Fixtures/assets'.($path === '' ? '' : '/'.$path);
}

/**
 * Registers the block with the given theme, runs the test, and puts WordPress back as it was.
 */
function with_asset_card(string $theme, string $themeUrl, Closure $test): void
{
    $directory = static fn (): string => $theme;
    $url = static fn (): string => $themeUrl;

    foreach (['stylesheet_directory', 'template_directory'] as $filter) {
        add_filter($filter, $directory);
    }

    foreach (['stylesheet_directory_uri', 'template_directory_uri'] as $filter) {
        add_filter($filter, $url);
    }

    $resolver = OverrideResolverFactory::create();
    $resolver->flush();
    $hooks = BlockAssetHooksFactory::create($resolver);
    $hooks->register();

    try {
        $test(register_block_type(integration_assets('plugin/blocks/asset-card')));
    } finally {
        $hooks->unregister();
        unregister_block_type('hexablock/asset-card');
        wp_deregister_style('hexablock-asset-card-style');
        wp_deregister_style('hexablock-asset-card-editor-style');
        wp_deregister_script_module('hexablock-asset-card-view-script-module');
        $resolver->flush();

        foreach (['stylesheet_directory', 'template_directory'] as $filter) {
            remove_filter($filter, $directory);
        }

        foreach (['stylesheet_directory_uri', 'template_directory_uri'] as $filter) {
            remove_filter($filter, $url);
        }
    }
}

/**
 * What the iframed editor of the post editor loads: the request is one of wp-admin, as it is when WordPress builds the
 * settings of the editor.
 */
function iframed_editor_styles(): string
{
    require_once ABSPATH.'wp-admin/includes/class-wp-screen.php';
    require_once ABSPATH.'wp-admin/includes/screen.php';

    $previous = $GLOBALS['current_screen'] ?? null;
    $GLOBALS['current_screen'] = WP_Screen::get('post');

    // The editor page has both registries by then; a test may not.
    wp_styles();
    wp_scripts();

    try {
        return _wp_get_iframed_editor_assets()['styles'];
    } finally {
        $GLOBALS['current_screen'] = $previous;
    }
}

/**
 * What a page that holds the block loads: the block is rendered, then the styles and script modules are printed.
 *
 * @return array{styles: string, modules: string}
 */
function site_assets(): array
{
    $styles = wp_styles();
    $queue = $styles->queue;
    $done = $styles->done;

    // With content: WordPress dequeues the assets of a block that renders nothing.
    do_blocks('<!-- wp:hexablock/asset-card --><div class="wp-block-hexablock-asset-card">Card</div><!-- /wp:hexablock/asset-card -->');

    ob_start();
    wp_print_styles();
    $printed = (string) ob_get_clean();

    ob_start();
    wp_script_modules()->print_enqueued_script_modules();
    $modules = (string) ob_get_clean();

    $styles->queue = $queue;
    $styles->done = $done;

    return ['styles' => $printed, 'modules' => $modules];
}

it('loads the style.css of the theme instead of the block\'s, in the iframed editor and on the site', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block): void {
        $override = 'https://example.test/theme/hexablock/asset-card/style.css';

        expect($block)->toBeInstanceOf(WP_Block_Type::class)
            ->and($block->style_handles ?? null)->toBe(['hexablock-asset-card-style'])
            ->and($block->editor_style_handles ?? null)->toBe(['wp-components', 'hexablock-asset-card-editor-style-2'])
            ->and($block->view_script_module_ids ?? null)->toBe(['hexablock-asset-card-view-script-module'])
            ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? null)->toBe($override);

        $editor = iframed_editor_styles();
        $site = site_assets();

        expect($editor)->toContain($override)
            ->and($editor)->not->toContain('blocks/asset-card/style.css')
            // The block's own editor.css is not overridden: it still reaches the iframe.
            ->and($editor)->toContain('blocks/asset-card/editor.css')
            ->and($site['styles'])->toContain($override)
            ->and($site['styles'])->not->toContain('blocks/asset-card/style.css')
            ->and($site['modules'])->toContain('https://example.test/theme/hexablock/asset-card/view.js?ver=abc123');
    });
});

it('changes nothing when no file overrides the block', function (): void {
    with_asset_card(integration_assets('outside'), 'https://example.test/outside', function (WP_Block_Type|false $block): void {
        expect($block->style_handles ?? null)->toBe(['hexablock-asset-card-style'])
            ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css');
    });
});

it('adds a stylesheet to the block, in the iframed editor and on the site, with wp_enqueue_block_style()', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (): void {
        $extra = ['handle' => 'acme-asset-card-extra', 'src' => 'https://example.test/extra.css', 'ver' => '1'];

        // A request of wp-admin: WordPress adds the stylesheet to enqueue_block_assets, which fills the iframe.
        require_once ABSPATH.'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH.'wp-admin/includes/screen.php';
        $GLOBALS['current_screen'] = WP_Screen::get('post');
        wp_enqueue_block_style('hexablock/asset-card', $extra);
        $GLOBALS['current_screen'] = null;

        $editor = iframed_editor_styles();

        // A request of the site: WordPress enqueues the stylesheet where the block renders.
        wp_enqueue_block_style('hexablock/asset-card', $extra);
        $site = site_assets();

        expect($editor)->toContain('https://example.test/extra.css')
            ->and($editor)->toContain('https://example.test/theme/hexablock/asset-card/style.css')
            ->and($site['styles'])->toContain('https://example.test/extra.css')
            ->and($site['styles'])->toContain('https://example.test/theme/hexablock/asset-card/style.css');
    });
});

it('serves the override from the Vite build of a pollora/assets container, or from its dev server while it runs', function (): void {
    $hot = integration_assets('vite/hot');

    Asset::addContainer('theme', [
        'hot_file' => $hot,
        'build_directory' => 'build',
        'public_path' => integration_assets('vite'),
        'public_url' => 'https://example.test/vite-theme',
    ]);

    try {
        with_asset_card(integration_assets('vite'), 'https://example.test/vite-theme', function (): void {
            expect(wp_styles()->registered['hexablock-asset-card-style']->src ?? null)->toBe('https://example.test/vite-theme/build/assets/style-4f2a9c.css')
                ->and(iframed_editor_styles())->toContain('https://example.test/vite-theme/build/assets/style-4f2a9c.css');
        });

        file_put_contents($hot, 'http://localhost:5173');

        with_asset_card(integration_assets('vite'), 'https://example.test/vite-theme', function (): void {
            expect(iframed_editor_styles())->toContain('http://localhost:5173/hexablock/asset-card/style.css')
                ->and(iframed_editor_styles())->toContain('http://localhost:5173/hexablock/asset-card/editor.css');
        });
    } finally {
        is_file($hot) && unlink($hot);
        Asset::reset();
    }
});
