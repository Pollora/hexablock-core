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

function bedrock_urls(string $stylesheet = 'web/app/themes/child'): WordPressAssetUrls
{
    Functions\when('wp_normalize_path')->alias(static fn (string $path): string => str_replace('\\', '/', $path));
    Functions\when('get_stylesheet_directory')->justReturn(bedrock($stylesheet));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://example.test/app/themes/'.basename($stylesheet));
    Functions\when('get_template_directory')->justReturn(bedrock('web/app/themes/parent'));
    Functions\when('get_template_directory_uri')->justReturn('https://example.test/app/themes/parent');
    // As WordPress builds it: the URL of the folder of the plugin that holds the given file.
    Functions\when('plugins_url')->alias(static function (string $path = '', string $plugin = ''): string {
        $url = str_starts_with($plugin, WPMU_PLUGIN_DIR) ? 'https://example.test/app/mu-plugins' : 'https://example.test/app/plugins';

        if ($plugin !== '' && ! in_array(dirname($plugin), [WPMU_PLUGIN_DIR, WP_PLUGIN_DIR], true)) {
            $url .= '/'.basename(dirname($plugin));
        }

        return $url.($path === '' ? '' : '/'.$path);
    });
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
    'a path with a detour' => ['web/app/themes/child/../parent/hexablock/asset-card/editor.css', 'https://example.test/app/themes/parent/hexablock/asset-card/editor.css'],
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

/**
 * A folder outside WordPress, linked into a directory of WordPress for the time of the test, as a Composer path
 * repository does: `{directory}/{name} -> {packages}/{name}`, with `{packages}/{name}/overrides/card/style.css`.
 */
function linked_package(string $directory, string $name, Closure $test): void
{
    $packages = sys_get_temp_dir().'/hexablock-packages-'.bin2hex(random_bytes(4));
    mkdir($packages.'/'.$name.'/overrides/card', recursive: true);
    file_put_contents($packages.'/'.$name.'/overrides/card/style.css', '.a{}');
    symlink($packages.'/'.$name, $directory.'/'.$name);

    try {
        $test((string) realpath($packages.'/'.$name), $directory.'/'.$name);
    } finally {
        unlink($directory.'/'.$name);
        unlink($packages.'/'.$name.'/overrides/card/style.css');
        rmdir($packages.'/'.$name.'/overrides/card');
        rmdir($packages.'/'.$name.'/overrides');
        rmdir($packages.'/'.$name);
        rmdir($packages);
    }
}

it('serves a file of a plugin linked into the plugins directory, from the URL of the plugin', function (): void {
    linked_package(WP_PLUGIN_DIR, 'linked-acme', function (string $real, string $link): void {
        // What WordPress records for each active plugin as it loads it.
        $GLOBALS['wp_plugin_paths'] = [$link => $real];

        try {
            expect(bedrock_urls()->url($real.'/overrides/card/style.css')?->url)->toBe('https://example.test/app/plugins/linked-acme/overrides/card/style.css')
                ->and(bedrock_urls()->url($link.'/overrides/card/style.css')?->url)->toBe('https://example.test/app/plugins/linked-acme/overrides/card/style.css');
        } finally {
            unset($GLOBALS['wp_plugin_paths']);
        }
    });
});

it('has no URL for the real path of a linked plugin WordPress did not load', function (): void {
    linked_package(WP_PLUGIN_DIR, 'linked-acme', function (string $real): void {
        expect(bedrock_urls()->url($real.'/overrides/card/style.css'))->toBeNull();
    });
});

it('serves a file of a folder linked into the must-use plugins directory', function (): void {
    linked_package(WPMU_PLUGIN_DIR, 'linked-mu', function (string $real): void {
        expect(bedrock_urls()->url($real.'/overrides/card/style.css')?->url)->toBe('https://example.test/app/mu-plugins/linked-mu/overrides/card/style.css');
    });
});

it('serves a file of a theme in a linked folder, given through the link or by its real path', function (): void {
    linked_package(WP_CONTENT_DIR.'/themes', 'linked-theme', function (string $real, string $link): void {
        $urls = bedrock_urls('web/app/themes/linked-theme');

        expect($urls->url($link.'/overrides/card/style.css')?->url)->toBe('https://example.test/app/themes/linked-theme/overrides/card/style.css')
            ->and($urls->url($real.'/overrides/card/style.css')?->url)->toBe('https://example.test/app/themes/linked-theme/overrides/card/style.css');
    });
});

it('has no URL for a file of a theme whose folder WordPress does not serve, as in a Pollora project', function (): void {
    // The themes of a Pollora project sit at the root of the project, outside the content directory.
    $urls = bedrock_urls('web/app/themes/child');
    Functions\when('get_stylesheet_directory')->justReturn(bedrock('themes/acme'));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://example.test/app/themes/acme');

    expect($urls->url(bedrock('themes/acme/hexablock/asset-card/style.css')))->toBeNull()
        // The parent theme, in the content directory, is still served.
        ->and($urls->url(bedrock('web/app/themes/parent/hexablock/asset-card/editor.css'))?->url)->toBe('https://example.test/app/themes/parent/hexablock/asset-card/editor.css');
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

it('serves a file of a theme in a theme directory registered under the WordPress directory, from the URL of the theme', function (): void {
    // register_theme_directory(ABSPATH.'themes'): get_theme_root_uri() gives it a URL of the WordPress directory.
    $urls = bedrock_urls();
    Functions\when('get_stylesheet_directory')->justReturn(bedrock('web/wp/themes/acme'));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://themes.example.test/acme');

    expect($urls->url(bedrock('web/wp/themes/acme/hexablock/asset-card/style.css'))?->url)->toBe('https://themes.example.test/acme/hexablock/asset-card/style.css');
});

it('serves a file of a theme WordPress gives no URL from the directory its link leads to, not from the URL of the theme', function (): void {
    // A theme directory registered outside WordPress, whose theme folder is a link into the content directory:
    // get_theme_root_uri() has no URL for it and gives its path.
    $directory = sys_get_temp_dir().'/hexablock-themes-'.bin2hex(random_bytes(4));
    mkdir($directory);
    symlink(bedrock('web/app/themes/child'), $directory.'/acme');

    try {
        $urls = bedrock_urls();
        Functions\when('get_stylesheet_directory')->justReturn($directory.'/acme');
        Functions\when('get_stylesheet_directory_uri')->justReturn($directory.'/acme');

        expect($urls->url($directory.'/acme/hexablock/asset-card/style.css')?->url)->toBe('https://example.test/app/themes/child/hexablock/asset-card/style.css');
    } finally {
        unlink($directory.'/acme');
        rmdir($directory);
    }
});
