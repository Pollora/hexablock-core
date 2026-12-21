<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Infrastructure\Assets\BlockAssetHooksFactory;
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteBuild;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;

/*
 * The block tests/Fixtures/assets/plugin/blocks/asset-card, overridden by a theme, registered in a real WordPress. The
 * iframed editor is what `_wp_get_iframed_editor_assets()` prints into its iframe (the `styles` of the editor settings);
 * the site is what a render of the block enqueues.
 */

const ASSET_CARD_STYLE = 'hexablock-override/hexablock/asset-card/style';
const ASSET_CARD_EDITOR_STYLE = 'hexablock-override/hexablock/asset-card/editor-style';
const ASSET_CARD_MODULE = 'hexablock-override/hexablock/asset-card/view-script-module';

function integration_assets(string $path = ''): string
{
    return dirname(__DIR__).'/Fixtures/assets'.($path === '' ? '' : '/'.$path);
}

/**
 * Registers the block with the given theme, runs the test, and puts WordPress back as it was.
 *
 * @param  array<string, mixed>|null  $fields  the asset fields the block declares instead of those of its block.json, as
 *                                             a block.json (or a partial block.json merged before, at priority 10) gives
 *                                             them; null removes a field
 * @param  list<ViteBuild>  $vite
 * @param  (Closure(OverrideResolver): void)|null  $configure  what a project does with the resolver once the hooks exist
 * @param  bool  $served  whether the theme sits where WordPress serves it: a fixture is then linked into the themes
 *                        folder for the time of the test; otherwise it stays where it is, outside WordPress (Pollora)
 * @param  int  $instances  how many sets of hooks are registered (a plugin and a theme may each register theirs)
 * @param  list<ViteBuild>|null  $otherVite  the Vite builds of the sets after the first, when they differ from its own
 */
function with_asset_card(string $theme, string $themeUrl, Closure $test, ?array $fields = null, array $vite = [], ?Closure $configure = null, bool $served = true, int $instances = 1, ?array $otherVite = null): void
{
    $link = null;

    if ($served && ! str_starts_with(wp_normalize_path($theme), wp_normalize_path(WP_CONTENT_DIR).'/')) {
        $link = get_theme_root().'/hexablock-pr-fixture-'.basename($theme);
        is_link($link) && unlink($link);
        symlink($theme, $link);
        $theme = $link;
    }

    $directory = static fn (): string => $theme;
    $url = static fn (): string => $themeUrl;
    $declare = static function (mixed $metadata) use ($fields): mixed {
        if (! is_array($metadata) || ($metadata['name'] ?? null) !== 'hexablock/asset-card') {
            return $metadata;
        }

        foreach ($fields ?? [] as $field => $value) {
            if ($value === null) {
                unset($metadata[$field]);
            } else {
                $metadata[$field] = $value;
            }
        }

        return $metadata;
    };

    foreach (['stylesheet_directory', 'template_directory'] as $filter) {
        add_filter($filter, $directory);
    }

    foreach (['stylesheet_directory_uri', 'template_directory_uri'] as $filter) {
        add_filter($filter, $url);
    }

    add_filter('block_type_metadata', $declare);

    $resolver = OverrideResolverFactory::create();
    $resolver->flush();
    $hooks = [];

    for ($i = 0; $i < $instances; $i++) {
        $hooks[] = BlockAssetHooksFactory::create($resolver, vite: $i === 0 ? $vite : ($otherVite ?? $vite));
        end($hooks)->register();
    }

    if ($configure instanceof Closure) {
        $configure($resolver);
    }

    try {
        $test(register_block_type(integration_assets('plugin/blocks/asset-card')));
    } finally {
        foreach ($hooks as $set) {
            $set->unregister();
        }

        remove_filter('block_type_metadata', $declare);
        if (WP_Block_Type_Registry::get_instance()->is_registered('hexablock/asset-card')) {
            unregister_block_type('hexablock/asset-card');
        }

        foreach ([ASSET_CARD_STYLE, ASSET_CARD_EDITOR_STYLE, 'hexablock-asset-card-style', 'hexablock-asset-card-style-2', 'hexablock-asset-card-editor-style', 'hexablock-asset-card-editor-style-2'] as $handle) {
            wp_deregister_style($handle);
        }

        foreach ([ASSET_CARD_MODULE, 'hexablock-asset-card-view-script-module', 'hexablock-asset-card-view-script-module-2'] as $module) {
            wp_deregister_script_module($module);
        }

        $resolver->flush();

        foreach (['stylesheet_directory', 'template_directory'] as $filter) {
            remove_filter($filter, $directory);
        }

        foreach (['stylesheet_directory_uri', 'template_directory_uri'] as $filter) {
            remove_filter($filter, $url);
        }

        $link !== null && unlink($link);
    }
}

