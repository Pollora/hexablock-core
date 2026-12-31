<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Assets;

use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\FlushableAssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnavailableAssetBuildException;

/**
 * The URL of a file of a block: the first source that serves it (a Vite build before the plain file), then the
 * `pollora/hexablock/asset_url` filter, which may replace it (a CDN) or give one the sources could not.
 *
 * A URL the filter replaces still serves the same file: its version (cache busting), its path (inline printing and the
 * `-rtl.css` sibling) and what it needs stay those the source found.
 */
final readonly class AssetUrlChain
{
    public const string FILTER = 'pollora/hexablock/asset_url';

    /**
     * @param  list<AssetUrls>  $sources  tried in order
     */
    public function __construct(
        private array $sources,
        private Hooks $hooks,
    ) {}

    /**
     * Flushes every source that keeps what it read from the site (`FlushableAssetUrls`): after a switch of theme or
     * of site, the next URL is read from the new one.
     */
    public function flush(): void
    {
        foreach ($this->sources as $source) {
            if ($source instanceof FlushableAssetUrls) {
                $source->flush();
            }
        }
    }

    /**
     * @param  string  $block  the name of the block, handed to the filter
     *
     * @throws InvalidOverrideFilterResultException when a callback of the filter returns something else than a URL or null
     * @throws UnavailableAssetBuildException when the build that holds the file cannot serve it yet
     */
    public function url(string $path, string $block): ?AssetUrl
    {
        $found = null;

        foreach ($this->sources as $source) {
            $found = $source->url($path);

            if ($found instanceof AssetUrl) {
                break;
            }
        }

        $url = $this->hooks->filter(self::FILTER, $found?->url, $path, $block);

        return match (true) {
            $url === null, $url === false, $url === '' => null,
            ! is_string($url) => throw InvalidOverrideFilterResultException::url(self::FILTER, $block, $url),
            $url === $found?->url => $found,
            $found instanceof AssetUrl => $found->movedTo($url),
            default => new AssetUrl($url),
        };
    }
}
