<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\FlushableAssetUrls;

/**
 * Adapter: the URL of a plain file, from the directory of WordPress that holds it: the active theme, the parent theme,
 * a plugin, the must-use plugins, the plugins, the content directory, or the WordPress directory itself. A theme whose
 * folder WordPress does not serve (outside those directories, as in a Pollora project) is not one of them. Each is read
 * from WordPress (`get_stylesheet_directory_uri()`, `plugins_url()`, `content_url()`...), so a moved content directory
 * (Bedrock's `web/app`, `WP_CONTENT_DIR` / `WP_CONTENT_URL`) and the filters of those URLs keep working.
 *
 * Symbolic links are followed as WordPress follows them. A directory is known by its path and by its real path, so a
 * theme in a linked folder serves a file given either way. A plugin linked into the plugins directory (a Composer
 * `path` repository: `plugins/acme -> ../packages/acme`) gives the real path of its files (`__DIR__`), outside the
 * plugins directory: its URL comes from `$wp_plugin_paths`, where WordPress records the real folder of each active
 * plugin it loads, and `plugins_url()`, as `plugin_basename()` does. A must-use plugin is not recorded there by
 * WordPress: the folders linked into the must-use plugins directory are read from it. A file outside every one of them
 * has no URL here.
 */
final class WordPressAssetUrls implements FlushableAssetUrls
{
    /** @var list<array{directory: string, url: string}>|null the most specific directory first */
    private ?array $roots = null;

    public function url(string $path): ?AssetUrl
    {
        $real = self::real($path);

        if ($real === null || ! is_file($real)) {
            return null;
        }

        // The path as given, when it names the file without detour, then its real path.
        $given = self::normalize($path);
        $candidates = array_unique(preg_match('~(^|/)\.{1,2}(/|$)~', $given) === 1 ? [$real] : [$given, $real]);

        $best = null;

        foreach ($this->roots() as $root) {
            foreach ($candidates as $candidate) {
                if (str_starts_with($candidate, $root['directory'].'/')) {
                    $best = ['root' => $root, 'relative' => substr($candidate, strlen($root['directory']) + 1)];

                    break 2;
                }
            }
        }

        if ($best === null) {
            return null;
        }

        $modified = filemtime($real);

        return new AssetUrl(
            $best['root']['url'].'/'.implode('/', array_map(rawurlencode(...), explode('/', $best['relative']))),
            $modified === false ? null : (string) $modified,
            $real,
        );
    }

    /**
     * Forgets the directories read from WordPress, read once per request otherwise: the asset hooks call it, through
     * their chain of URLs, on `switch_theme` and `switch_blog`, so that a block registered after a switch of theme or
     * of site gets the URLs of the new theme.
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
            ...self::servedThemes(),
            ...self::linkedPlugins(),
            [WPMU_PLUGIN_DIR, plugins_url('', WPMU_PLUGIN_DIR.'/hexablock')],
            [WP_PLUGIN_DIR, plugins_url()],
            [WP_CONTENT_DIR, content_url()],
            [ABSPATH, site_url()],
        ];

        $roots = [];

        foreach ($candidates as [$directory, $url]) {
            if ($url === '') {
                continue;
            }

            // A directory by its path, then by its real path when a link leads to it.
            foreach (array_unique(array_filter([self::normalize($directory), self::real($directory)])) as $known) {
                $roots[] = ['directory' => $known, 'url' => rtrim($url, '/')];
            }
        }

        // A plugin may live in the content directory, and the content directory in the WordPress directory: the
        // longest directory that holds the file names it.
        usort($roots, static fn (array $a, array $b): int => strlen($b['directory']) <=> strlen($a['directory']));

        return $this->roots = $roots;
    }

    /**
     * The active theme and its parent, when WordPress gives their folder a URL. `get_theme_root_uri()` builds the URL
     * of a theme folder from the path of its theme directory as it is given (`register_theme_directory()`), without
     * following links: under the content directory, the WordPress directory or a plugins directory, it turns it into a
     * URL of that directory; anywhere else, it has no URL to give and returns the path itself, which a filter of
     * `theme_root_uri` may replace by a URL that serves nothing (the `themes/` folder at the root of a Pollora project,
     * which Pollora points to the content directory, and whose files are served through its build only). The same
     * test is made here, on the folder of the theme as WordPress gives it: a theme elsewhere gives its files no URL,
     * so that the block keeps its own file (with a warning) instead of loading a URL that is not found. A file of such a
     * theme that a link leads to from a directory WordPress serves is still served from there, by its real path.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function servedThemes(): array
    {
        $served = [];
        $places = array_map(self::normalize(...), [WP_CONTENT_DIR, ABSPATH, WP_PLUGIN_DIR, WPMU_PLUGIN_DIR]);

        foreach ([[get_stylesheet_directory(), get_stylesheet_directory_uri()], [get_template_directory(), get_template_directory_uri()]] as [$directory, $url]) {
            $given = self::normalize($directory);

            foreach ($places as $place) {
                if ($given !== '' && $place !== '' && str_starts_with($given.'/', $place.'/')) {
                    $served[] = [$directory, $url];

                    continue 2;
                }
            }
        }

        return $served;
    }

    /**
     * The plugins whose folder is a link, by the real folder they lead to: those WordPress recorded in
     * `$wp_plugin_paths` as it loaded them (`wp_register_plugin_realpath()`), and the folders linked into the must-use
     * plugins directory, which WordPress does not record. Their URL is the one `plugins_url()` gives a file of theirs.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function linkedPlugins(): array
    {
        $linked = [];
        $paths = $GLOBALS['wp_plugin_paths'] ?? [];

        foreach (is_array($paths) ? $paths : [] as $directory => $real) {
            if (is_string($directory) && is_string($real) && $real !== '') {
                $linked[] = [$real, plugins_url('', $directory.'/hexablock')];
            }
        }

        foreach (glob(rtrim(WPMU_PLUGIN_DIR, '/\\').'/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (is_link($directory)) {
                $linked[] = [$directory, plugins_url('', $directory.'/hexablock')];
            }
        }

        return $linked;
    }

    private static function normalize(string $path): string
    {
        return rtrim(wp_normalize_path($path), '/');
    }

    private static function real(string $path): ?string
    {
        $real = $path === '' ? false : realpath($path);

        return $real === false ? null : self::normalize($real);
    }
}