/**
 * What the iframed editor of the post editor loads: the request is one of wp-admin, as it is when WordPress builds the
 * settings of the editor.
 */
/**
 * The warnings HexaBlock gives while the test runs: WordPress triggers them in debug mode only.
 *
 * @return list<string>
 */
function hexablock_warnings(Closure $run): array
{
    $warnings = [];

    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        if (! str_starts_with($message, 'HexaBlock: ')) {
            return false;
        }

        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    try {
        $run();
    } finally {
        restore_error_handler();
    }

    return $warnings;
}

/**
 * Checks that a warning matching the pattern was given in debug mode, and none without it.
 *
 * @param  list<string>  $warnings
 */
function expect_debug_warning(array $warnings, string $pattern): void
{
    if (WP_DEBUG) {
        expect($warnings)->not->toBe([])
            ->and($warnings[0])->toMatch($pattern);
    } else {
        expect($warnings)->toBe([]);
    }
}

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
 * What a page that holds the block loads: the block is rendered, then the styles, script modules and import map are
 * printed.
 *
 * @return array{styles: string, modules: string, imports: string}
 */
function site_assets(): array
{
    $styles = wp_styles();
    // A page has the scripts registry, which registers the modules of WordPress (@wordpress/interactivity...).
    wp_scripts();
    $queue = $styles->queue;
    $done = $styles->done;

    // With content: WordPress dequeues the assets of a block that renders nothing.
    do_blocks('<!-- wp:hexablock/asset-card --><div class="wp-block-hexablock-asset-card">Card</div><!-- /wp:hexablock/asset-card -->');

    // What wp_print_styles() prints, without the callbacks of its action a page has already removed (emoji styles).
    ob_start();
    $styles->do_items();
    $printed = (string) ob_get_clean();

    ob_start();
    wp_script_modules()->print_enqueued_script_modules();
    $modules = (string) ob_get_clean();

    ob_start();
    wp_script_modules()->print_import_map();
    $imports = (string) ob_get_clean();

    $styles->queue = $queue;
    $styles->done = $done;

    foreach ([ASSET_CARD_MODULE, 'hexablock-asset-card-view-script-module'] as $module) {
        wp_dequeue_script_module($module);
    }

    // WordPress 7.0+ prints a module once per request; the next test prints it again.
    $modulesPrinted = wp_script_modules();

    if (property_exists($modulesPrinted, 'done')) {
        (fn (): array => $this->done = [])->call($modulesPrinted);
    }

    return ['styles' => $printed, 'modules' => $modules, 'imports' => $imports];
}

it('loads the style.css of the theme instead of the block\'s, in the iframed editor and on the site', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block): void {
        $override = 'https://example.test/theme/hexablock/asset-card/style.css';

        expect($block)->toBeInstanceOf(WP_Block_Type::class)
            ->and($block->style_handles ?? null)->toBe([ASSET_CARD_STYLE])
            ->and($block->view_script_module_ids ?? null)->toBe([ASSET_CARD_MODULE])
            ->and(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe($override);

        $editor = iframed_editor_styles();
        $site = site_assets();

        expect($editor)->toContain($override)
            ->and($editor)->not->toContain('blocks/asset-card/style.css')
            ->and($site['styles'])->toContain($override)
            ->and($site['styles'])->not->toContain('blocks/asset-card/style.css')
            ->and($site['modules'])->toContain('https://example.test/theme/hexablock/asset-card/view.js?ver=abc123');
    });
});

it('keeps wp-components in the iframe next to the editor.css of the theme', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block): void {
        $editor = iframed_editor_styles();

        expect($block->editor_style_handles ?? null)->toBe(['wp-components', ASSET_CARD_EDITOR_STYLE])
            ->and($editor)->toContain("id='wp-components-css'")
            ->and($editor)->toContain('https://example.test/theme/hexablock/asset-card/editor.css')
            ->and($editor)->not->toContain('blocks/asset-card/editor.css');
    }, ['editorStyle' => ['wp-components', 'file:./editor.css']]);
});

