<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Blocks;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressThemeJsonSchema;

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

/**
 * Runs a theme of tests/Fixtures/theme-json/themes, or the theme of the site again with null. The site of the suite
 * already chooses its theme through the pre_option filters (tests/Fixtures/integration/mu-plugins), which switch_theme()
 * cannot override: the theme under test is chosen the same way, after them.
 */
function use_test_theme(?string $stylesheet): void
{
    static $filters = [];

    foreach ($filters as [$hook, $callback]) {
        remove_filter($hook, $callback, PHP_INT_MAX);
    }

    $filters = [];

    if ($stylesheet !== null) {
        $name = static fn (): string => $stylesheet;
        $root = static fn (): string => theme_json_fixtures('themes');

        foreach (['stylesheet', 'template'] as $option) {
            $filters[] = ['pre_option_'.$option, $name];
            $filters[] = ['pre_option_'.$option.'_root', $root];
        }

        foreach ($filters as [$hook, $callback]) {
            add_filter($hook, $callback, PHP_INT_MAX);
        }
    }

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

    $this->hooks = new ThemeJsonDefaultsHooks;
    // The suite runs after init, when register() warns in debug mode (see the test below): not what is tested here.
    set_error_handler(static fn (): bool => true, E_USER_WARNING);

    try {
        $this->hooks->register();
    } finally {
        restore_error_handler();
    }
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
    use_test_theme(null);
});

it('puts the settings and styles of the block in the default layer, under its name', function (): void {
    $core = WP_Theme_JSON_Resolver::get_core_data()->get_raw_data();

    expect($core['styles']['blocks']['hexablock/swatch'] ?? null)->toBe([
        'color' => ['background' => 'var(--wp--preset--color--swatch-blue, #1d4ed8)', 'text' => '#ffffff'],
        'spacing' => ['padding' => '1rem'],
    ])
        ->and($core['settings']['blocks']['hexablock/swatch']['color']['custom'] ?? null)->toBeFalse()
        ->and($core['styles']['blocks'] ?? [])->not->toHaveKey('hexablock/plain');
});

it('gives the settings of the block to the editor controls', function (): void {
    expect(wp_get_global_settings(['blocks', 'hexablock/swatch', 'color', 'custom']))->toBeFalse();
});

