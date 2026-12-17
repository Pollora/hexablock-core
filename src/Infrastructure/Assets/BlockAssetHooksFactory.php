<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Assets;

use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockAssetHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressAssetUrls;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressHooks;

/**
 * The block assets a site starts with: the files of the given resolver's chain (a default resolver of its own when none
 * is given), served by the Vite build that holds them when one is given, as plain files otherwise.
 *
 * Pass the resolver the project already uses (the one it renders views with, or adds its directories to): the hooks
 * then see every directory added to it, even after they are created. Without one, they get a resolver of their own, and
 * a directory added to another resolver is invisible to them.
 *
 * ```php
 * BlockAssetHooksFactory::create($resolver)->register(); // before init
 * BlockAssetHooksFactory::create($resolver, vite: [new ViteBuild(get_stylesheet_directory(), get_stylesheet_directory_uri())])->register();
 * ```
 */
final class BlockAssetHooksFactory
{
    /**
     * @param  list<ViteBuild>  $vite  the Vite builds that serve some of the override files
     */
    public static function create(?OverrideResolver $resolver = null, array $vite = []): BlockAssetHooks
    {
        return new BlockAssetHooks(
            new BlockAssetOverrides($resolver ?? OverrideResolverFactory::create()),
            new AssetUrlChain([new ViteAssetUrls($vite), new WordPressAssetUrls], new WordPressHooks),
        );
    }
}
