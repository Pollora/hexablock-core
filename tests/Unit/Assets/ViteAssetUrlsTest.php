<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\UnavailableAssetBuildException;
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteAssetUrls;
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteBuild;

function vite_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/assets/vite'.($path === '' ? '' : '/'.$path);
}

/**
 * The build of a theme laid out by `@pollora/vite-config` (standalone layout): `build/manifest.json` and `hot` at the
 * root of the theme.
 */
function vite_urls(string $root = '', string $hotFile = 'hot'): ViteAssetUrls
{
    return new ViteAssetUrls([new ViteBuild($root === '' ? vite_fixture() : $root, 'https://example.test/themes/acme', hotFile: $hotFile)]);
}

/**
 * A theme in a temporary folder, with the given files, removed after the test.
 *
 * @param  array<string, string>  $files
 */
function vite_theme(array $files, Closure $test): void
{
    $root = sys_get_temp_dir().'/hexablock-vite-'.bin2hex(random_bytes(4));

    foreach ($files + ['hexablock/card/style.css' => '.a{}'] as $file => $content) {
        is_dir(dirname($root.'/'.$file)) || mkdir(dirname($root.'/'.$file), recursive: true);
        file_put_contents($root.'/'.$file, $content);
    }

    try {
        $test($root);
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($root);
    }
}

it('serves a stylesheet the manifest lists from the build, with the scripts of editor.deps.json', function (): void {
    $asset = vite_urls()->url(vite_fixture('hexablock/asset-card/style.css'));

    expect($asset?->url)->toBe('https://example.test/themes/acme/build/assets/style-4f2a9c.css')
        ->and($asset?->version)->toBeNull()
        ->and($asset?->path)->toBeNull()
        ->and($asset?->scripts)->toBe(['wp-dom-ready', 'wp-i18n'])
        ->and($asset?->styles)->toBe([]);
});

it('serves a script with the stylesheets it and its chunks import', function (): void {
    $asset = vite_urls()->url(vite_fixture('hexablock/asset-card/view.js'));

    expect($asset?->url)->toBe('https://example.test/themes/acme/build/assets/view-9c1d2e.js')
        ->and($asset?->styles)->toBe([
            'https://example.test/themes/acme/build/assets/shared-1a2b3c.css',
            'https://example.test/themes/acme/build/assets/view-5e6f70.css',
        ]);
});

it('serves any file of the build from the dev server while it runs, with no version', function (string $content, string $url): void {
    vite_theme(['hot' => $content], function (string $root) use ($url): void {
        $asset = vite_urls($root)->url($root.'/hexablock/card/style.css');

        expect($asset?->url)->toBe($url)
            ->and($asset?->version)->toBeNull();
    });
})->with([
    'a URL' => ['http://localhost:5173', 'http://localhost:5173/hexablock/card/style.css'],
    'a URL, a new line and a slash' => ["https://vite.ddev.site:5173/\n", 'https://vite.ddev.site:5173/hexablock/card/style.css'],
    'a base path' => ['http://[::1]:5173/build', 'http://[::1]:5173/build/hexablock/card/style.css'],
]);

it('ignores a hot file that holds no URL, and reads the manifest', function (): void {
    vite_theme(['hot' => 'not a url', 'build/manifest.json' => '{"hexablock/card/style.css": {"file": "assets/style-1.css"}}'], function (string $root): void {
        expect(vite_urls($root)->url($root.'/hexablock/card/style.css')?->url)->toBe('https://example.test/themes/acme/build/assets/style-1.css');
    });
});

it('reads the hot file and the manifest where the build puts them', function (): void {
    vite_theme(['dist/.vite/manifest.json' => '{"hexablock/card/style.css": {"file": "assets/style-2.css"}}'], function (string $root): void {
        $urls = new ViteAssetUrls([new ViteBuild($root, 'https://example.test/acme/', buildDirectory: 'dist', hotFile: 'vite.hot', manifest: '.vite/manifest.json')]);

        expect($urls->url($root.'/hexablock/card/style.css')?->url)->toBe('https://example.test/acme/dist/assets/style-2.css');
    });
});

it('leaves to the plain file what the build does not serve', function (string $path): void {
    expect(vite_urls()->url($path))->toBeNull();
})->with([
    'a file the manifest does not list' => [vite_fixture('hexablock/asset-card/editor.css')],
    'a file outside every build' => [dirname(__DIR__, 2).'/Fixtures/assets/outside/style.css'],
    'a missing file' => [vite_fixture('hexablock/asset-card/missing.css')],
    'nothing' => [''],
]);

