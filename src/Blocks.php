<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core;

use Pollora\HexaBlock\Core\Application\Metadata\BlockExtension;
use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;
use Pollora\HexaBlock\Core\Infrastructure\Metadata\MetadataOverridesFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockMetadataHooks;

/**
 * The entry point of a project: one set of metadata overrides for the site, hooked into WordPress by `boot()`.
 *
 * ```php
 * Blocks::boot(); // in functions.php, a main plugin file or a must-use plugin: before the blocks are registered
 * Blocks::extend('hexablock/tabs')->defaults(['orientation' => 'vertical'])->supports(['align' => ['wide']]);
 * ```
 */
final class Blocks
{
    private static ?BlockMetadataHooks $hooks = null;

    /**
     * Changes the metadata of a block by code, and boots the engine if it is not booted yet. Call it before the block
     * is registered (before `init`): a call made after warns in debug mode, since the block keeps its metadata.
     *
     * @throws InvalidOverridableBlockException when the name is not a block name
     */
    public static function extend(string $block): BlockExtension
    {
        return self::boot()->extend($block);
    }

    /**
     * Hooks the metadata overrides into WordPress, once, and returns them. A project must call it before the blocks
     * are registered (before `init`): until then, the partial `block.json` files of the override chain are not merged.
     *
     * With no argument, the first call uses the default resolver and the next ones return what is hooked; with an
     * argument (a resolver with directories of its own, a framework's instance), the given overrides replace what was
     * hooked, and keep the `extend()` calls already made on it, and the extensions it handed out.
     */
    public static function boot(?MetadataOverrides $overrides = null): MetadataOverrides
    {
        if (self::$hooks instanceof BlockMetadataHooks && ! $overrides instanceof MetadataOverrides) {
            return self::$hooks->overrides;
        }

        if (self::$hooks instanceof BlockMetadataHooks && $overrides instanceof MetadataOverrides && $overrides !== self::$hooks->overrides) {
            $overrides->takeOver(self::$hooks->overrides);
        }

        self::$hooks?->unregister();
        self::$hooks = new BlockMetadataHooks($overrides ?? MetadataOverridesFactory::create());
        self::$hooks->register();

        return self::$hooks->overrides;
    }
}
