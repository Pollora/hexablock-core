<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableJsonFileException;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalJsonFiles;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;

function theme_json_fixture(string $path): string
{
    return dirname(__DIR__, 2).'/Fixtures/theme-json/'.$path;
}

/**
 * Plays what WordPress does for a registration it accepts: block_type_metadata_settings, then register_block_type_args.
 *
 * @param  array<string, mixed>  $metadata
 */
function register_through(ThemeJsonDefaultsHooks $hooks, array $metadata, array $settings = []): void
{
    $settings = $hooks->collect($settings, $metadata);
    $hooks->confirm($settings, $settings['name'] ?? $metadata['name'] ?? null);
}

/**
 * Stands for WP_Theme_JSON_Data: records what update_with() receives.
 */
final class RecordingThemeJsonData
{
    /** @var list<array<string, mixed>> */
    public array $updates = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function update_with(array $data): self
    {
        $this->updates[] = $data;

        return $this;
    }
}

it('decodes JSON files as associative arrays', function (): void {
    expect((new LocalJsonFiles)->decode(theme_json_fixture('blocks/late/theme.json')))
        ->toBe(['version' => 3, 'styles' => ['spacing' => ['margin' => ['top' => '7px']]]]);
});

it('throws a named exception for a file it cannot read or decode', function (string $path, string $message): void {
    expect(fn (): mixed => (new LocalJsonFiles)->decode(theme_json_fixture($path)))
        ->toThrow(UnreadableJsonFileException::class, $message);
})->with([
    'missing' => ['blocks/plain/theme.json', 'cannot be read'],
    'a directory' => ['blocks/plain', 'cannot be read'],
    'malformed' => ['blocks/broken/theme.json', 'is not valid JSON'],
]);

it('hooks into WordPress and out again', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;

    $hooks->register();

    expect(has_filter('block_type_metadata_settings', [$hooks, 'collect']))->toBe(ThemeJsonDefaultsHooks::PRIORITY)
        ->and(has_filter('register_block_type_args', [$hooks, 'confirm']))->toBe(ThemeJsonDefaultsHooks::PRIORITY)
        ->and(has_filter('wp_theme_json_data_default', [$hooks, 'inject']))->toBe(10)
        ->and(has_action('doing_it_wrong_run', [$hooks, 'refused']))->toBe(10);

    $hooks->unregister();

    expect(has_filter('block_type_metadata_settings', [$hooks, 'collect']))->toBeFalse()
        ->and(has_filter('register_block_type_args', [$hooks, 'confirm']))->toBeFalse()
        ->and(has_filter('wp_theme_json_data_default', [$hooks, 'inject']))->toBeFalse()
        ->and(has_action('doing_it_wrong_run', [$hooks, 'refused']))->toBeFalse();
});

it('warns when it is turned on after init, when blocks may be registered already', function (): void {
    Functions\when('did_action')->alias(fn (string $hook): int => $hook === 'init' ? 1 : 0);
    Functions\when('doing_action')->justReturn(false);
    Functions\expect('wp_trigger_error')->once()->with('', Mockery::on(fn (string $message): bool => str_contains($message, 'after init')), E_USER_WARNING);

    (new ThemeJsonDefaultsHooks)->register();
});

it('does not warn when it is turned on from a callback of init, which WordPress already counts as done', function (): void {
    Functions\when('did_action')->alias(fn (string $hook): int => $hook === 'init' ? 1 : 0);
    Functions\when('doing_action')->alias(fn (?string $hook = null): bool => $hook === 'init');
    Functions\expect('wp_trigger_error')->never();

    (new ThemeJsonDefaultsHooks)->register();
});

it('forgets the block.json of a registration WordPress refuses, so that a registration by name does not take it', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;

    // register_block_type() of a name already registered: WordPress reads the block.json, then refuses it with
    // _doing_it_wrong('WP_Block_Type_Registry::register', ...), and register_block_type_args never runs for it.
    $hooks->collect(['name' => 'hexablock/swatch'], ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json')]);
    $hooks->refused('WP_Block_Type_Registry::register');
    // Later, register_block_type('hexablock/swatch', [...]): no block.json, straight to register_block_type_args.
    $hooks->confirm([], 'hexablock/swatch');

    expect($hooks->defaults->blocks())->toBe([]);
});

