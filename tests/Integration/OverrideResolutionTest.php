<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ObjectCacheOverrideCache;

it('resolves the files of a block along the themes of WordPress and its filters', function (): void {
    $fixtures = dirname(__DIR__).'/Fixtures/override';
    $child = static fn (): string => $fixtures.'/child';
    $parent = static fn (): string => $fixtures.'/parent';
    $script = static fn (?string $path): string => '/filtered/view.js';

    add_filter('stylesheet_directory', $child);
    add_filter('template_directory', $parent);
    add_filter('pollora/hexablock/script', $script);

    try {
        $resolver = OverrideResolverFactory::create();
        $resolver->flush();
        $block = new OverridableBlock('hexablock/card', $fixtures.'/blocks/card');

        expect($resolver->resolve($block, OverrideLayer::View)?->path)->toBe($fixtures.'/child/hexablock/card/render.php')
            ->and($resolver->resolve($block, OverrideLayer::Style)?->source)->toBe(OverrideSource::ParentTheme)
            ->and($resolver->resolve($block, OverrideLayer::EditorStyle)?->source)->toBe(OverrideSource::Block)
            ->and($resolver->resolve($block, OverrideLayer::Script)?->path)->toBe('/filtered/view.js')
            // The second resolver of the request reads the object cache.
            ->and(OverrideResolverFactory::create()->resolve($block, OverrideLayer::View)?->source)->toBe(OverrideSource::ChildTheme);
    } finally {
        remove_filter('stylesheet_directory', $child);
        remove_filter('template_directory', $parent);
        remove_filter('pollora/hexablock/script', $script);
    }
});

it('never reads an entry of the object cache written before a flush', function (): void {
    $cache = new ObjectCacheOverrideCache;
    $cache->set('integration', [['path' => '/a.php', 'source' => 'block']]);

    expect($cache->get('integration'))->toBe([['path' => '/a.php', 'source' => 'block']]);

    $cache->flush();

    expect($cache->get('integration'))->toBeNull();
});
