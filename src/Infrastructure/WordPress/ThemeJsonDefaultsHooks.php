<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\ThemeJson\BlockThemeJsonDefaults;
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
 * The blocks are found when WordPress reads their `block.json` (`block_type_metadata`, which gives the path of the
 * file): the callback only records the block and returns the metadata unchanged, so it does not disturb the other
 * callbacks of that filter. WordPress caches the default layer, but builds it again when a block registered since, so
 * a block that registers late still gets its defaults.
 */
final class ThemeJsonDefaultsHooks
{
    /** After the callbacks that change the metadata of a block: this one reads it only. */
    public const int PRIORITY = 30;

    public function __construct(
        public readonly BlockThemeJsonDefaults $defaults = new BlockThemeJsonDefaults(new LocalFiles, new LocalJsonFiles),
    ) {}

    /**
     * Hooks into WordPress. Call it before the blocks are registered (before `init`).
     */
    public function register(): void
    {
        add_filter('block_type_metadata', [$this, 'collect'], self::PRIORITY);
        add_filter('wp_theme_json_data_default', [$this, 'inject']);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata', [$this, 'collect'], self::PRIORITY);
        remove_filter('wp_theme_json_data_default', [$this, 'inject']);
    }

    /**
     * The callback of `block_type_metadata`: records a block that has a `theme.json` beside its `block.json`. The
     * blocks of WordPress itself never ship one, and are skipped without looking for the file.
     */
    public function collect(mixed $metadata): mixed
    {
        if (! is_array($metadata)) {
            return $metadata;
        }

        $name = $metadata['name'] ?? null;
        $file = $metadata['file'] ?? null;

        if (is_string($name) && is_string($file) && $file !== '' && ! str_starts_with($name, 'core/')) {
            $this->defaults->add($name, $file);
        }

        return $metadata;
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