it('lets the settings of a theme replace the settings of the block', function (): void {
    use_test_theme('hexablock-test-block');

    expect(wp_get_global_settings(['blocks', 'hexablock/swatch', 'color', 'custom']))->toBeTrue();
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

it('keeps the defaults of a block when WordPress refuses a second registration of its name', function (): void {
    add_filter('doing_it_wrong_trigger_error', '__return_false');

    try {
        // Same name, from a folder without theme.json: WordPress says "already registered" and keeps the first one.
        expect(register_block_type(theme_json_fixtures('blocks/swatch-copy')))->toBeFalse();
    } finally {
        remove_filter('doing_it_wrong_trigger_error', '__return_false');
    }

    expect(site_block_css())->toContain(HEXABLOCK_SWATCH_DEFAULT);
});

it('files the defaults under the name given to register_block_type()', function (): void {
    $this->registered[] = register_block_type(theme_json_fixtures('blocks/late'), ['name' => 'acme/late'])->name;

    $blocks = WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data()['styles']['blocks'] ?? [];

    expect($blocks['acme/late'] ?? null)->toBe(['spacing' => ['margin' => ['top' => '7px']]])
        ->and($blocks)->not->toHaveKey('hexablock/late');
});

it('keeps the style variations of a block registered before the data is read', function (): void {
    register_block_style('hexablock/swatch', ['name' => 'outline', 'label' => 'Outline']);
    WP_Theme_JSON_Resolver::clean_cached_data();
    wp_clean_theme_json_cache();

    try {
        expect(WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data()['styles']['blocks']['hexablock/swatch']['variations']['outline'] ?? null)
            ->toBe(['border' => ['width' => '3px', 'style' => 'dashed']]);

        // WordPress prints the CSS of a variation when a block that uses it renders.
        $html = do_blocks('<!-- wp:hexablock/swatch {"className":"is-style-outline"} /-->');
        $css = wp_styles()->get_data('block-style-variation-styles', 'after');

        expect($html)->toContain('is-style-outline')
            ->and(is_array($css) ? implode("\n", $css) : '')->toContain('border-width: 3px')->toContain('border-style: dashed');
    } finally {
        unregister_block_style('hexablock/swatch', 'outline');
    }
});

it('leaves out every preset of the running WordPress', function (): void {
    expect(ThemeJsonDefaultsHooks::presetPaths())->toContain(...array_column(WP_Theme_JSON::PRESETS_METADATA, 'path'));
});

it('knows every preset of the supported WordPress versions without reading them at runtime', function (): void {
    // Checked against 6.8 to 7.2: a later version that adds a type is covered at runtime by presetPaths() (test above).
    $known = version_compare((string) get_bloginfo('version'), '7.3', '<')
        ? BlockThemeJson::PRESET_PATHS
        : ThemeJsonDefaultsHooks::presetPaths();

    expect($known)->toContain(...array_column(WP_Theme_JSON::PRESETS_METADATA, 'path'));
});

it('warns in debug mode only when it is turned on after init', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    $hooks = new ThemeJsonDefaultsHooks;

    try {
        $hooks->register();
    } finally {
        restore_error_handler();
        $hooks->unregister(); // hooked for this test only
    }

    expect($warnings)->toHaveCount(WP_DEBUG ? 1 : 0);
});

/**
 * Loads WordPress in a new process, with a plugin that turns the defaults on from the hook given (early/mu-plugins).
 *
 * @return array{warnings: list<string>, styles: mixed}
 */
function load_site_with_defaults_on(string $hook): array
{
    $process = proc_open([PHP_BINARY, theme_json_fixtures('early/load-site.php'), $hook], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->not->toBeFalse();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $lines = explode("\n", trim((string) $output));
    $result = json_decode((string) end($lines), true);

    expect($result)->toBeArray("The site did not load: {$output}{$errors}");

    return $result;
}

it('does not warn when a plugin turns it on from an init callback that runs before its blocks, and finds them', function (): void {
    $site = load_site_with_defaults_on('init');

    expect($site['warnings'])->toBe([])
        ->and($site['styles']['color']['background'] ?? null)->toBe('var(--wp--preset--color--swatch-blue, #1d4ed8)');
});

it('still warns, in debug mode only, when a plugin turns it on after init', function (): void {
    $site = load_site_with_defaults_on('wp_loaded');

    expect($site['warnings'])->toHaveCount(WP_DEBUG ? 1 : 0)
        ->and($site['styles'])->toBeNull();

    if (WP_DEBUG) {
        expect($site['warnings'][0])->toContain('ThemeJsonDefaultsHooks::register()', 'after init');
    }
});

it('does not give a block registered by name the theme.json of a registration WordPress refused', function (): void {
    add_filter('doing_it_wrong_trigger_error', '__return_false');

    try {
        // Same name as hexablock/swatch, from a folder whose theme.json sets another background: refused.
        expect(register_block_type(theme_json_fixtures('blocks/swatch-other')))->toBeFalse();
    } finally {
        remove_filter('doing_it_wrong_trigger_error', '__return_false');
    }

    // The block registered again by name, without a block.json: the file of the refused registration is not taken.
    // The theme.json recorded for the block before it was unregistered stays (a limit, see the README): WordPress
    // fires no action when a block is unregistered.
    unregister_block_type('hexablock/swatch');
    expect(register_block_type('hexablock/swatch', ['title' => 'By name']))->toBeInstanceOf(WP_Block_Type::class);

    expect(site_block_css())->toContain(HEXABLOCK_SWATCH_DEFAULT)->not->toContain('#abcdef');
});

it('reports in debug mode only what WordPress leaves out of a block theme.json, and merges what it keeps', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    try {
        $this->registered[] = register_block_type(theme_json_fixtures('blocks/malformed'))->name;
        $raw = WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
        $css = site_block_css();
        $first = count($warnings);

        // WordPress builds its data again from scratch, the defaults of the block included: the file is not checked again.
        WP_Theme_JSON_Resolver::clean_cached_data();
        wp_clean_theme_json_cache();
        $again = WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
    } finally {
        restore_error_handler();
    }

    expect($raw['styles']['blocks']['hexablock/malformed'] ?? null)->toBe(['color' => ['text' => '#123456']])
        ->and($raw['settings']['blocks']['hexablock/malformed'] ?? null)->toBe(['spacing' => ['padding' => true]])
        ->and($css)->toContain('color: #123456')
        ->and($again['styles']['blocks']['hexablock/malformed'] ?? null)->toBe(['color' => ['text' => '#123456']])
        ->and($first)->toBe(WP_DEBUG ? 1 : 0)
        ->and($warnings)->toHaveCount(WP_DEBUG ? 1 : 0, implode("\n", $warnings));

    if (WP_DEBUG) {
        expect($warnings[0])->toContain(
            'hexablock/malformed',
            'malformed/theme.json',
            '"settings.color", "settings.spacing.nope", "styles.color.nope", "styles.elements.nope", "styles.blocks"',
        );
    }
});

it('reports, of each shape a block theme.json may take, only what WordPress leaves out', function (array $settings, array $styles, array $leftOut): void {
    register_block_type('hexablock/shape', ['title' => 'Shape']);
    register_block_style('hexablock/shape', ['name' => 'outline', 'label' => 'Outline']);

    try {
        expect((new WordPressThemeJsonSchema)->leftOut('hexablock/shape', 3, $settings, $styles))->toBe($leftOut);
    } finally {
        unregister_block_style('hexablock/shape', 'outline');
        unregister_block_type('hexablock/shape');
    }
})->with([
    // Left out by WordPress: reported.
    'a group that is not an object' => [['color' => 'red'], [], ['settings.color']],
    'an unknown setting' => [['nope' => ['a' => true]], [], ['settings.nope']],
    'an unknown key in a group' => [['color' => ['nope' => true, 'custom' => false]], [], ['settings.color.nope']],
    'the only key of a group, unknown: the key, not the group WordPress removes once empty' => [['color' => ['nope' => true]], [], ['settings.color.nope']],
    'an unknown key deep in a group' => [[], ['spacing' => ['padding' => ['top' => '1rem']], 'elements' => ['link' => [':nope' => ['color' => ['text' => '#f00']]]]], ['styles.elements.link.:nope']],
    'settings of other blocks inside the block' => [['blocks' => ['core/paragraph' => ['color' => ['custom' => false]]]], [], ['settings.blocks']],
    'a style group that is not an object' => [[], ['color' => 'red'], ['styles.color']],
    'an unknown style' => [[], ['nope' => ['a' => 'b']], ['styles.nope']],
    'an unknown property' => [[], ['color' => ['nope' => 'b', 'text' => '#000']], ['styles.color.nope']],
    'elements that are not an object' => [[], ['elements' => 'x'], ['styles.elements']],
    'an unknown element' => [[], ['elements' => ['nope' => ['color' => ['text' => '#f00']], 'link' => ['color' => ['text' => '#f00']]]], ['styles.elements.nope']],
    'styles of other blocks inside the block' => [[], ['blocks' => ['core/paragraph' => ['color' => ['text' => '#f00']]]], ['styles.blocks']],
    'variations that are not an object' => [[], ['variations' => 'x'], ['styles.variations']],
    'an unknown property in a registered variation' => [[], ['variations' => ['outline' => ['nope' => 'x', 'color' => ['text' => '#000']]]], ['styles.variations.outline.nope']],
    // Kept by WordPress as they are, whatever their shape: not reported (a limit, see the README).
    'a list where an object is expected' => [['color' => ['red']], ['color' => ['red']], []],
    'a value of another type' => [['color' => ['custom' => 'yes']], ['color' => ['background' => 12], 'spacing' => ['padding' => ['top' => ['1rem']]]], []],
    'a list where a value is expected' => [[], ['spacing' => ['padding' => ['1rem']]], []],
    // Accepted, or not the file's fault: not reported.
    'custom properties, as deep as wanted' => [['custom' => ['a' => ['b' => 1]]], [], []],
    'appearanceTools, which WordPress replaces with the settings it stands for' => [['appearanceTools' => true], [], []],
    'a variation whose style is not registered yet' => [[], ['variations' => ['later' => ['color' => ['text' => '#000']]]], []],
    'valid elements, pseudo-classes and variations' => [[], ['elements' => ['link' => ['color' => ['text' => 'red'], ':hover' => ['color' => ['text' => 'blue']]], 'h1' => ['typography' => ['fontSize' => '2rem']]], 'variations' => ['outline' => ['border' => ['width' => '3px']]]], []],
]);

it('reports nothing for a block that is not registered, whose settings WordPress files nowhere', function (): void {
    expect((new WordPressThemeJsonSchema)->leftOut('hexablock/unregistered', 3, ['nope' => true], ['nope' => 'x']))->toBe([]);
});

it('reports nothing for a setting renamed by the migration of an older schema', function (): void {
    register_block_type('hexablock/shape', ['title' => 'Shape']);

    try {
        // Version 1 names it customRadius; WordPress migrates it to border.radius.
        expect((new WordPressThemeJsonSchema)->leftOut('hexablock/shape', 1, ['border' => ['customRadius' => true]], []))->toBe([]);
    } finally {
        unregister_block_type('hexablock/shape');
    }
});

it('knows the style variations a block declares in its block.json, as WordPress does', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    try {
        // block.json: "styles": [{"name": "outline"}]; theme.json: styles.variations.outline with an unknown key.
        $this->registered[] = register_block_type(theme_json_fixtures('blocks/styled'))->name;
        $raw = WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
    } finally {
        restore_error_handler();
    }

    expect($raw['styles']['blocks']['hexablock/styled']['variations']['outline'] ?? null)->toBe(['color' => ['text' => '#0f0f0f']])
        ->and($warnings)->toHaveCount(WP_DEBUG ? 1 : 0, implode("\n", $warnings));

    if (WP_DEBUG) {
        expect($warnings[0])->toContain('"styles.variations.outline.nope"')->not->toContain('"styles.variations.outline"');
    }
});