it('refuses to serve a file of a build without a manifest or a running dev server', function (array $files, string $message): void {
    vite_theme($files, function (string $root) use ($message): void {
        expect(fn () => vite_urls($root)->url($root.'/hexablock/card/style.css'))->toThrow(UnavailableAssetBuildException::class, $message);
    });
})->with([
    'no build' => [[], 'which has no manifest and whose dev server is not running'],
    'a manifest that is not JSON' => [['build/manifest.json' => '{"hexablock/card/style.css": '], 'cannot be read as a Vite manifest'],
    'a manifest that is a list' => [['build/manifest.json' => '["assets/style.css"]'], 'cannot be read as a Vite manifest'],
    'an entry without a file' => [['build/manifest.json' => '{"hexablock/card/style.css": {"src": "hexablock/card/style.css"}}'], 'cannot be read as a Vite manifest'],
]);

it('gives no scripts when the build has no editor.deps.json, or one it cannot read', function (string $dependencies): void {
    vite_theme([
        'build/manifest.json' => '{"hexablock/card/style.css": {"file": "assets/style-1.css"}, "editor.deps.json": {"file": "assets/deps.json"}}',
        'build/assets/deps.json' => $dependencies,
    ], function (string $root): void {
        expect(vite_urls($root)->url($root.'/hexablock/card/style.css')?->scripts)->toBe([]);
    });
})->with(['not JSON' => ['['], 'not names' => ['[42, ""]'], 'empty' => ['[]']]);

it('takes the innermost build that holds the file', function (): void {
    vite_theme(['plugin/build/manifest.json' => '{"card.css": {"file": "assets/card-1.css"}}', 'plugin/card.css' => '.a{}'], function (string $root): void {
        $urls = new ViteAssetUrls([
            new ViteBuild($root, 'https://example.test/theme'),
            new ViteBuild($root.'/plugin', 'https://example.test/plugin'),
        ]);

        expect($urls->url($root.'/plugin/card.css')?->url)->toBe('https://example.test/plugin/build/assets/card-1.css');
    });
});

it('describes the layout of a package of a Pollora project', function (): void {
    $build = ViteBuild::pollora('/srv/project/themes/acme', '/srv/project/public', 'https://example.test/');

    expect($build->sourcePath())->toBe('/srv/project/themes/acme')
        ->and($build->buildUrl())->toBe('https://example.test/build/theme/acme')
        ->and($build->hotFilePath())->toBe('/srv/project/public/acme.hot')
        ->and($build->manifestPath())->toBe('/srv/project/public/build/theme/acme/manifest.json')
        ->and(ViteBuild::pollora('/srv/project/Modules/BlocksDemo', '/srv/project/public', 'https://example.test', 'module', 'blocks-demo')->buildUrl())
        ->toBe('https://example.test/build/module/blocks-demo');
});

it('serves a file of a theme of a Pollora project from the build in the public folder, keyed from the theme', function (): void {
    vite_theme([
        'public/build/theme/acme/manifest.json' => '{"hexablock/card/style.css": {"file": "assets/style-3.css"}}',
        'themes/acme/hexablock/card/style.css' => '.a{}',
    ], function (string $root): void {
        $urls = new ViteAssetUrls([ViteBuild::pollora($root.'/themes/acme', $root.'/public', 'https://example.test')]);

        expect($urls->url($root.'/themes/acme/hexablock/card/style.css')?->url)->toBe('https://example.test/build/theme/acme/assets/style-3.css');

        // The dev server writes its URL with the base of the build.
        file_put_contents($root.'/public/acme.hot', 'http://localhost:5173/build/theme/acme');

        expect($urls->url($root.'/themes/acme/hexablock/card/style.css')?->url)->toBe('http://localhost:5173/build/theme/acme/hexablock/card/style.css');
    });
});

it('reads the manifest again after a new build', function (): void {
    vite_theme(['build/manifest.json' => '{"hexablock/card/style.css": {"file": "assets/style-1.css"}}'], function (string $root): void {
        $urls = vite_urls($root);

        expect($urls->url($root.'/hexablock/card/style.css')?->url)->toBe('https://example.test/themes/acme/build/assets/style-1.css');

        file_put_contents($root.'/build/manifest.json', '{"hexablock/card/style.css": {"file": "assets/style-22.css"}}');
        touch($root.'/build/manifest.json', time() + 5);

        expect($urls->url($root.'/hexablock/card/style.css')?->url)->toBe('https://example.test/themes/acme/build/assets/style-22.css');
    });
});
