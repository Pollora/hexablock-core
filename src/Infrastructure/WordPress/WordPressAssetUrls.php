<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;

/**
 * Adapter: the URL of a plain file, from the directory of WordPress that holds it: the active theme, the parent theme,
 * the must-use plugins, the plugins, the content directory, or the WordPress directory itself. Each is read from
 * WordPress (`get_stylesheet_directory_uri()`, `plugins_url()`, `content_url()`...), so a moved content directory
 * (Bedrock's `web/app`, `WP_CONTENT_DIR` / `WP_CONTENT_URL`) and the filters of those URLs keep working. Symbolic links
 * are resolved on both sides. A file outside every one of them has no URL here.
 */
final class WordPressAssetUrls implements AssetUrls
{
    /** @var list<array{directory: string, url: string}>|null the most specific directory first */
    private ?array $roots = null;

    public function url(string $path): ?AssetUrl
    {
        $file = self::real($path);

        if ($file === null || ! is_file($file)) {
            return null;
        }

        foreach ($this->roots() as $root) {
            if (! str_starts_with($file, $root['directory'].'/')) {
                continue;
            }

            $relative = substr($file, strlen($root['directory']) + 1);
            $modified = filemtime($file);

            return new AssetUrl(
                $root['url'].'/'.implode('/', array_map(rawurlencode(...), explode('/', $relative))),
                $modified === false ? null : (string) $modified,
                $file,
            );
        }

        return null;
    }

    /**
     * Forgets the directories read from WordPress: call it after a switch of theme during the request.
     */
    public function flush(): void
    {
        $this->roots = null;
    }

    /**
     * @return list<array{directory: string, url: string}>
     */
    private function roots(): array
    {
        if ($this->roots !== null) {
            return $this->roots;
        }

        $candidates = [
            [get_stylesheet_directory(), get_stylesheet_directory_uri()],
            [get_template_directory(), get_template_directory_uri()],
            [WPMU_PLUGIN_DIR, plugins_url('', WPMU_PLUGIN_DIR.'/hexablock')],
            [WP_PLUGIN_DIR, plugins_url()],
            [WP_CONTENT_DIR, content_url()],
            [ABSPATH, site_url()],
        ];

        $roots = [];

        foreach ($candidates as [$directory, $url]) {
            $directory = self::real($directory);

            if ($directory !== null && $url !== '') {
                $roots[] = ['directory' => $directory, 'url' => rtrim($url, '/')];
            }
        }

        // A plugin may live in the content directory, and the content directory in the WordPress directory: the
        // longest directory that holds the file names it.
        usort($roots, static fn (array $a, array $b): int => strlen($b['directory']) <=> strlen($a['directory']));

        return $this->roots = $roots;
    }

    private static function real(string $path): ?string
    {
        $real = $path === '' ? false : realpath($path);

        return $real === false ? null : rtrim(wp_normalize_path($real), '/');
    }
}
