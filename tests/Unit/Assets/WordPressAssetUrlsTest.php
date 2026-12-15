<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressAssetUrls;

/*
 * A Bedrock site: WordPress in web/wp, the content directory moved to web/app (WP_CONTENT_DIR, WP_CONTENT_URL), the
 * themes and plugins under it. The constants are defined by tests/bootstrap.php.
 */
function bedrock(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/assets/bedrock'.($path === '' ? '' : '/'.$path);
}

function bedrock_urls(): WordPressAssetUrls
{
    Functions\when('wp_normalize_path')->alias(static fn (string $path): string => str_replace('\\', '/', $path));
    Functions\when('get_stylesheet_directory')->justReturn(bedrock('web/app/themes/child'));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://example.test/app/themes/child');
    Functions\when('get_template_directory')->justReturn(bedrock('web/app/themes/parent'));
    Functions\when('get_template_directory_uri')->justReturn('https://example.test/app/themes/parent');
    Functions\when('plugins_url')->alias(static fn (string $path = '', string $plugin = ''): string => str_starts_with($plugin, WPMU_PLUGIN_DIR)
        ? 'https://example.test/app/mu-plugins'
        : 'https://example.test/app/plugins');
    Functions\when('content_url')->justReturn('https://example.test/app');
    Functions\when('site_url')->justReturn('https://example.test/wp');

    return new WordPressAssetUrls;
}

it('gives the URL of a file from the directory of WordPress that holds it', function (string $file, string $url): void {
    $asset = bedrock_urls()->url(bedrock($file));

    expect($asset?->url)->toBe($url)
        ->and($asset?->path)->toBe(realpath(bedrock($file)))
        ->and($asset?->version)->toBe((string) filemtime(bedrock($file)));
})->with([
    'the active theme' => ['web/app/themes/child/hexablock/asset-card/style.css', 'https://example.test/app/themes/child/hexablock/asset-card/style.css'],
    'the parent theme' => ['web/app/themes/parent/hexablock/asset-card/editor.css', 'https://example.test/app/themes/parent/hexablock/asset-card/editor.css'],
    'a directory registered by a plugin' => ['web/app/plugins/acme/overrides/asset-card/style.css', 'https://example.test/app/plugins/acme/overrides/asset-card/style.css'],
    'a must-use plugin' => ['web/app/mu-plugins/acme/style.css', 'https://example.test/app/mu-plugins/acme/style.css'],
    'the moved content directory' => ['web/app/uploads/style.css', 'https://example.test/app/uploads/style.css'],
    'the WordPress directory' => ['web/wp/style.css', 'https://example.test/wp/style.css'],
    'a name to encode' => ['web/app/uploads/my style.css', 'https://example.test/app/uploads/my%20style.css'],
]);

it('follows a symbolic link to the file it points to', function (): void {
    $link = sys_get_temp_dir().'/hexablock-'.bin2hex(random_bytes(4)).'.css';
    symlink(bedrock('web/app/uploads/style.css'), $link);

    try {
        expect(bedrock_urls()->url($link)?->url)->toBe('https://example.test/app/uploads/style.css');
    } finally {
        unlink($link);
    }
});

it('has no URL for a file outside WordPress, a missing file or a directory', function (string $path): void {
    expect(bedrock_urls()->url($path))->toBeNull();
})->with([
    'outside' => [dirname(__DIR__, 2).'/Fixtures/assets/outside/style.css'],
    'missing' => [bedrock('web/app/uploads/missing.css')],
    'a directory' => [bedrock('web/app/uploads')],
    'nothing' => [''],
]);

it('reads the directories of WordPress again after a flush', function (): void {
    $urls = bedrock_urls();
    $file = bedrock('web/app/themes/parent/hexablock/asset-card/editor.css');

    expect($urls->url($file)?->url)->toBe('https://example.test/app/themes/parent/hexablock/asset-card/editor.css');

    Functions\when('get_template_directory_uri')->justReturn('https://cdn.test/parent');
    $urls->flush();

    expect($urls->url($file)?->url)->toBe('https://cdn.test/parent/hexablock/asset-card/editor.css');
});
