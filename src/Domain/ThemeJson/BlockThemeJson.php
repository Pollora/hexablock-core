<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\ThemeJson;

use Closure;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidBlockThemeJsonException;

/**
 * The default settings and styles of one block, as its own `theme.json` declares them: the `settings` and `styles`
 * keys of that block only, without its name. The engine files them under the name of the block, where a theme's
 * `theme.json` sets the same keys (`settings.blocks["hexablock/card"]`, `styles.blocks["hexablock/card"]`).
 */
final readonly class BlockThemeJson
{
    /** The keys a block's theme.json may hold besides `settings` and `styles`. */
    private const array KNOWN_KEYS = ['$schema', 'version', 'settings', 'styles'];

    /**
     * The settings that define presets (`--wp--preset--*` values): the paths of `WP_Theme_JSON::PRESETS_METADATA` in
     * WordPress 6.8 to 7.2, plus `spacingScale`, which generates spacing presets at the top level of a theme.json. The
     * WordPress adapter adds the paths of the running version, so a preset type added later is left out as well.
     * A block may not declare presets: WordPress treats those of the default layer as its own, so a theme could not
     * replace them as it replaces styles (for most types, a theme preset with the same slug is dropped while a
     * `default*` setting such as `defaultPalette` is on, and the editor lists the default and theme sets apart).
     */
    public const array PRESET_PATHS = [
        ['color', 'palette'],
        ['color', 'gradients'],
        ['color', 'duotone'],
        ['typography', 'fontSizes'],
        ['typography', 'fontFamilies'],
        ['typography', 'textShadowPresets'],
        ['spacing', 'spacingSizes'],
        ['spacing', 'spacingScale'],
        ['shadow', 'presets'],
        ['dimensions', 'aspectRatios'],
        ['dimensions', 'dimensionSizes'],
        ['border', 'radiusSizes'],
    ];

    /**
     * @param  positive-int  $version  the theme.json schema the file follows
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $styles
     * @param  list<string>  $ignoredKeys  the top-level keys of the file that are left out, such as `customTemplates`
     * @param  list<string>  $ignoredPresets  the preset settings that are left out, such as `color.palette`
     */
    private function __construct(
        public string $block,
        public int $version,
        public array $settings,
        public array $styles,
        public array $ignoredKeys,
        public array $ignoredPresets = [],
    ) {}

    /**
     * @param  mixed  $data  the decoded file, JSON objects as associative arrays
     * @param  list<array{string, string}>  $presetPaths  the preset settings to leave out, as [group, key]
     *
     * @throws InvalidBlockThemeJsonException when the name is not a block name, the data is not an object, the version
     *                                        is missing or the settings or styles are not objects
     */
    public static function fromArray(string $block, mixed $data, array $presetPaths = self::PRESET_PATHS): self
    {
        // The pattern of WP_Block_Type_Registry::register().
        if (preg_match('~^[a-z0-9-]+/[a-z0-9-]+\z~', $block) !== 1) {
            throw InvalidBlockThemeJsonException::blockName($block);
        }

        if (! self::isObject($data)) {
            throw InvalidBlockThemeJsonException::notAnObject($block);
        }

        // WordPress drops a theme.json without a version (WP_Theme_JSON_Schema::migrate()): required here as well.
        $version = $data['version'] ?? null;

        if (! is_int($version) || $version < 1) {
            throw InvalidBlockThemeJsonException::version($block);
        }

        [$settings, $ignoredPresets] = self::withoutPresets(self::section($block, $data, 'settings'), $presetPaths);

        return new self(
            $block,
            $version,
            $settings,
            self::section($block, $data, 'styles'),
            array_values(array_map(strval(...), array_diff(array_keys($data), self::KNOWN_KEYS))),
            $ignoredPresets,
        );
    }

    /**
     * The places of a tree that another one, built from it, no longer holds: what a schema left out, as dotted paths
     * under the prefix. A schema also removes a group it emptied: when the group is one it knows (`$knows`, given
     * the path of keys under the prefix), the keys inside it are reported instead, so each path names the faulty key.
     *
     * @param  array<array-key, mixed>  $given
     * @param  array<array-key, mixed>  $kept
     * @param  (Closure(list<array-key>): bool)|null  $knows  whether the schema knows a group, when it removed it
     * @param  list<array-key>  $keys  the keys of the given tree under the prefix
     * @return list<string>
     */
    public static function missingPaths(array $given, array $kept, string $prefix, ?Closure $knows = null, array $keys = []): array
    {
        $paths = [];

        foreach ($given as $key => $value) {
            $path = $prefix.'.'.$key;
            $at = [...$keys, $key];

            if (! array_key_exists($key, $kept)) {
                $emptied = is_array($value) && $value !== [] && ! array_is_list($value) && $knows instanceof Closure && $knows($at);
                $paths = $emptied ? [...$paths, ...self::missingPaths($value, [], $path, $knows, $at)] : [...$paths, $path];
            } elseif (is_array($value) && is_array($kept[$key])) {
                $paths = [...$paths, ...self::missingPaths($value, $kept[$key], $path, $knows, $at)];
            }
        }

        return $paths;
    }

    public function isEmpty(): bool
    {
        return $this->settings === [] && $this->styles === [];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private static function section(string $block, array $data, string $key): array
    {
        $section = $data[$key] ?? [];

        if (! self::isObject($section)) {
            throw InvalidBlockThemeJsonException::section($block, $key);
        }

        /** @var array<string, mixed> $section */
        return $section;
    }

    /**
     * The settings without their presets, and the paths of the presets removed. A group left empty is removed too.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<array{string, string}>  $presetPaths
     * @return array{array<string, mixed>, list<string>}
     */
    private static function withoutPresets(array $settings, array $presetPaths): array
    {
        $ignored = [];

        foreach ($presetPaths as [$group, $key]) {
            if (! is_array($settings[$group] ?? null) || ! array_key_exists($key, $settings[$group])) {
                continue;
            }

            unset($settings[$group][$key]);
            $ignored[] = $group.'.'.$key;

            if ($settings[$group] === []) {
                unset($settings[$group]);
            }
        }

        return [$settings, $ignored];
    }

    /**
     * @phpstan-assert-if-true array<mixed> $value
     */
    private static function isObject(mixed $value): bool
    {
        // `{}` decodes to an empty array, as `[]` does: both are accepted as an empty object.
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
