<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Override;

use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\OverrideCache;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\View\ViewRendererRegistryFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ObjectCacheOverrideCache;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressThemeDirectories;

/**
 * The resolver a site starts with: the themes and the filters of WordPress, the local filesystem, and the object
 * cache of WordPress. The view files it looks for are those the given registry renders (`render.php` by default).
 */
final class OverrideResolverFactory
{
    /**
     * @param  string  $themeDirectory  the folder of a theme that holds its overrides
     */
    public static function create(
        ?ViewRendererRegistry $renderers = null,
        string $themeDirectory = 'hexablock',
        ?OverrideCache $cache = null,
    ): OverrideResolver {
        return new OverrideResolver(
            new WordPressThemeDirectories,
            new LocalFiles,
            new WordPressHooks,
            $renderers ?? ViewRendererRegistryFactory::create(),
            $cache ?? new ObjectCacheOverrideCache,
            $themeDirectory,
        );
    }
}