it('replaces only the entry of the block that the override stands for, in every form WordPress reads', function (string $field, mixed $value, array $handles): void {
    wp_register_style('acme-extra', 'https://example.test/acme-extra.css');

    try {
        with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block) use ($field, $handles): void {
            $property = ['style' => 'style_handles', 'editorStyle' => 'editor_style_handles', 'viewScriptModule' => 'view_script_module_ids'][$field];

            expect($block->{$property} ?? null)->toBe($handles);
        }, [$field => $value]);
    } finally {
        wp_deregister_style('acme-extra');
    }
})->with([
    'style: a file' => ['style', 'file:./style.css', [ASSET_CARD_STYLE]],
    'style: a file without ./' => ['style', 'file:style.css', [ASSET_CARD_STYLE]],
    'style: a list of one file' => ['style', ['file:./style.css'], [ASSET_CARD_STYLE]],
    'style: a named handle, then the file' => ['style', ['acme-extra', 'file:./style.css'], ['acme-extra', ASSET_CARD_STYLE]],
    'style: the file, then a handle a partial block.json added' => ['style', ['file:./style.css', 'acme-extra'], [ASSET_CARD_STYLE, 'acme-extra']],
    'style: a named handle only' => ['style', 'acme-extra', ['acme-extra', ASSET_CARD_STYLE]],
    'style: a list of named handles only' => ['style', ['acme-extra'], ['acme-extra', ASSET_CARD_STYLE]],
    'style: another file of the block stays' => ['style', ['file:./style.css', 'file:./extra.css'], [ASSET_CARD_STYLE, 'hexablock-asset-card-style-2']],
    'style: the field left out' => ['style', null, [ASSET_CARD_STYLE]],
    'style: another file only' => ['style', 'file:./extra.css', ['hexablock-asset-card-style', ASSET_CARD_STYLE]],
    'editorStyle: a named handle only' => ['editorStyle', 'wp-components', ['wp-components', ASSET_CARD_EDITOR_STYLE]],
    'editorStyle: the file, then a named handle' => ['editorStyle', ['file:./editor.css', 'wp-components'], [ASSET_CARD_EDITOR_STYLE, 'wp-components']],
    'viewScriptModule: a list of one file' => ['viewScriptModule', ['file:./view.js'], [ASSET_CARD_MODULE]],
    'viewScriptModule: a module ID, then the file' => ['viewScriptModule', ['@wordpress/interactivity', 'file:./view.js'], ['@wordpress/interactivity', ASSET_CARD_MODULE]],
]);

it('keeps the files of the block another file of the field names, in the iframe', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (): void {
        $editor = iframed_editor_styles();

        expect($editor)->toContain('https://example.test/theme/hexablock/asset-card/style.css')
            ->and($editor)->toContain('blocks/asset-card/extra.css')
            ->and($editor)->not->toContain('blocks/asset-card/style.css');
    }, ['style' => ['file:./style.css', 'file:./extra.css']]);
});

it('does not override a field given as an argument of register_block_type()', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (): void {
        unregister_block_type('hexablock/asset-card');
        wp_deregister_style('hexablock-asset-card-style');

        $block = register_block_type(integration_assets('plugin/blocks/asset-card'), ['style' => 'file:./style.css']);

        expect($block->style_handles ?? null)->toBe(['hexablock-asset-card-style'])
            ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css');
    });
});

it('loses the override of a block registered a second time in the request, after the handles WordPress generated, with a warning', function (): void {
    with_asset_card(integration_assets('outside'), 'https://example.test/outside', function (): void {
        // The first registration left hexablock-asset-card-style, the block's own file.
        unregister_block_type('hexablock/asset-card');

        $warnings = hexablock_warnings(fn () => with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block): void {
            expect($block->style_handles ?? null)->toBe(['hexablock-asset-card-style'])
                ->and(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/theme/hexablock/asset-card/style.css');
        }));

        expect_debug_warning($warnings, '~^HexaBlock: the style handle "hexablock-asset-card-style" is already registered~');
    });
});

it('loads the override once when two sets of hooks are registered', function (): void {
    with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (WP_Block_Type|false $block): void {
        expect($block->style_handles ?? null)->toBe([ASSET_CARD_STYLE])
            ->and($block->editor_style_handles ?? null)->toBe(['wp-components', ASSET_CARD_EDITOR_STYLE])
            ->and($block->view_script_module_ids ?? null)->toBe([ASSET_CARD_MODULE]);
    }, ['editorStyle' => ['wp-components', 'file:./editor.css']], instances: 2);
});

