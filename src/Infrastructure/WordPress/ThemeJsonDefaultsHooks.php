<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\ThemeJson\BlockThemeJsonDefaults;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalJsonFiles;

/**
 * Adapter: puts the `theme.json` of each block in the lowest layer of WordPress's theme.json data, the `default` one
 * (`wp_theme_json_data_default`). WordPress merges the layers in the order default < blocks < theme < custom (the
 * Styles panel of the site editor), so what a theme's `theme.json` sets for a block replaces the block's default, and
 * WordPress prints a single rule for it: no CSS specificity to fight.
 *
 * ```php
 * (new ThemeJsonDefaultsHooks)->register(); // before the blocks register, so before init
 * ```
 *
 * The blocks are found in two steps. When WordPress has read a `block.json` (`block_type_metadata_settings`), the
 * engine notes the final name of the block (a `name` given to `register_block_type()` wins over the file's) and the
 * path of its file. The block is recorded only when WordPress accepts the registration (`register_block_type_args`,
 * which runs after the "already registered" check), so a refused registration never replaces the file of the block
 * already registered. Both callbacks return what they receive unchanged. WordPress caches the default layer, but builds
 * it again when a block registered since, so a block that registers late still gets its defaults.
 */
final class ThemeJsonDefaultsHooks
{
    /** After the callbacks that change the settings of a block: this one reads them only. */
    public const int PRIORITY = 30;

    /** @var array<string, string> the `block.json` of each block WordPress is about to register, by final name */
    private array $pending = [];

    public readonly BlockThemeJsonDefaults $defaults;

    /**
     * In debug mode (`WP_DEBUG`), the default defaults also check each file against the theme.json schema of the
     * running WordPress, to report what it would leave out; without it, nothing more runs.
     */
    public function __construct(?BlockThemeJsonDefaults $defaults = null)
    {
        $this->defaults = $defaults ?? new BlockThemeJsonDefaults(
            new LocalFiles,
            new LocalJsonFiles,
            self::presetPaths(),
            defined('WP_DEBUG') && (bool) constant('WP_DEBUG') ? new WordPressThemeJsonSchema : null,
        );
    }

    /**
     * The preset settings a block may not declare: the engine's list, plus the paths of `WP_Theme_JSON::PRESETS_METADATA`
     * in the running WordPress, so that a preset type added by a later version is left out too.
     *
     * @return list<array{string, string}>
     */
    public static function presetPaths(): array
    {
        $paths = BlockThemeJson::PRESET_PATHS;

        if (class_exists('WP_Theme_JSON') && defined('WP_Theme_JSON::PRESETS_METADATA')) {
            foreach ((array) constant('WP_Theme_JSON::PRESETS_METADATA') as $preset) {
                $path = is_array($preset) ? ($preset['path'] ?? null) : null;

                if (is_array($path) && count($path) === 2 && is_string($path[0] ?? null) && is_string($path[1] ?? null) && ! in_array([$path[0], $path[1]], $paths, true)) {
                    $paths[] = [$path[0], $path[1]];
                }
            }
        }

        return $paths;
    }

    /**
     * Hooks into WordPress. Call it before the blocks are registered: before `init`, or from an `init` callback that
     * runs before them. A block registered earlier is not found; debug mode says so when it is called after `init`.
     */
    public function register(): void
    {
        // did_action() counts init from the moment it starts: a callback of init itself is not "after init".
        if (function_exists('did_action') && did_action('init') > 0 && ! doing_action('init')) {
            wp_trigger_error('', 'HexaBlock: ThemeJsonDefaultsHooks::register() was called after init; the blocks registered before it get no theme.json defaults.', E_USER_WARNING);
        }

        add_filter('block_type_metadata_settings', [$this, 'collect'], self::PRIORITY, 2);
        add_filter('register_block_type_args', [$this, 'confirm'], self::PRIORITY, 2);
        add_filter('wp_theme_json_data_default', [$this, 'inject']);
        add_action('doing_it_wrong_run', [$this, 'refused']);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata_settings', [$this, 'collect'], self::PRIORITY);
        remove_filter('register_block_type_args', [$this, 'confirm'], self::PRIORITY);
        remove_filter('wp_theme_json_data_default', [$this, 'inject']);
        remove_action('doing_it_wrong_run', [$this, 'refused']);
        $this->pending = [];
    }

    /**
     * The callback of `block_type_metadata_settings`: notes the final name of a block read from a `block.json` and the
     * path of that file. The blocks of WordPress itself never ship a theme.json, and are skipped.
     */
    public function collect(mixed $settings, mixed $metadata = null): mixed
    {
        if (! is_array($settings) || ! is_array($metadata)) {
            return $settings;
        }

        $name = is_string($settings['name'] ?? null) && $settings['name'] !== '' ? $settings['name'] : ($metadata['name'] ?? null);
        $file = $metadata['file'] ?? null;

        if (is_string($name) && is_string($file) && $file !== '' && ! str_starts_with($name, 'core/')) {
            $this->pending[$name] = $file;
        }

        return $settings;
    }

    /**
     * The callback of `register_block_type_args`, which runs in the constructor of `WP_Block_Type`: for a registration
     * the registry accepts (after its "already registered" check), or a block type other code builds. Records the
     * block noted by collect(), if any.
     */
    public function confirm(mixed $args, mixed $name = null): mixed
    {
        if (is_string($name) && isset($this->pending[$name])) {
            $this->defaults->add($name, $this->pending[$name]);
            unset($this->pending[$name]);
        }

        return $args;
    }

    /**
     * The callback of `doing_it_wrong_run`, which WordPress runs, in every mode, when it refuses a registration
     * (`WP_Block_Type_Registry::register()`: a name already registered or not valid): forgets the block noted by
     * collect(), so that a later registration of the same name without a `block.json` does not take that file.
     */
    public function refused(mixed $function = null): void
    {
        if ($function === 'WP_Block_Type_Registry::register') {
            $this->pending = [];
        }
    }

    /**
     * The callback of `wp_theme_json_data_default`: merges the defaults of the blocks with `update_with()`, and
     * reports a file that was left out, in debug mode only (`wp_trigger_error()` prints nothing without `WP_DEBUG`).
     */
    public function inject(mixed $themeJson): mixed
    {
        // WordPress accepts a filter that returns another class with the same methods: only update_with() is needed.
        if (! is_object($themeJson) || ! method_exists($themeJson, 'update_with')) {
            return $themeJson;
        }

        foreach ($this->defaults->themeJson() as $document) {
            $themeJson->update_with($document);
        }

        foreach ($this->defaults->pullWarnings() as $warning) {
            wp_trigger_error('', 'HexaBlock: '.$warning, E_USER_WARNING);
        }

        return $themeJson;
    }
}
