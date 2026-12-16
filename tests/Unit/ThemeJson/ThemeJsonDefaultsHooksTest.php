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

    expect(has_filter('block_type_metadata', [$hooks, 'collect']))->toBe(ThemeJsonDefaultsHooks::PRIORITY)
        ->and(has_filter('wp_theme_json_data_default', [$hooks, 'inject']))->toBe(10);

    $hooks->unregister();

    expect(has_filter('block_type_metadata', [$hooks, 'collect']))->toBeFalse()
        ->and(has_filter('wp_theme_json_data_default', [$hooks, 'inject']))->toBeFalse();
});

it('records a block from its metadata and returns the metadata unchanged', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    $metadata = ['name' => 'hexablock/swatch', 'file' => theme_json_fixture('blocks/swatch/block.json'), 'title' => 'Swatch'];

    expect($hooks->collect($metadata))->toBe($metadata)
        ->and($hooks->defaults->blocks())->toBe(['hexablock/swatch']);
});

it('skips metadata it cannot use and the blocks of WordPress', function (mixed $metadata): void {
    $hooks = new ThemeJsonDefaultsHooks;

    expect($hooks->collect($metadata))->toBe($metadata)
        ->and($hooks->defaults->blocks())->toBe([]);
})->with([
    'not an array' => ['metadata'],
    'no file (metadata collection without block.json)' => [['name' => 'hexablock/swatch', 'file' => null]],
    'no name' => [['file' => theme_json_fixture('blocks/swatch/block.json')]],
    'a core block' => [['name' => 'core/paragraph', 'file' => theme_json_fixture('blocks/swatch/block.json')]],
    'no theme.json' => [['name' => 'hexablock/plain', 'file' => theme_json_fixture('blocks/plain/block.json')]],
]);

it('merges the defaults of the blocks into the default layer with update_with()', function (): void {
    $hooks = new ThemeJsonDefaultsHooks;
    $hooks->collect(['name' => 'hexablock/late', 'file' => theme_json_fixture('blocks/late/block.json')]);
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
    $hooks->collect(['name' => 'hexablock/broken', 'file' => theme_json_fixture('blocks/broken/block.json')]);
    $hooks->collect(['name' => 'hexablock/late', 'file' => theme_json_fixture('blocks/late/block.json')]);
    $data = new RecordingThemeJsonData;

    Functions\expect('wp_trigger_error')->once()->with('', Mockery::on(
        fn (string $message): bool => str_starts_with($message, 'HexaBlock: ') && str_contains($message, '"hexablock/broken"') && str_contains($message, 'not valid JSON'),
    ), E_USER_WARNING);

    $hooks->inject($data);
    $hooks->inject(new RecordingThemeJsonData);

    expect($data->updates)->toHaveCount(1)
        ->and(array_keys($data->updates[0]['styles']['blocks']))->toBe(['hexablock/late']);
});
