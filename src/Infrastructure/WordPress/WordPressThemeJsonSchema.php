<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\ThemeJsonSchema;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;
use WP_Block_Styles_Registry;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Theme_JSON;
use WP_Theme_JSON_Schema;

/**
 * Adapter: asks WordPress itself what it keeps of the settings and styles of a block, the way it reads the default
 * layer (`WP_Theme_JSON`, origin `default`, which migrates the document and removes what is not in its schema). The
 * schema changes from a version to the next one, so it is never copied here.
 *
 * Three things WordPress takes out are not reported, since the file is not at fault: a block that is not registered
 * (WordPress files settings only under registered blocks), a style variation whose style is neither in the `block.json`
 * of the block nor registered yet when the data is built (the README says to register styles first), and `"appearanceTools": true`, which WordPress
 * replaces with the settings it stands for.
 */
final class WordPressThemeJsonSchema implements ThemeJsonSchema
{
    public function leftOut(string $block, int $version, array $settings, array $styles): array
    {
        if (! class_exists(WP_Theme_JSON::class) || ! class_exists(WP_Theme_JSON_Schema::class) || ! WP_Block_Type_Registry::get_instance()->is_registered($block)) {
            return [];
        }

        $document = ['version' => $version];

        if ($settings !== []) {
            $document['settings'] = ['blocks' => [$block => $settings]];
        }

        if ($styles !== []) {
            $document['styles'] = ['blocks' => [$block => $styles]];
        }

        // What WordPress reads once migrated (a key renamed by a migration is not left out), and what it keeps of it.
        $given = WP_Theme_JSON_Schema::migrate($document, 'default');
        $kept = (new WP_Theme_JSON($document, 'default'))->get_raw_data();
        $paths = [];

        foreach (['settings', 'styles'] as $section) {
            $from = self::at($given, $section, $block);
            $to = self::at($kept, $section, $block);

            // "appearanceTools": true is applied (WordPress turns on the settings it stands for), then removed.
            if ($section === 'settings' && ($from['appearanceTools'] ?? null) === true) {
                unset($from['appearanceTools']);
            }

            if ($section === 'styles' && is_array($from['variations'] ?? null) && ! array_is_list($from['variations'])) {
                $from['variations'] = array_intersect_key($from['variations'], self::registeredStyles($block));

                if ($from['variations'] === []) {
                    unset($from['variations']);
                }
            }

            $knows = static fn (array $keys): bool => self::knows($block, $section, $keys);
            $paths = [...$paths, ...BlockThemeJson::missingPaths($from, $to, $section, $knows)];
        }

        return $paths;
    }

    /**
     * Whether the schema of WordPress knows a group: it keeps the group given empty (`[]` reads as a list, which it
     * keeps where it expects an object), and removes a key it does not know, or one it expects to be a boolean.
     *
     * The keys come from the migrated document: the probe follows the latest schema.
     *
     * @param  array<array-key, mixed>  $keys  the path of the group under the section of the block, a list of keys
     */
    private static function knows(string $block, string $section, array $keys): bool
    {
        $probe = [];

        $keys = array_values(array_filter($keys, static fn (mixed $key): bool => is_int($key) || is_string($key)));

        foreach (array_reverse($keys) as $key) {
            $probe = [$key => $probe];
        }

        $kept = self::at((new WP_Theme_JSON(['version' => WP_Theme_JSON::LATEST_SCHEMA, $section => ['blocks' => [$block => $probe]]], 'default'))->get_raw_data(), $section, $block);

        foreach ($keys as $key) {
            if (! is_array($kept) || ! array_key_exists($key, $kept)) {
                return false;
            }

            $kept = $kept[$key];
        }

        return true;
    }

    /**
     * The names of the block styles WordPress knows for the block, as keys: those of its `block.json` (`"styles"`,
     * kept on the block type) and those registered with `register_block_style()`, as `WP_Theme_JSON::get_blocks_metadata()`
     * reads them.
     *
     * @return array<array-key, true>
     */
    private static function registeredStyles(string $block): array
    {
        $names = [];
        $type = WP_Block_Type_Registry::get_instance()->get_registered($block);

        foreach ($type instanceof WP_Block_Type && is_array($type->styles) ? $type->styles : [] as $style) {
            if (is_array($style) && is_string($style['name'] ?? null)) {
                $names[$style['name']] = true;
            }
        }

        if (class_exists(WP_Block_Styles_Registry::class)) {
            foreach (WP_Block_Styles_Registry::get_instance()->get_registered_styles_for_block($block) as $name => $style) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private static function at(array $document, string $section, string $block): array
    {
        $blocks = is_array($document[$section] ?? null) ? ($document[$section]['blocks'] ?? null) : null;
        $tree = is_array($blocks) ? ($blocks[$block] ?? null) : null;

        return is_array($tree) ? $tree : [];
    }
}
