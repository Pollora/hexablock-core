<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Assets;

use Closure;
use Pollora\Asset\Domain\Contracts\ViteManagerInterface;
use Pollora\Asset\Domain\Exceptions\AssetException;
use Pollora\Asset\Domain\Models\AssetContainer;
use Pollora\Asset\Infrastructure\WordPress\NativeViteManager;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;

/**
 * Adapter: the URL of a file that a Vite build serves, through the containers of `pollora/assets`.
 *
 * A file belongs to the container whose `public_path` holds it: the root of a theme or a plugin built with
 * `@pollora/vite-config` in its standalone layout. Its key is its path from there (`hexablock/card/style.css`): the key
 * of the Vite manifest and the path on the dev server. While the dev server runs (the container's `hot` file exists),
 * the file is served by it; otherwise by the build, when the manifest lists it. A file the build does not list, or a
 * container without a build, is left to the next source (the plain file).
 *
 * The container is read as `pollora/assets` reads it, with one difference: its `base_path` (where `Asset::add()`
 * looks for entry points) does not apply, because an override lives where the chain finds it, not under the assets
 * folder. The framework's block registrar resolves block files the same way.
 */
final class ViteAssetUrls implements AssetUrls
{
    /** The manifest key of the list of scripts that `@roots/vite-plugin` writes. */
    public const string DEPENDENCIES = 'editor.deps.json';

    /** @var array<string, ViteManagerInterface> */
    private array $managers = [];

    /** @var array<string, list<non-empty-string>> */
    private array $scripts = [];

    /**
     * @param  Closure(): iterable<AssetContainer>  $containers  the containers the project declared
     */
    public function __construct(private readonly Closure $containers) {}

    public function url(string $path): ?AssetUrl
    {
        $file = self::real($path);

        if ($file === null) {
            return null;
        }

        foreach (($this->containers)() as $container) {
            $root = self::real((string) $container->getPublicPath());

            if ($root === null || $container->getPublicUrl() === null || ! str_starts_with($file, $root.'/')) {
                continue;
            }

            $url = $this->asset($container, substr($file, strlen($root) + 1));

            if ($url !== null) {
                return new AssetUrl($url, scripts: $this->scripts($container));
            }
        }

        return null;
    }

    private function asset(AssetContainer $container, string $key): ?string
    {
        $vite = $this->managers[$container->getName()] ??= new NativeViteManager(new AssetContainer($container->getName(), [
            'hot_file' => $container->getHotFile(),
            'build_directory' => $container->getBuildDirectory(),
            'manifest_path' => $container->getManifestPath(),
            'base_path' => '',
            'public_path' => $container->getPublicPath(),
            'public_url' => $container->getPublicUrl(),
        ]));

        if (! $vite->isRunningHot() && ! is_file($this->manifestFile($container))) {
            return null;
        }

        try {
            $url = $vite->asset($key);
        } catch (AssetException) {
            return null;
        }

        return $url === '' ? null : $url;
    }

    /**
     * The classic scripts the build needs, from the `editor.deps.json` that `@roots/vite-plugin` writes next to its
     * manifest: the handles of the `@wordpress/*` packages it turned into globals (`wp-dom-ready`). The list is the
     * build's, not one file's. While the dev server runs, the list of the last build is used, when there is one.
     *
     * @return list<non-empty-string>
     */
    private function scripts(AssetContainer $container): array
    {
        $name = $container->getName();

        if (isset($this->scripts[$name])) {
            return $this->scripts[$name];
        }

        $manifest = self::json($this->manifestFile($container));
        $entry = $manifest[self::DEPENDENCIES] ?? null;
        $file = is_array($entry) && is_string($entry['file'] ?? null) ? $entry['file'] : null;
        $handles = $file === null ? [] : self::json($this->buildDirectory($container).'/'.ltrim($file, '/'));

        $scripts = [];

        foreach ($handles as $handle) {
            if (is_string($handle) && $handle !== '') {
                $scripts[] = $handle;
            }
        }

        return $this->scripts[$name] = $scripts;
    }

    private function manifestFile(AssetContainer $container): string
    {
        return $this->buildDirectory($container).'/'.$container->getManifestPath();
    }

    private function buildDirectory(AssetContainer $container): string
    {
        return rtrim((string) $container->getPublicPath(), '/').'/'.trim($container->getBuildDirectory(), '/');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function real(string $path): ?string
    {
        $real = $path === '' ? false : realpath($path);

        return $real === false ? null : rtrim(str_replace('\\', '/', $real), '/');
    }
}
