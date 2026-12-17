<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Metadata;

use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalMetadataFiles;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressDebugWarnings;

/**
 * The metadata overrides a site starts with: the partial `block.json` files of the given resolver's chain (the
 * default resolver when none is given), read from the local filesystem.
 */
final class MetadataOverridesFactory
{
    public static function create(?OverrideResolver $resolver = null): MetadataOverrides
    {
        return new MetadataOverrides(
            $resolver ?? OverrideResolverFactory::create(),
            new LocalMetadataFiles,
            warnings: new WordPressDebugWarnings,
        );
    }
}