it('keeps the dependencies of an overridden view.js when two sets of hooks are registered', function (): void {
    with_asset_card(integration_assets('module-theme'), 'https://example.test/module-theme', function (WP_Block_Type|false $block): void {
        $site = site_assets();
        $imports = array_keys(json_decode(trim(strip_tags($site['imports'])), true)['imports'] ?? []);

        expect($block->view_script_module_ids ?? null)->toBe([ASSET_CARD_MODULE])
            ->and($site['modules'])->toContain('https://example.test/module-theme/hexablock/asset-card/view.js?ver=')
            // Those of build/view.asset.php, next to the view script of the block the override replaces.
            ->and($imports)->toContain('@wordpress/a11y');
    }, ['viewScriptModule' => 'file:./build/view.js'], instances: 2);
});

it('serves the override from the theme\'s Vite build when a plugin registered its hooks first, with the dependencies of the block\'s file', function (): void {
    $build = new ViteBuild(integration_assets('vite'), 'https://example.test/vite-theme');

    // WordPress loads the plugins before the theme: the plugin's set (no build) reads the block first, the theme's set
    // (its Vite build) last.
    with_asset_card(integration_assets('vite'), 'https://example.test/vite-theme', function (WP_Block_Type|false $block): void {
        $site = site_assets();

        expect($block->style_handles ?? null)->toBe([ASSET_CARD_STYLE])
            ->and(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/vite-theme/build/assets/style-4f2a9c.css')
            ->and($site['modules'])->toContain('src="https://example.test/vite-theme/build/assets/view-9c1d2e.js"')
            // build/view.asset.php, next to the view script of the block, which the plugin's set read.
            ->and(array_keys(json_decode(trim(strip_tags($site['imports'])), true)['imports'] ?? []))->toContain('@wordpress/a11y')
            // The stylesheets the built view script imports, from the theme's set.
            ->and($site['styles'])->toContain('https://example.test/vite-theme/build/assets/view-5e6f70.css');
    }, ['viewScriptModule' => 'file:./build/view.js'], vite: [], instances: 2, otherVite: [$build]);
});

it('keeps the override of the plugin\'s set, and says so in debug mode, when the theme\'s set cannot serve it', function (): void {
    $theme = integration_assets('vite-unbuilt');

    // The plugin's set serves the plain file; the theme's set, last, has a Vite build that is not built yet.
    $warnings = hexablock_warnings(fn () => with_asset_card($theme, 'https://example.test/vite-unbuilt', function (): void {
        expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/vite-unbuilt/hexablock/asset-card/style.css');
    }, vite: [], instances: 2, otherVite: [new ViteBuild($theme, 'https://example.test/vite-unbuilt')]));

    expect_debug_warning($warnings, '~^HexaBlock: .+/vite-unbuilt/hexablock/asset-card/style\.css belongs to the Vite build .+has no manifest.+ The override an earlier set of hooks registered stays\.$~');

    if (WP_DEBUG) {
        expect(implode("\n", $warnings))->not->toContain('The block keeps its own file');
    }
});

it('serves the file of the last set of hooks when two sets use resolvers that find different files', function (): void {
    // The theme's set looks in a directory of its own (another override folder), and registers last.
    $directory = WP_CONTENT_DIR.'/hexablock-pr-directory';
    mkdir($directory.'/asset-card', recursive: true);
    copy(integration_assets('theme/hexablock/asset-card/style.css'), $directory.'/asset-card/style.css');
    $theme = null;

    try {
        with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (): void {
            expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe(content_url('hexablock-pr-directory/asset-card/style.css'));
        }, configure: function () use ($directory, &$theme): void {
            $theme = BlockAssetHooksFactory::create(OverrideResolverFactory::create(themeDirectory: 'none')->addDirectory($directory));
            $theme->register();
        });
    } finally {
        $theme?->unregister();
        unlink($directory.'/asset-card/style.css');
        rmdir($directory.'/asset-card');
        rmdir($directory);
    }
});

it('does not load an overridden view.js as a module next to the block\'s classic view script, with a warning', function (): void {
    $warnings = hexablock_warnings(fn () => with_asset_card(integration_assets('module-theme'), 'https://example.test/module-theme', function (WP_Block_Type|false $block): void {
        expect($block->view_script_handles ?? null)->toBe(['hexablock-asset-card-view-script'])
            ->and($block->view_script_module_ids ?? [])->toBe([])
            ->and(site_assets()['modules'])->not->toContain('module-theme/hexablock/asset-card/view.js');
    }, ['viewScriptModule' => null, 'viewScript' => 'file:./view.js']));

    expect_debug_warning($warnings, '~which loads it as a classic script~');

    wp_deregister_script('hexablock-asset-card-view-script');
});

