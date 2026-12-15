<?php

declare(strict_types=1);

use Pollora\Asset\Domain\Models\AssetContainer;
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteAssetUrls;

function vite_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/assets/vite'.($path === '' ? '' : '/'.$path);
}

/**
 * The containers of a theme built with `@pollora/vite-config` (standalone layout), as `Asset::addContainer()` declares
 * them, with a `base_path` the overrides are not under.
 *
 * @param  array<string, mixed>  $config
 */
function vite_urls(array $config = []): ViteAssetUrls
{
    $container = new AssetContainer('theme', [
        'hot_file' => vite_fixture('hot'),
        'build_directory' => 'build',
        'manifest_path' => 'manifest.json',
        'base_path' => 'resources/assets/',
        'public_path' => vite_fixture(),
        'public_url' => 'https://example.test/themes/acme',
        ...$config,
    ]);

    return new ViteAssetUrls(static fn (): array => [new AssetContainer('no-public-path', []), $container]);
}

it('serves a file the Vite manifest lists from the build, with the scripts of editor.deps.json', function (): void {
    $asset = vite_urls()->url(vite_fixture('hexablock/asset-card/style.css'));

    expect($asset?->url)->toBe('https://example.test/themes/acme/build/assets/style-4f2a9c.css')
        ->and($asset?->version)->toBeNull()
        ->and($asset?->path)->toBeNull()
        ->and($asset?->scripts)->toBe(['wp-dom-ready', 'wp-i18n']);
});

it('serves any file of the container from the dev server while it runs', function (): void {
    $hot = tempnam(sys_get_temp_dir(), 'hexablock-hot');
    file_put_contents($hot, "http://localhost:5173\n");

    try {
        $urls = vite_urls(['hot_file' => $hot]);

        expect($urls->url(vite_fixture('hexablock/asset-card/style.css'))?->url)->toBe('http://localhost:5173/hexablock/asset-card/style.css')
            ->and($urls->url(vite_fixture('hexablock/asset-card/editor.css'))?->url)->toBe('http://localhost:5173/hexablock/asset-card/editor.css');
    } finally {
        unlink($hot);
    }
});

it('leaves to the plain file what the build does not serve', function (string $path, array $config): void {
    expect(vite_urls($config)->url($path))->toBeNull();
})->with([
    'a file the manifest does not list' => [vite_fixture('hexablock/asset-card/editor.css'), []],
    'a container without a build' => [vite_fixture('hexablock/asset-card/style.css'), ['build_directory' => 'missing']],
    'a file outside every container' => [dirname(__DIR__, 2).'/Fixtures/assets/outside/style.css', []],
    'a missing file' => [vite_fixture('hexablock/asset-card/missing.css'), []],
]);

it('gives no scripts when the build has no editor.deps.json', function (): void {
    $root = sys_get_temp_dir().'/hexablock-theme-'.bin2hex(random_bytes(4));
    mkdir($root.'/build', recursive: true);
    file_put_contents($root.'/style.css', '.a{}');
    file_put_contents($root.'/build/manifest.json', (string) json_encode(['style.css' => ['file' => 'assets/style-1.css']]));

    try {
        $asset = vite_urls(['public_path' => $root])->url($root.'/style.css');

        expect($asset?->url)->toBe('https://example.test/themes/acme/build/assets/style-1.css')
            ->and($asset?->scripts)->toBe([]);
    } finally {
        unlink($root.'/build/manifest.json');
        unlink($root.'/style.css');
        rmdir($root.'/build');
        rmdir($root);
    }
});
