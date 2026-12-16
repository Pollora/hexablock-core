<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;

/*
 * The theme.json contract against a real WordPress: the defaults of a block land in the default layer, a theme's
 * theme.json (block or classic theme) or the theme layer of a classic theme without one replaces them, and both the
 * site and the editor receive the result.
 */

const HEXABLOCK_SWATCH_DEFAULT = 'background-color: var(--wp--preset--color--swatch-blue, #1d4ed8)';

function theme_json_fixtures(string $path = ''): string
{
    return dirname(__DIR__).'/Fixtures/theme-json'.($path === '' ? '' : '/'.$path);
}

function use_test_theme(string $stylesheet): void
{
    switch_theme($stylesheet);
    WP_Theme_JSON_Resolver::clean_cached_data();
    wp_clean_theme_json_cache();
}

/** The block styles the site prints, as wp_enqueue_global_styles() adds them to the global-styles stylesheet. */
function site_block_css(): string
{
    wp_deregister_style('global-styles');
    wp_register_style('global-styles', false);
    wp_add_global_styles_for_blocks();
    $css = wp_styles()->get_data('global-styles', 'after');

    return is_array($css) ? implode("\n", $css) : '';
}

/** The global styles the block editor receives in its settings. */
function editor_css(): string
{
    $settings = get_block_editor_settings([], new WP_Block_Editor_Context(['name' => 'core/edit-post']));
    $styles = array_filter($settings['styles'] ?? [], static fn (array $style): bool => ($style['isGlobalStyles'] ?? false) === true);

    return implode("\n", array_column($styles, 'css'));
}

function editor_gets_global_styles_without_theme_json(): bool
{
    // WordPress 6.8 and 6.9 send the block styles to the editor only when the theme has a theme.json (block-editor.php).
    return version_compare((string) get_bloginfo('version'), '7.0', '>=');
}

beforeEach(function (): void {
    global $wp_theme_directories;

    if (! in_array(theme_json_fixtures('themes'), $wp_theme_directories, true)) {
        register_theme_directory(theme_json_fixtures('themes'));
        wp_clean_themes_cache();
    }

    $this->stylesheet = get_stylesheet();
    $this->hooks = new ThemeJsonDefaultsHooks;
    $this->hooks->register();
    $this->registered = [];

    foreach (['swatch', 'plain'] as $block) {
        $this->registered[] = register_block_type(theme_json_fixtures('blocks/'.$block))->name;
    }

    use_test_theme('hexablock-test-classic-bare');
});

afterEach(function (): void {
    foreach ($this->registered as $name) {
        unregister_block_type($name);
    }

    $this->hooks->unregister();
    use_test_theme($this->stylesheet);
});

it('puts the settings and styles of the block in the default layer, under its name', function (): void {
    $core = WP_Theme_JSON_Resolver::get_core_data()->get_raw_data();

    expect($core['styles']['blocks']['hexablock/swatch'] ?? null)->toBe([
        'color' => ['background' => 'var(--wp--preset--color--swatch-blue, #1d4ed8)', 'text' => '#ffffff'],
        'spacing' => ['padding' => '1rem'],
    ])
        ->and($core['settings']['blocks']['hexablock/swatch']['color']['palette'] ?? null)
        ->toBe(['default' => [['slug' => 'swatch-blue', 'color' => '#1d4ed8', 'name' => 'Swatch blue']]])
        ->and($core['styles']['blocks'] ?? [])->not->toHaveKey('hexablock/plain');
});

it('gives the settings of the block to the editor controls', function (): void {
    expect(wp_get_global_settings(['blocks', 'hexablock/swatch', 'color', 'palette', 'default']))
        ->toBe([['slug' => 'swatch-blue', 'color' => '#1d4ed8', 'name' => 'Swatch blue']]);
});

it('styles the block with its defaults when the theme sets nothing', function (): void {
    expect(site_block_css())->toContain('.wp-block-hexablock-swatch')->toContain(HEXABLOCK_SWATCH_DEFAULT)->toContain('padding: 1rem;');

    if (editor_gets_global_styles_without_theme_json()) {
        expect(editor_css())->toContain(HEXABLOCK_SWATCH_DEFAULT)->toContain('padding: 1rem;');
    } else {
        expect(editor_css())->not->toContain(HEXABLOCK_SWATCH_DEFAULT);
    }
});

it('lets the theme.json of a theme replace the defaults, on the site and in the editor', function (string $theme, string $background, string $padding): void {
    use_test_theme($theme);

    foreach (['site' => site_block_css(), 'editor' => editor_css()] as $css) {
        expect($css)->toContain('background-color: '.$background)
            ->toContain('padding: '.$padding.';')
            ->not->toContain(HEXABLOCK_SWATCH_DEFAULT)
            ->not->toContain('padding: 1rem;')
            // what the theme leaves out keeps the default of the block
            ->toContain('color: #ffffff');
    }
})->with([
    'block theme' => ['hexablock-test-block', '#dc2626', '3rem'],
    'classic theme with theme.json' => ['hexablock-test-classic', '#16a34a', '2rem'],
]);

it('lets a classic theme without theme.json replace the defaults from its theme layer', function (): void {
    $filter = static fn (WP_Theme_JSON_Data $data): WP_Theme_JSON_Data => $data->update_with([
        'version' => 3,
        'styles' => ['blocks' => ['hexablock/swatch' => ['color' => ['background' => '#9333ea'], 'spacing' => ['padding' => '2.5rem']]]],
    ]);
    add_filter('wp_theme_json_data_theme', $filter);
    use_test_theme('hexablock-test-classic-bare');

    try {
        expect(site_block_css())->toContain('background-color: #9333ea')->toContain('padding: 2.5rem;')->not->toContain(HEXABLOCK_SWATCH_DEFAULT);

        if (editor_gets_global_styles_without_theme_json()) {
            expect(editor_css())->toContain('background-color: #9333ea')->not->toContain(HEXABLOCK_SWATCH_DEFAULT);
        }
    } finally {
        remove_filter('wp_theme_json_data_theme', $filter);
    }
});

it('gives its defaults to a block registered after WordPress built its theme.json data', function (): void {
    expect(WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data()['styles']['blocks'] ?? [])->not->toHaveKey('hexablock/late');

    $this->registered[] = register_block_type(theme_json_fixtures('blocks/late'))->name;

    expect(WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data()['styles']['blocks']['hexablock/late'] ?? null)
        ->toBe(['spacing' => ['margin' => ['top' => '7px']]])
        ->and(site_block_css())->toContain('margin-top: 7px')->toContain(HEXABLOCK_SWATCH_DEFAULT);
});

it('leaves out a malformed theme.json without breaking the site, and warns in debug mode only', function (): void {
    $warnings = [];
    // the warning is recorded, not raised: the suite fails on PHP warnings
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    try {
        $this->registered[] = register_block_type(theme_json_fixtures('blocks/broken'))->name;

        expect(site_block_css())->toContain(HEXABLOCK_SWATCH_DEFAULT)
            ->and(WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data()['styles']['blocks'] ?? [])->not->toHaveKey('hexablock/broken')
            ->and($warnings)->toHaveCount(WP_DEBUG ? 1 : 0);

        if (WP_DEBUG) {
            expect($warnings[0])->toContain('hexablock/broken')->toContain('not valid JSON');
        }
    } finally {
        restore_error_handler();
    }
});