it('replaces the view script of a block built in a sub-folder, with the dependencies of its view.asset.php', function (): void {
    with_asset_card(integration_assets('module-theme'), 'https://example.test/module-theme', function (WP_Block_Type|false $block): void {
        $site = site_assets();

        expect($block->view_script_module_ids ?? null)->toBe([ASSET_CARD_MODULE])
            ->and($site['modules'])->toContain('https://example.test/module-theme/hexablock/asset-card/view.js?ver=')
            ->and($site['modules'])->not->toContain('blocks/asset-card/build/view.js')
            ->and(array_keys(json_decode(trim(strip_tags($site['imports'])), true)['imports'] ?? []))->toContain('@wordpress/a11y');
    }, ['viewScriptModule' => 'file:./build/view.js']);
});

it('keeps the file of the block for a plain file of a theme WordPress does not serve, and serves it from the build of a Pollora project', function (): void {
    $theme = integration_assets('pollora/themes/acme');

    // The theme of a Pollora project: outside the content directory, its URL points to a folder that serves nothing.
    $warnings = hexablock_warnings(fn () => with_asset_card($theme, content_url('themes/acme'), function (): void {
        expect(wp_styles()->registered[ASSET_CARD_STYLE] ?? null)->toBeNull()
            ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css');
    }, served: false));

    expect_debug_warning($warnings, '~^HexaBlock: no URL for .+/pollora/themes/acme/hexablock/asset-card/style\.css.+as in Pollora~');

    with_asset_card($theme, content_url('themes/acme'), function (): void {
        expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/build/theme/acme/assets/style-8a7b6c.css');
    }, vite: [ViteBuild::pollora($theme, integration_assets('pollora/public'), 'https://example.test')], served: false);
});

it('changes nothing when no file overrides the block', function (): void {
    with_asset_card(integration_assets('outside'), 'https://example.test/outside', function (WP_Block_Type|false $block): void {
        expect($block->style_handles ?? null)->toBe(['hexablock-asset-card-style'])
            ->and($block->editor_style_handles ?? null)->toBe(['wp-components', 'hexablock-asset-card-editor-style-2'])
            ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css');
    });
});

it('gives an overridden view.js the module dependencies of the block\'s view.asset.php when it has none of its own', function (): void {
    with_asset_card(integration_assets('module-theme'), 'https://example.test/module-theme', function (): void {
        $site = site_assets();

        expect($site['modules'])->toContain('https://example.test/module-theme/hexablock/asset-card/view.js?ver=')
            ->and($site['modules'])->not->toContain('ver=block-1')
            // WordPress 6.8 escapes the slashes of the import map.
            ->and(array_keys(json_decode(trim(strip_tags($site['imports'])), true)['imports'] ?? []))->toContain('@wordpress/interactivity');
    });
});

it('keeps the version and the path of the file when a filter moves its URL to a CDN', function (): void {
    $cdn = static fn (?string $url): string => str_replace('https://example.test', 'https://cdn.example.com', (string) $url);
    add_filter('pollora/hexablock/asset_url', $cdn);

    try {
        with_asset_card(integration_assets('theme'), 'https://example.test/theme', function (): void {
            $style = wp_styles()->registered[ASSET_CARD_STYLE] ?? null;
            $file = integration_assets('theme/hexablock/asset-card/style.css');

            expect($style?->src)->toBe('https://cdn.example.com/theme/hexablock/asset-card/style.css')
                ->and($style?->ver)->toBe((string) filemtime($file))
                ->and($style?->extra['path'] ?? null)->toBe(wp_normalize_path((string) realpath($file)));
        });
    } finally {
        remove_filter('pollora/hexablock/asset_url', $cdn);
    }
});

it('adds a stylesheet to the block, in the iframed editor and on the site, with wp_enqueue_block_style()', function (): void {
    // The site loads the styles of a block where it renders, as a block theme does: WordPress 6.8 does so for a classic
    // theme, such as the one of the suite, only when asked, and otherwise enqueues the stylesheet on every page.
    add_filter('should_load_separate_core_block_assets', '__return_true');

    try {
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
    } finally {
        remove_filter('should_load_separate_core_block_assets', '__return_true');
    }
});

