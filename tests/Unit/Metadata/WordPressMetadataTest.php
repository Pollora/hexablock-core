<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Blocks;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidMetadataFileException;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalMetadataFiles;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockMetadataHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressDebugWarnings;

// Blocks holds the overrides of the site in a static property: every test starts without any.
afterEach(function (): void {
    Closure::bind(static function (): void {
        Blocks::$hooks = null;
    }, null, Blocks::class)();
});

it('reads a partial block.json as an object', function (): void {
    expect((new LocalMetadataFiles)->read(metadata_fixture('parent/hexablock/merge-card/block.json')))
        ->toBe(['attributes' => ['color' => ['default' => 'rouge']], 'keywords' => ['fiche']]);
});

it('refuses a file that is missing or holds no JSON object', function (string $path): void {
    (new LocalMetadataFiles)->read(metadata_fixture($path));
})->with(['missing/block.json', 'broken/merge-card/block.json', 'broken/list.json'])
    ->throws(InvalidMetadataFileException::class);

it('merges the metadata WordPress reads, and warns about what it left out', function (): void {
    $warnings = [];
    Functions\when('wp_trigger_error')->alias(function (string $function, string $message, int $level) use (&$warnings): void {
        $warnings[] = [$function, $message, $level];
    });

    $hooks = new BlockMetadataHooks(metadata_overrides(child: true));
    $merged = $hooks->filter(merge_card_fixture());

    expect($merged)->toBeArray()
        ->and(is_array($merged) ? $merged['keywords'] : null)->toBe(['fiche'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0][2])->toBe(E_USER_WARNING);
});

it('passes on what is not metadata', function (): void {
    expect((new BlockMetadataHooks(metadata_overrides()))->filter(false))->toBeFalse();
});

it('hooks into block_type_metadata and unhooks', function (): void {
    $hooks = new BlockMetadataHooks(metadata_overrides());

    // Priority 9: before wp_migrate_old_typography_shape (10), so that an override in the old shape is migrated too.
    Functions\expect('add_filter')->once()->with('block_type_metadata', [$hooks, 'filter'], 9);
    Functions\expect('add_filter')->once()->with('get_block_type_variations', [$hooks, 'variations'], 10, 2);
    Functions\expect('add_filter')->once()->with('register_block_type_args', [$hooks, 'registered'], 10, 2);
    Functions\expect('remove_filter')->once()->with('block_type_metadata', [$hooks, 'filter'], 9);
    Functions\expect('remove_filter')->once()->with('get_block_type_variations', [$hooks, 'variations'], 10);
    Functions\expect('remove_filter')->once()->with('register_block_type_args', [$hooks, 'registered'], 10);

    $hooks->register();
    $hooks->unregister();
});

it('hooks the overrides of Blocks once, and swaps them for the ones given', function (): void {
    $first = metadata_overrides();
    $second = metadata_overrides();

    Functions\expect('add_filter')->twice()->with('block_type_metadata', Mockery::type('array'), 9);
    Functions\expect('add_filter')->twice()->with('get_block_type_variations', Mockery::type('array'), 10, 2);
    Functions\expect('add_filter')->twice()->with('register_block_type_args', Mockery::type('array'), 10, 2);
    Functions\when('remove_filter')->justReturn(true);

    expect(Blocks::boot($first))->toBe($first)
        ->and(Blocks::boot())->toBe($first)
        ->and(Blocks::extend('hexablock/merge-card'))->toBe($first->extend('hexablock/merge-card'))
        ->and(Blocks::boot($second))->toBe($second);
});

it('keeps the extend() calls made before the overrides are swapped', function (): void {
    Functions\when('add_filter')->justReturn(true);
    Functions\when('remove_filter')->justReturn(true);

    Blocks::boot(metadata_overrides());
    Blocks::extend('hexablock/merge-card')->defaults(['color' => 'vert']);

    $second = metadata_overrides();
    $second->extend('hexablock/merge-card')->supports(['align' => ['wide']]);
    Blocks::boot($second);

    $metadata = $second->merge(merge_card_fixture())->metadata;
    $attributes = is_array($metadata['attributes'] ?? null) ? $metadata['attributes'] : [];
    $supports = is_array($metadata['supports'] ?? null) ? $metadata['supports'] : [];

    expect($attributes['color']['default'] ?? null)->toBe('vert')
        ->and($supports['align'] ?? null)->toBe(['wide']);
});

it('applies the variations kept for a variations file when WordPress hands out the list of the block', function (): void {
    Functions\when('wp_trigger_error')->justReturn(null);
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->removeVariation('compact');
    $hooks = new BlockMetadataHooks($overrides);
    $hooks->filter([...merge_card_fixture(), 'variations' => 'file:./variations.php']);
    $fromFile = [['name' => 'horizontal'], ['name' => 'compact']];

    expect($hooks->variations($fromFile, new WP_Block_Type('hexablock/merge-card')))->toBe([['name' => 'horizontal']])
        ->and($hooks->variations($fromFile, new WP_Block_Type('hexablock/other')))->toBe($fromFile)
        ->and($hooks->variations($fromFile, 'not a block type'))->toBe($fromFile);
});

it('reports a late extend() in debug mode, through WordPress', function (): void {
    $messages = [];
    Functions\when('wp_trigger_error')->alias(function (string $function, string $message, int $level) use (&$messages): void {
        $messages[] = [$message, $level];
    });

    (new WordPressDebugWarnings)->warn('late');

    expect($messages)->toBe([['late', E_USER_WARNING]]);
});

it('keeps an extension obtained from Blocks before the overrides are swapped working', function (): void {
    Functions\when('add_filter')->justReturn(true);
    Functions\when('remove_filter')->justReturn(true);

    Blocks::boot(metadata_overrides());
    $card = Blocks::extend('hexablock/merge-card');
    $second = metadata_overrides();
    Blocks::boot($second);
    $card->defaults(['color' => 'noir']);

    $metadata = $second->merge(merge_card_fixture())->metadata;
    $attributes = is_array($metadata['attributes'] ?? null) ? $metadata['attributes'] : [];

    expect($attributes['color']['default'] ?? null)->toBe('noir')
        ->and(Blocks::extend('hexablock/merge-card'))->toBe($card);
});

it('reports, through WordPress, an extension of a block registered without a block.json, and returns the arguments unchanged', function (): void {
    $messages = [];
    Functions\when('wp_trigger_error')->alias(function (string $function, string $message, int $level) use (&$messages): void {
        $messages[] = [$message, $level];
    });
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/raw')->defaults(['color' => 'noir']);
    $hooks = new BlockMetadataHooks($overrides);
    $args = ['attributes' => ['color' => ['type' => 'string']]];

    expect($hooks->registered($args, 'hexablock/raw'))->toBe($args)
        ->and($hooks->registered($args, null))->toBe($args)
        ->and($messages)->toHaveCount(1)
        ->and($messages[0][0])->toContain("Blocks::extend('hexablock/raw')->defaults()", 'never applies')
        ->and($messages[0][1])->toBe(E_USER_WARNING);
});