it('keeps the block.json noted when WordPress reports another mistake', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;

    $hooks->collect(['name' => 'hexablock/swatch'], ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json')]);
    $hooks->refused('register_block_script_handle');
    $hooks->confirm([], 'hexablock/swatch');

    expect($hooks->defaults->blocks())->toBe(['hexablock/swatch']);
});

it('records a block once WordPress accepts it, and returns what it receives unchanged', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    $metadata = ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json'), 'title' => 'Swatch'];
    $settings = ['name' => 'hexablock/swatch', 'title' => 'Swatch'];

    expect($hooks->collect($settings, $metadata))->toBe($settings)
        ->and($hooks->defaults->blocks())->toBe([])
        ->and($hooks->confirm(['title' => 'Swatch'], 'hexablock/swatch'))->toBe(['title' => 'Swatch'])
        ->and($hooks->defaults->blocks())->toBe(['hexablock/swatch']);
});

it('ignores a registration WordPress refuses: the file of the block already registered stays', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    register_through($hooks, ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json')]);

    // A second register_block_type() of the same name from a folder without theme.json: WordPress refuses it before
    // register_block_type_args, so confirm() never runs for it.
    $hooks->collect(['name' => 'hexablock/swatch'], ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/plain/block.json')]);

    expect($hooks->defaults->blocks())->toBe(['hexablock/swatch'])
        ->and($hooks->defaults->themeJson()[0]['styles']['blocks'])->toHaveKey('hexablock/swatch');
});

it('files the defaults under the name given to register_block_type(), which wins over the file', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;

    register_through($hooks, ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json')], ['name' => 'acme/swatch']);
    register_through($hooks, ['file' => theme_json_fixture('blocks/late/block.json')], ['name' => 'acme/late']);

    expect($hooks->defaults->blocks())->toBe(['acme/swatch', 'acme/late']);
});

it('skips metadata it cannot use and the blocks of WordPress', function (mixed $metadata): void {
    $hooks = new ThemeJsonDefaultsHooks;

    expect($hooks->collect(['title' => 'x'], $metadata))->toBe(['title' => 'x']);
    $hooks->confirm([], is_array($metadata) ? ($metadata['name'] ?? null) : null);

    expect($hooks->defaults->blocks())->toBe([]);
})->with([
    'not an array' => ['metadata'],
    'no file (metadata collection without block.json)' => [['name' => 'hexablock/swatch', 'file' => null]],
    'no name' => [['file' => theme_json_fixture('blocks/swatch/block.json')]],
    'a core block' => [['name' => 'core/paragraph', 'file' => theme_json_fixture('blocks/swatch/block.json')]],
    'no theme.json' => [['name' => 'hexablock/plain', 'file' => theme_json_fixture('blocks/plain/block.json')]],
]);

it('merges the defaults of the blocks into the default layer with update_with()', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    register_through($hooks, ['name' => 'hexablock/late', 'file' => theme_json_fixture('blocks/late/block.json')]);
    $data = new RecordingThemeJsonData;

    expect($hooks->inject($data))->toBe($data)
        ->and($data->updates)->toBe([['version' => 3, 'styles' => ['blocks' => ['hexablock/late' => ['spacing' => ['margin' => ['top' => '7px']]]]]]]);
});

it('leaves the data alone when it has no update_with()', function (mixed $data): void {
    expect((new ThemeJsonDefaultsHooks)->inject($data))->toBe($data);
})->with([
    'null' => [null],
    'an array' => [['version' => 3]],
    'another object' => [new ArrayObject],
]);

it('reports a broken file with wp_trigger_error(), which prints only in debug mode, and goes on', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    register_through($hooks, ['name' => 'hexablock/broken', 'file' => theme_json_fixture('blocks/broken/block.json')]);
    register_through($hooks, ['name' => 'hexablock/late', 'file' => theme_json_fixture('blocks/late/block.json')]);
    $data = new RecordingThemeJsonData;

    Functions\expect('wp_trigger_error')->once()->with('', Mockery::on(
        fn (string $message): bool => str_starts_with($message, 'HexaBlock: ') && str_contains($message, '"hexablock/broken"') && str_contains($message, 'not valid JSON'),
    ), E_USER_WARNING);

    $hooks->inject($data);
    $hooks->inject(new RecordingThemeJsonData);

    expect($data->updates)->toHaveCount(1)
        ->and(array_keys($data->updates[0]['styles']['blocks']))->toBe(['hexablock/late']);
});