it('sees a directory added to the resolver after the hooks were created with it', function (): void {
    with_asset_card(integration_assets('linked-theme'), 'https://example.test/linked', function (): void {
        expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/linked/overrides/asset-card/style.css');
    }, configure: function (OverrideResolver $resolver): void {
        $resolver->addDirectory(integration_assets('linked-theme/overrides'));
    });
});

/**
 * Links a fixture into a directory of WordPress for the time of the test, as a Composer path repository does.
 */
function with_link(string $target, string $link, Closure $test): void
{
    if (is_link($link)) {
        unlink($link);
    }

    symlink($target, $link);

    try {
        $test();
    } finally {
        unlink($link);
    }
}

it('serves the override of a plugin installed through a symbolic link, from the URL of the plugin', function (): void {
    $link = WP_PLUGIN_DIR.'/hexablock-pr-acme';

    with_link(integration_assets('packages/acme'), $link, function () use ($link): void {
        // What WordPress does for each active plugin as it loads it (wp-settings.php).
        wp_register_plugin_realpath($link.'/acme.php');

        try {
            with_asset_card(integration_assets('outside'), 'https://example.test/outside', function (): void {
                expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe(plugins_url('hexablock-pr-acme/overrides/asset-card/style.css'))
                    ->and(iframed_editor_styles())->toContain(plugins_url('hexablock-pr-acme/overrides/asset-card/style.css'));
            }, configure: function (OverrideResolver $resolver): void {
                // __DIR__ in the main file of the plugin: PHP resolves the link.
                $resolver->addDirectory(integration_assets('packages/acme').'/overrides');
            });
        } finally {
            unset($GLOBALS['wp_plugin_paths'][wp_normalize_path($link)]);
        }
    });
});

it('serves the override of a theme that sits in a linked folder', function (string $target, ?string $directory): void {
    // The themes folder WordPress serves, whatever theme folder the site of the suite registers for its own theme.
    $root = WP_CONTENT_DIR.'/themes';
    $link = $root.'/hexablock-pr-linked';
    $theme = static fn (): string => 'hexablock-pr-linked';
    $themeRoot = static fn (): string => $root;

    with_link(integration_assets($target), $link, function () use ($theme, $themeRoot, $target, $directory): void {
        add_filter('pre_option_stylesheet', $theme);
        add_filter('pre_option_template', $theme);
        add_filter('pre_option_stylesheet_root', $themeRoot);
        add_filter('pre_option_template_root', $themeRoot);

        try {
            $url = get_stylesheet_directory_uri();

            // The theme as WordPress sees it: through the link.
            with_asset_card(get_stylesheet_directory(), $url, function () use ($url, $directory): void {
                expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe($url.'/'.($directory ?? 'hexablock').'/asset-card/style.css');
            }, configure: $directory === null ? null : function (OverrideResolver $resolver) use ($target, $directory): void {
                // __DIR__ in its functions.php: the real folder.
                $resolver->addDirectory(integration_assets($target).'/'.$directory);
            });
        } finally {
            remove_filter('pre_option_stylesheet', $theme);
            remove_filter('pre_option_template', $theme);
            remove_filter('pre_option_stylesheet_root', $themeRoot);
            remove_filter('pre_option_template_root', $themeRoot);
        }
    });
})->with([
    'its hexablock folder' => ['theme', null],
    'a directory it registers from its real path' => ['linked-theme', 'overrides'],
]);

