<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ObjectCacheOverrideCache;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressThemeDirectories;

function override_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/override'.($path === '' ? '' : '/'.$path);
}

it('reads the directories of the active theme from WordPress', function (): void {
    Functions\when('get_stylesheet_directory')->justReturn('/wp/themes/child');
    Functions\when('get_template_directory')->justReturn('/wp/themes/parent');

    $themes = new WordPressThemeDirectories;

    expect([$themes->stylesheet(), $themes->template()])->toBe(['/wp/themes/child', '/wp/themes/parent']);
});

it('runs the filters of WordPress with every argument', function (): void {
    Filters\expectApplied('pollora/hexablock/view')->once()->with('/a.php', 'hexablock/card', ['/a.php'])->andReturn('/b.php');

    expect((new WordPressHooks)->filter('pollora/hexablock/view', '/a.php', 'hexablock/card', ['/a.php']))->toBe('/b.php');
});

it('sees the readable files of the disk only', function (): void {
    $files = new LocalFiles;

    expect($files->exists(override_fixture('blocks/card/render.php')))->toBeTrue()
        ->and($files->exists(override_fixture('blocks/card')))->toBeFalse()
        ->and($files->exists(override_fixture('blocks/card/missing.php')))->toBeFalse();
});

/**
 * An object cache in memory, with the last_changed helpers of WordPress, so the adapter is tested as WordPress runs it.
 *
 * @param  array<string, array<string, mixed>>  $store
 * @param  list<int>  $expirations
 */
function fake_object_cache(array &$store, array &$expirations = []): void
{
    Functions\when('wp_cache_set')->alias(function (string $key, mixed $value, string $group, int $expire) use (&$store, &$expirations): bool {
        $store[$group][$key] = $value;
        $expirations[] = $expire;

        return true;
    });
    Functions\when('wp_cache_get')->alias(function (string $key, string $group) use (&$store): mixed {
        return $store[$group][$key] ?? false;
    });
    Functions\when('wp_cache_get_last_changed')->alias(function (string $group) use (&$store): string {
        return $store[$group]['last_changed'] ??= '1';
    });
    Functions\when('wp_cache_set_last_changed')->alias(function (string $group) use (&$store): string {
        return $store[$group]['last_changed'] = (string) ((int) ($store[$group]['last_changed'] ?? '1') + 1);
    });
}

it('keeps the files found in the hexablock group of the object cache', function (): void {
    $store = [];
    fake_object_cache($store);

    $cache = new ObjectCacheOverrideCache;
    $cache->set('k', [['path' => '/a.php', 'source' => 'block']]);
    $cache->set('none', []);

    expect($cache->get('k'))->toBe([['path' => '/a.php', 'source' => 'block']])
        ->and($cache->get('none'))->toBe([])
        ->and($cache->get('missing'))->toBeNull()
        ->and(array_keys($store))->toBe(['hexablock']);
});

it('lets an entry live an hour by default, or as long as it is told', function (): void {
    $store = [];
    $expirations = [];
    fake_object_cache($store, $expirations);

    (new ObjectCacheOverrideCache)->set('k', []);
    (new ObjectCacheOverrideCache(expiration: 0))->set('k', []);

    expect($expirations)->toBe([3600, 0]);
});

it('treats an entry it did not write as a miss', function (mixed $value): void {
    Functions\when('wp_cache_get_last_changed')->justReturn('1');
    Functions\when('wp_cache_get')->justReturn($value);

    expect((new ObjectCacheOverrideCache)->get('k'))->toBeNull();
})->with([
    'a miss' => [false],
    'a string' => ['/a.php'],
    'a map' => [['a' => ['path' => '/a.php', 'source' => 'block']]],
    'a file without a source' => [[['path' => '/a.php']]],
]);

it('never reads an entry written before a flush, even when the object cache cannot flush a group', function (): void {
    $store = [];
    fake_object_cache($store);
    Functions\when('wp_cache_supports')->justReturn(false);
    Functions\expect('wp_cache_flush_group')->never();

    $cache = new ObjectCacheOverrideCache;
    $cache->set('k', [['path' => '/a.php', 'source' => 'block']]);
    $cache->flush();

    expect($cache->get('k'))->toBeNull();
});

it('also frees its group when the object cache can flush one', function (): void {
    $store = [];
    fake_object_cache($store);
    Functions\when('wp_cache_supports')->justReturn(true);
    Functions\expect('wp_cache_flush_group')->once()->with('hexablock')->andReturn(true);

    (new ObjectCacheOverrideCache)->flush();
});

it('resolves the files of a block on disk through WordPress', function (): void {
    Functions\when('get_stylesheet_directory')->justReturn(override_fixture('child'));
    Functions\when('get_template_directory')->justReturn(override_fixture('parent'));
    $store = [];
    fake_object_cache($store);

    $resolver = OverrideResolverFactory::create()->addDirectory(override_fixture('plugin'));
    $block = new OverridableBlock('hexablock/card', override_fixture('blocks/card'));

    expect($resolver->resolve($block, OverrideLayer::View)?->source)->toBe(OverrideSource::ChildTheme)
        ->and($resolver->resolve($block, OverrideLayer::Style)?->source)->toBe(OverrideSource::ParentTheme)
        ->and($resolver->resolve($block, OverrideLayer::Script)?->source)->toBe(OverrideSource::Directory)
        ->and($resolver->resolve($block, OverrideLayer::EditorStyle)?->source)->toBe(OverrideSource::Block)
        ->and($resolver->resolve($block, OverrideLayer::Metadata)?->path)->toBe(override_fixture('blocks/card/block.json'));
});
