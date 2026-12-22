<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;
use WP_Block_Type;

/**
 * Adapter: merges the metadata overrides once, in PHP, when WordPress reads the `block.json` of a block
 * (`block_type_metadata`). Everything WordPress builds from that metadata sees the merged result: the registered block
 * type, the attribute validation of `/wp/v2/block-renderer`, the REST block types and the definitions handed to the
 * editor (`get_block_editor_server_block_settings()`).
 *
 * A block that gives its variations as a PHP file (`"variations": "file:./variations.php"`) has them loaded by
 * WordPress after that filter, when they are first read: the variations the overrides ask for are merged then, through
 * `get_block_type_variations` (WordPress 6.5+), which every reader of the variations goes through.
 */
final class BlockMetadataHooks
{
    /**
     * Before `wp_migrate_old_typography_shape` (priority 10, hooked by WordPress first), so that WordPress migrates an
     * override written in the old typography shape too, and so that the callbacks of other code at the default
     * priority see the merged metadata.
     */
    public const int PRIORITY = 9;

    /** `get_block_type_variations` runs when the variations are read, long after the merge: the default priority. */
    public const int VARIATIONS_PRIORITY = 10;

    /** `register_block_type_args` is only read, to tell a block registered without a block.json: the default priority. */
    private const int REGISTRATION_PRIORITY = 10;

    public function __construct(public readonly MetadataOverrides $overrides) {}

    public function register(): void
    {
        add_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
        add_filter('get_block_type_variations', [$this, 'variations'], self::VARIATIONS_PRIORITY, 2);
        add_filter('register_block_type_args', [$this, 'registered'], self::REGISTRATION_PRIORITY, 2);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
        remove_filter('get_block_type_variations', [$this, 'variations'], self::VARIATIONS_PRIORITY);
        remove_filter('register_block_type_args', [$this, 'registered'], self::REGISTRATION_PRIORITY);
    }

    /**
     * The callback of `block_type_metadata`. What the merge left out is reported in debug mode only.
     */
    public function filter(mixed $metadata): mixed
    {
        if (! is_array($metadata)) {
            return $metadata;
        }

        $merged = $this->overrides->merge($metadata);

        foreach ($merged->warnings as $warning) {
            wp_trigger_error('', $warning, E_USER_WARNING);
        }

        return $merged->metadata;
    }

    /**
     * The callback of `register_block_type_args`, which runs in the constructor of `WP_Block_Type`: for every
     * registration `WP_Block_Type_Registry::register()` accepts, and for a block type built by other code. Warns, in
     * debug mode only, when the block is registered without a `block.json` while code extended it. The arguments are
     * returned unchanged.
     */
    public function registered(mixed $args, mixed $name = null): mixed
    {
        if (is_string($name)) {
            foreach ($this->overrides->registered($name) as $warning) {
                wp_trigger_error('', $warning, E_USER_WARNING);
            }
        }

        return $args;
    }

    /**
     * The callback of `get_block_type_variations`: the variations of a block, once WordPress has loaded its variations
     * file, with what the overrides asked for.
     */
    public function variations(mixed $variations, mixed $blockType): mixed
    {
        if (! $blockType instanceof WP_Block_Type) {
            return $variations;
        }

        return $this->overrides->variations($blockType->name, $variations);
    }
}
