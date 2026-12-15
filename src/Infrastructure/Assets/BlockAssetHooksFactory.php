<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Assets;

use Closure;
use Pollora\Asset\Asset;
use Pollora\Asset\Domain\Models\AssetContainer;
use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockAssetHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressAssetUrls;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressHooks;

/**
 * The block assets a site starts with: the files of the given resolver (the default one otherwise), served by a Vite
 * build of a container of `pollora/assets` when one holds them, as plain files otherwise.
 *
 * ```php
 * BlockAssetHooksFactory::create($resolver)->register(); // before init
 * ```
 */
final class BlockAssetHooksFactory
{
    /**
     * @param  (Closure(): iterable<AssetContainer>)|null  $containers  the Vite containers; by default, those declared
     *                                                                  with `Asset::addContainer()`, read when a block is registered
     */
    public static function create(?OverrideResolver $resolver = null, ?Closure $containers = null): BlockAssetHooks
    {
        return new BlockAssetHooks(
            new BlockAssetOverrides($resolver ?? OverrideResolverFactory::create()),
            new AssetUrlChain(
                [new ViteAssetUrls($containers ?? static fn (): array => Asset::manager()->containers()), new WordPressAssetUrls],
                new WordPressHooks,
            ),
        );
    }
}
