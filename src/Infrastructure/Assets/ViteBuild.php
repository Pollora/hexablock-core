<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Assets;

/**
 * A Vite build of a theme or a plugin: the folder its manifest keys are relative to (the root Vite runs from), the
 * public folder WordPress serves with its URL, the build directory in it with its manifest, and the `hot` file the dev
 * server writes while it runs.
 *
 * In a classic theme, a plugin or a Bedrock site, `@pollora/vite-config` (`layout: 'standalone'`, the layout of
 * `laravel-vite-plugin` too) builds the package inside itself: the package is both the root and the public folder,
 * with `build/manifest.json` and `hot` in it.
 *
 * ```php
 * new ViteBuild(get_stylesheet_directory(), get_stylesheet_directory_uri());
 * ```
 *
 * In a Pollora project, the package builds into the project's public folder instead: see {@see self::pollora()}.
 */
final readonly class ViteBuild
{
    /**
     * @param  string  $publicPath  the folder WordPress serves, where the build and the hot file sit (the root of a theme)
     * @param  string  $publicUrl  the URL of that folder
     * @param  string  $buildDirectory  the build directory, relative to the public folder (`buildDirectory` on the JS side)
     * @param  string  $hotFile  the file the dev server writes its URL to, relative to the public folder (`hotFile`)
     * @param  string  $manifest  the manifest, relative to the build directory (`manifest.json` with `laravel-vite-plugin`)
     * @param  string|null  $root  the folder the manifest keys are relative to, where Vite runs from (`root`); the public
     *                             folder when null
     */
    public function __construct(
        public string $publicPath,
        public string $publicUrl,
        public string $buildDirectory = 'build',
        public string $hotFile = 'hot',
        public string $manifest = 'manifest.json',
        public ?string $root = null,
    ) {}

    /**
     * A package of a Pollora project built by `@pollora/vite-config` in its default layout (`layout: 'pollora'`): Vite
     * runs from the package (`themes/acme`), the build goes to `{public}/build/{type}/{name}` and the hot file to
     * `{public}/{name}.hot`. A theme file of a Pollora project has no other URL: the themes folder is not served.
     *
     * ```php
     * ViteBuild::pollora(base_path('themes/acme'), public_path(), home_url());
     * ```
     *
     * @param  string  $package  the folder of the theme, plugin or module (`themes/acme`)
     * @param  string  $publicPath  the public folder of the project
     * @param  string  $publicUrl  the URL of that folder (the home URL)
     * @param  string  $type  `theme`, `plugin` or `module`, as given to `@pollora/vite-config`
     * @param  string|null  $name  the name the build is served under (`name` on the JS side); the folder name when null
     *                             (a module gives it, in kebab case)
     */
    public static function pollora(string $package, string $publicPath, string $publicUrl, string $type = 'theme', ?string $name = null): self
    {
        $name ??= basename(rtrim($package, '/\\'));

        return new self($publicPath, $publicUrl, 'build/'.$type.'/'.$name, $name.'.hot', 'manifest.json', $package);
    }

    public function sourcePath(): string
    {
        return $this->root ?? $this->publicPath;
    }

    public function buildPath(): string
    {
        return rtrim($this->publicPath, '/\\').'/'.trim($this->buildDirectory, '/\\');
    }

    public function buildUrl(): string
    {
        return rtrim($this->publicUrl, '/').'/'.trim($this->buildDirectory, '/');
    }

    public function hotFilePath(): string
    {
        return rtrim($this->publicPath, '/\\').'/'.ltrim($this->hotFile, '/\\');
    }

    public function manifestPath(): string
    {
        return $this->buildPath().'/'.ltrim($this->manifest, '/\\');
    }
}
