<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Assets;

use JsonException;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnavailableAssetBuildException;

/**
 * Adapter: the URL of a file that a Vite build serves, read from the two files the build leaves behind.
 *
 * A file belongs to the build whose root holds it (the folder Vite runs from: the theme or the plugin). Its key is its
 * path from there (`hexablock/card/style.css`): the key of the Vite manifest and the path on the dev server.
 *
 * The manifest is read once, and again when it changes (a new build), so a process that serves many requests (a
 * worker) does not keep an old one. The handles of a block, though, are registered when the block is: such a process
 * sees a new build once it registers its blocks again.
 *
 * - While the dev server runs, its `hot` file holds its URL (`http://localhost:5173`, written by `laravel-vite-plugin`,
 *   which `@pollora/vite-config` uses): the file is served by it, at that URL followed by its key.
 * - Otherwise the build's `manifest.json` (Vite's `build.manifest`) maps each entry to the file it built
 *   (`{"hexablock/card/view.js": {"file": "assets/view-4f2a9c.js", "css": [...], "imports": [...]}}`): the built file is
 *   served, with the stylesheets the entry and its chunks import. A file the manifest does not list is not an entry of
 *   the build: it is left to the next source (the plain file).
 * - A build with neither a running dev server nor a readable manifest cannot serve its files, and they are not served
 *   as they are either, since the build may have to process them: an exception says so, and the block keeps its own file.
 */
final class ViteAssetUrls implements AssetUrls
{
    /** The manifest key of the list of scripts that `@roots/vite-plugin` writes. */
    public const string DEPENDENCIES = 'editor.deps.json';

    /** @var list<array{root: string, build: ViteBuild}>|null the builds by the real folder of their keys, the longest first */
    private ?array $roots = null;

    /** @var array<string, array{version: string, manifest: array<array-key, mixed>}> the manifests read, by path */
    private array $manifests = [];

    /**
     * @param  list<ViteBuild>  $builds
     */
    public function __construct(private readonly array $builds) {}

    /**
     * @throws UnavailableAssetBuildException when the build that holds the file has no running dev server and no
     *                                        readable manifest
     */
    public function url(string $path): ?AssetUrl
    {
        $file = self::real($path);

        if ($file === null || ! is_file($file)) {
            return null;
        }

        foreach ($this->roots() as ['root' => $root, 'build' => $build]) {
            if (str_starts_with($file, $root.'/')) {
                return $this->serve($build, substr($file, strlen($root) + 1), $file);
            }
        }

        return null;
    }

    private function serve(ViteBuild $build, string $key, string $file): ?AssetUrl
    {
        $server = self::devServer($build);

        if ($server !== null) {
            return new AssetUrl($server.'/'.self::encode($key));
        }

        $manifest = $this->manifest($build, $file);

        if (! array_key_exists($key, $manifest)) {
            return null;
        }

        $built = self::builtFile($manifest, $key);

        if ($built === null) {
            throw UnavailableAssetBuildException::invalidManifest($file, $build->manifestPath());
        }

        $styles = [];

        foreach (self::stylesheets($manifest, $key) as $stylesheet) {
            $styles[] = $build->buildUrl().'/'.self::encode($stylesheet);
        }

        return new AssetUrl($build->buildUrl().'/'.self::encode($built), scripts: $this->scripts($build, $manifest), styles: $styles);
    }

    /**
     * The URL of the dev server while it runs: the content of the hot file, when it is an http(s) URL.
     */
    private static function devServer(ViteBuild $build): ?string
    {
        $hot = $build->hotFilePath();

        if (! is_file($hot)) {
            return null;
        }

        $url = rtrim(trim((string) file_get_contents($hot)), '/');
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && is_string($host) && $host !== '' ? $url : null;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws UnavailableAssetBuildException when the manifest is missing, or is not a JSON object
     */
    private function manifest(ViteBuild $build, string $file): array
    {
        $path = $build->manifestPath();
        clearstatcache(true, $path);

        if (! is_file($path)) {
            throw UnavailableAssetBuildException::missingManifest($file, $path);
        }

        // Its modification time and size: a new build changes one of them, short of being written twice in a second at
        // the same size.
        $version = filemtime($path).':'.filesize($path);

        if (($this->manifests[$path]['version'] ?? null) === $version) {
            return $this->manifests[$path]['manifest'];
        }

        try {
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw UnavailableAssetBuildException::invalidManifest($file, $path);
        }

        if (! is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            throw UnavailableAssetBuildException::invalidManifest($file, $path);
        }

        $this->manifests[$path] = ['version' => $version, 'manifest' => $manifest];

        return $manifest;
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     */
    private static function builtFile(array $manifest, string $key): ?string
    {
        $entry = $manifest[$key] ?? null;
        $file = is_array($entry) ? ($entry['file'] ?? null) : null;

        return is_string($file) && $file !== '' ? $file : null;
    }

    /**
     * The stylesheets an entry needs: those of the chunks it imports, then its own, each once.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<string, true>  $seen
     * @return list<string>
     */
    private static function stylesheets(array $manifest, string $key, array &$seen = []): array
    {
        if (isset($seen[$key])) {
            return [];
        }

        $seen[$key] = true;
        $entry = $manifest[$key] ?? null;

        if (! is_array($entry)) {
            return [];
        }

        $styles = [];

        foreach (is_array($entry['imports'] ?? null) ? $entry['imports'] : [] as $import) {
            if (is_string($import)) {
                array_push($styles, ...self::stylesheets($manifest, $import, $seen));
            }
        }

        foreach (is_array($entry['css'] ?? null) ? $entry['css'] : [] as $css) {
            if (is_string($css) && $css !== '') {
                $styles[] = $css;
            }
        }

        return array_values(array_unique($styles));
    }

    /**
     * The classic scripts the build needs, from the `editor.deps.json` that `@roots/vite-plugin` writes and lists in the
     * manifest: the handles of the `@wordpress/*` packages it turned into globals (`wp-dom-ready`). The list is the
     * build's, not one file's.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<non-empty-string>
     */
    private function scripts(ViteBuild $build, array $manifest): array
    {
        $file = self::builtFile($manifest, self::DEPENDENCIES);
        $path = $file === null ? null : $build->buildPath().'/'.ltrim($file, '/');

        if ($path === null || ! is_file($path)) {
            return [];
        }

        try {
            $handles = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $scripts = [];

        foreach (is_array($handles) ? $handles : [] as $handle) {
            if (is_string($handle) && $handle !== '') {
                $scripts[] = $handle;
            }
        }

        return $scripts;
    }

    /**
     * @return list<array{root: string, build: ViteBuild}>
     */
    private function roots(): array
    {
        if ($this->roots !== null) {
            return $this->roots;
        }

        $roots = [];

        foreach ($this->builds as $build) {
            $root = self::real($build->sourcePath());

            if ($root !== null) {
                $roots[] = ['root' => $root, 'build' => $build];
            }
        }

        // A plugin built on its own may sit in a theme built on its own: the longest folder that holds the file wins.
        usort($roots, static fn (array $a, array $b): int => strlen($b['root']) <=> strlen($a['root']));

        return $this->roots = $roots;
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', ltrim($path, '/'))));
    }

    private static function real(string $path): ?string
    {
        $real = $path === '' ? false : realpath($path);

        return $real === false ? null : rtrim(str_replace('\\', '/', $real), '/');
    }
}