it('serves the override from a Vite build, from its dev server while it runs, and the block\'s own file without a manifest', function (): void {
    $hot = integration_assets('vite/hot');
    $build = new ViteBuild(integration_assets('vite'), 'https://example.test/vite-theme');

    try {
        with_asset_card(integration_assets('vite'), 'https://example.test/vite-theme', function (): void {
            $site = site_assets();

            expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe('https://example.test/vite-theme/build/assets/style-4f2a9c.css')
                ->and(iframed_editor_styles())->toContain('https://example.test/vite-theme/build/assets/style-4f2a9c.css')
                ->and($site['modules'])->toContain('src="https://example.test/vite-theme/build/assets/view-9c1d2e.js"')
                // The CSS the view script imports, with that of its chunks.
                ->and($site['styles'])->toContain('https://example.test/vite-theme/build/assets/view-5e6f70.css')
                ->and($site['styles'])->toContain('https://example.test/vite-theme/build/assets/shared-1a2b3c.css');
        }, vite: [$build]);

        file_put_contents($hot, 'http://localhost:5173');

        with_asset_card(integration_assets('vite'), 'https://example.test/vite-theme', function (): void {
            $editor = iframed_editor_styles();

            expect($editor)->toContain('http://localhost:5173/hexablock/asset-card/style.css')
                ->and($editor)->toContain('http://localhost:5173/hexablock/asset-card/editor.css')
                // No version on a module the dev server serves.
                ->and(site_assets()['modules'])->toContain('src="http://localhost:5173/hexablock/asset-card/view.js"');
        }, vite: [$build]);
    } finally {
        is_file($hot) && unlink($hot);
    }

    foreach (['vite-unbuilt' => 'has no manifest', 'vite-broken' => 'cannot be read as a Vite manifest'] as $theme => $problem) {
        $warnings = hexablock_warnings(fn () => with_asset_card(integration_assets($theme), 'https://example.test/'.$theme, function (): void {
            expect(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css')
                ->and(wp_styles()->registered[ASSET_CARD_STYLE] ?? null)->toBeNull();
        }, vite: [new ViteBuild(integration_assets($theme), 'https://example.test/'.$theme)]));

        expect_debug_warning($warnings, '~^HexaBlock: .+/'.$theme.'/hexablock/asset-card/style\.css belongs to the Vite build .+'.$problem.'~');
    }
});

/**
 * Makes the theme of the given slug, in a theme directory registered with register_theme_directory(), the active theme
 * (and its own parent) for the time of the test, as WordPress reads it from the options.
 */
function with_registered_theme(string $root, string $slug, Closure $test): void
{
    register_theme_directory($root);

    $theme = static fn (): string => $slug;
    $themeRoot = static fn (): string => $root;

    foreach (['stylesheet', 'template'] as $option) {
        add_filter('pre_option_'.$option, $theme);
        add_filter('pre_option_'.$option.'_root', $themeRoot);
    }

    try {
        $test();
    } finally {
        foreach (['stylesheet', 'template'] as $option) {
            remove_filter('pre_option_'.$option, $theme);
            remove_filter('pre_option_'.$option.'_root', $themeRoot);
        }

        $GLOBALS['wp_theme_directories'] = array_values(array_diff($GLOBALS['wp_theme_directories'], [$root]));
    }
}

it('serves the override of a theme in a theme directory registered under the WordPress directory', function (): void {
    $root = ABSPATH.'hexablock-pr-themes';

    with_link(integration_assets(), $root, function () use ($root): void {
        with_registered_theme($root, 'theme', function (): void {
            $url = get_stylesheet_directory_uri();

            // The URL WordPress gives a theme directory under the WordPress directory and outside the content directory.
            expect($url)->toBe(site_url('hexablock-pr-themes/theme'));

            with_asset_card(get_stylesheet_directory(), $url, function () use ($url): void {
                expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe($url.'/hexablock/asset-card/style.css');
            }, served: false);
        });
    });
});

it('keeps the file of the block, with a warning, for a theme in a theme directory WordPress gives no URL', function (bool $filtered): void {
    // The fixtures sit outside the WordPress, content and plugins directories: get_theme_root_uri() gives the path,
    // unless a callback gives a URL (Pollora gives the themes folder of the content directory, which serves nothing).
    $root = integration_assets();
    $uri = static fn (): string => content_url('themes');
    $filtered && add_filter('theme_root_uri', $uri);

    try {
        with_registered_theme($root, 'theme', function () use ($root, $filtered): void {
            expect(str_starts_with(get_stylesheet_directory_uri(), 'http'))->toBe($filtered);

            $warnings = hexablock_warnings(fn () => with_asset_card(get_stylesheet_directory(), get_stylesheet_directory_uri(), function (): void {
                expect(wp_styles()->registered[ASSET_CARD_STYLE] ?? null)->toBeNull()
                    ->and(wp_styles()->registered['hexablock-asset-card-style']->src ?? '')->toEndWith('blocks/asset-card/style.css');
            }, served: false));

            expect_debug_warning($warnings, '~^HexaBlock: no URL for '.preg_quote(wp_normalize_path($root), '~').'/theme/hexablock/asset-card/style\.css.+register_theme_directory\(\)~');
        });
    } finally {
        remove_filter('theme_root_uri', $uri);
    }
})->with(['without a callback' => false, 'with a theme_root_uri callback' => true]);

it('serves a file of a theme WordPress gives no URL from the content directory its folder links to', function (): void {
    // A theme directory registered outside WordPress, whose theme folder is a link to a folder of the content directory.
    $real = WP_CONTENT_DIR.'/hexablock-pr-real';
    $root = sys_get_temp_dir().'/hexablock-pr-themes-'.bin2hex(random_bytes(4));
    mkdir($real.'/hexablock/asset-card', recursive: true);
    copy(integration_assets('theme/hexablock/asset-card/style.css'), $real.'/hexablock/asset-card/style.css');
    mkdir($root);

    try {
        with_link($real, $root.'/acme', function () use ($root): void {
            with_registered_theme($root, 'acme', function (): void {
                with_asset_card(get_stylesheet_directory(), get_stylesheet_directory_uri(), function (): void {
                    // Not the path get_theme_root_uri() gives as the URL of the theme.
                    expect(wp_styles()->registered[ASSET_CARD_STYLE]->src ?? null)->toBe(content_url('hexablock-pr-real/hexablock/asset-card/style.css'));
                }, served: false);
            });
        });
    } finally {
        unlink($real.'/hexablock/asset-card/style.css');
        rmdir($real.'/hexablock/asset-card');
        rmdir($real.'/hexablock');
        rmdir($real);
        rmdir($root);
    }
});

it('serves the files of the new theme to a block registered after a switch of theme or of site', function (string $action): void {
    $root = WP_CONTENT_DIR.'/themes';
    $active = 'hexablock-pr-first';
    $theme = static function () use (&$active): string {
        return $active;
    };
    $themeRoot = static fn (): string => $root;

    with_link(integration_assets('theme'), $root.'/hexablock-pr-first', function () use ($root, &$active, $theme, $themeRoot, $action): void {
        with_link(integration_assets('bedrock/web/app/themes/child'), $root.'/hexablock-pr-second', function () use ($root, &$active, $theme, $themeRoot, $action): void {
            foreach (['stylesheet', 'template'] as $option) {
                add_filter('pre_option_'.$option, $theme);
                add_filter('pre_option_'.$option.'_root', $themeRoot);
            }

            // Each theme is served from a URL of its own (a site of its own), not from that of the content directory:
            // a URL read before the switch would be wrong after it.
            $themeUrl = static function () use (&$active): string {
                return 'https://'.$active.'.example.test';
            };
            add_filter('stylesheet_directory_uri', $themeUrl);
            add_filter('template_directory_uri', $themeUrl);

            $resolver = OverrideResolverFactory::create();
            $resolver->flush();
            $hooks = BlockAssetHooksFactory::create($resolver);
            $hooks->register();
            $register = static function (): string {
                if (WP_Block_Type_Registry::get_instance()->is_registered('hexablock/asset-card')) {
                    unregister_block_type('hexablock/asset-card');
                }

                register_block_type(integration_assets('plugin/blocks/asset-card'));

                return wp_styles()->registered[ASSET_CARD_STYLE]->src ?? '';
            };

            try {
                expect($register())->toBe('https://hexablock-pr-first.example.test/hexablock/asset-card/style.css');

                // What switch_theme() fires once the options hold the new theme, or switch_to_blog() once it is on a
                // site whose theme is another. The site of the suite is a single site: the theme of the other site is
                // given by the options, and the hook carries the current site (WordPress fires it for that one too,
                // and a site that does not exist would leave the roles of the suite empty).
                $active = 'hexablock-pr-second';
                do_action($action, ...($action === 'switch_theme'
                    ? ['hexablock-pr-second', wp_get_theme('hexablock-pr-second', $root), wp_get_theme('hexablock-pr-first', $root)]
                    : [get_current_blog_id(), get_current_blog_id(), 'switch']));

                expect($register())->toBe('https://hexablock-pr-second.example.test/hexablock/asset-card/style.css');
            } finally {
                $hooks->unregister();
                unregister_block_type('hexablock/asset-card');

                foreach ([ASSET_CARD_STYLE, ASSET_CARD_EDITOR_STYLE, 'hexablock-asset-card-style', 'hexablock-asset-card-editor-style-2'] as $handle) {
                    wp_deregister_style($handle);
                }

                foreach ([ASSET_CARD_MODULE, 'hexablock-asset-card-view-script-module'] as $module) {
                    wp_deregister_script_module($module);
                }

                $resolver->flush();

                foreach (['stylesheet', 'template'] as $option) {
                    remove_filter('pre_option_'.$option, $theme);
                    remove_filter('pre_option_'.$option.'_root', $themeRoot);
                }

                remove_filter('stylesheet_directory_uri', $themeUrl);
                remove_filter('template_directory_uri', $themeUrl);
            }
        });
    });
})->with(['switch_theme', 'switch_blog']);