it('reports nothing for a valid variation of a style the block.json of the block declares', function (): void {
    register_block_type('hexablock/shape', ['title' => 'Shape', 'styles' => [['name' => 'outline', 'label' => 'Outline']]]);

    try {
        expect((new WordPressThemeJsonSchema)->leftOut('hexablock/shape', 3, [], ['variations' => ['outline' => ['border' => ['width' => '3px']]]]))->toBe([])
            ->and((new WordPressThemeJsonSchema)->leftOut('hexablock/shape', 3, [], ['variations' => ['outline' => ['nope' => 'x']]]))->toBe(['styles.variations.outline.nope']);
    } finally {
        unregister_block_type('hexablock/shape');
    }
});

it('does not check a variation whose style an override took out of the block.json: the merged metadata no longer has it', function (): void {
    // with_clean_blocks() comes from MetadataMergeTest: Blocks starts without overrides and gets back its own after.
    with_clean_blocks(function (): void {
        Blocks::extend('hexablock/styled')->removeStyle('outline');
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            register_block_type(theme_json_fixtures('blocks/styled'));
            $styles = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/styled')?->styles;
            WP_Theme_JSON_Resolver::get_merged_data();
        } finally {
            restore_error_handler();
            unregister_block_type('hexablock/styled');
        }

        // The theme.json of the block still has variations.outline.nope: reported when the style is there (test above).
        expect($styles)->toBe([])
            ->and($warnings)->toBe([]);
    });
});

it('cannot check variations that all have a number as name: WordPress reads them as a list and keeps them unchecked', function (): void {
    // A name no other test registers: WordPress keeps the style variations of a block name for the request.
    register_block_type('hexablock/numbered', ['title' => 'Numbered', 'styles' => [['name' => '1', 'label' => 'One'], ['name' => 'outline', 'label' => 'Outline']]]);

    try {
        $schema = new WordPressThemeJsonSchema;

        // The JSON of a file: {"1": ...} decodes to a key 1.
        expect($schema->leftOut('hexablock/numbered', 3, [], ['variations' => json_decode('{"1": {"nope": "x"}}', true)]))->toBe([])
            // With a name that is not a number beside it, WordPress checks them all, "1" included.
            ->and($schema->leftOut('hexablock/numbered', 3, [], ['variations' => json_decode('{"1": {"nope": "x", "color": {"text": "#000"}}, "outline": {"nope": "x"}}', true)]))
            ->toBe(['styles.variations.1.nope', 'styles.variations.outline.nope']);
    } finally {
        unregister_block_type('hexablock/numbered');
    }
});
