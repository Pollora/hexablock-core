<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;

/**
 * Adapter: merges the metadata overrides once, in PHP, when WordPress reads the `block.json` of a block
 * (`block_type_metadata`). Everything WordPress builds from that metadata sees the merged result: the registered block
 * type, the attribute validation of `/wp/v2/block-renderer`, the REST block types and the definitions handed to the
 * editor (`get_block_editor_server_block_settings()`).
 */
final class BlockMetadataHooks
{
    public const int PRIORITY = 10;

    public function __construct(public readonly MetadataOverrides $overrides) {}

    public function register(): void
    {
        add_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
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
}
