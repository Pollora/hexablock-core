<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidBlockThemeJsonException;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;

it('keeps the settings and styles of the block with the schema version', function (): void {
    $defaults = BlockThemeJson::fromArray('hexablock/card', [
        '$schema' => 'https://schemas.wp.org/trunk/theme.json',
        'version' => 3,
        'settings' => ['color' => ['palette' => []]],
        'styles' => ['spacing' => ['padding' => '1rem']],
    ]);

    expect($defaults->block)->toBe('hexablock/card')
        ->and($defaults->version)->toBe(3)
        ->and($defaults->settings)->toBe(['color' => ['palette' => []]])
        ->and($defaults->styles)->toBe(['spacing' => ['padding' => '1rem']])
        ->and($defaults->ignoredKeys)->toBe([])
        ->and($defaults->isEmpty())->toBeFalse();
});

it('accepts a file with only settings, only styles, or neither', function (array $data, bool $empty): void {
    expect(BlockThemeJson::fromArray('hexablock/card', ['version' => 3, ...$data])->isEmpty())->toBe($empty);
})->with([
    'settings only' => [['settings' => ['color' => ['text' => false]]], false],
    'styles only' => [['styles' => ['color' => ['text' => '#000']]], false],
    'empty objects' => [['settings' => [], 'styles' => []], true],
    'neither' => [[], true],
]);

it('lists the top-level keys other than settings and styles, which are left out', function (): void {
    $defaults = BlockThemeJson::fromArray('hexablock/card', [
        'version' => 3,
        'styles' => ['color' => ['text' => '#000']],
        'customTemplates' => [],
        'patterns' => ['x'],
    ]);

    expect($defaults->ignoredKeys)->toBe(['customTemplates', 'patterns']);
});

it('rejects a file it cannot file under the block', function (string $block, mixed $data, string $message): void {
    expect(fn (): BlockThemeJson => BlockThemeJson::fromArray($block, $data))
        ->toThrow(InvalidBlockThemeJsonException::class, $message);
})->with([
    'not a block name' => ['card', ['version' => 3], '"card" is not a block name'],
    'a list' => ['hexablock/card', [1, 2], 'must hold a JSON object'],
    'a string' => ['hexablock/card', 'styles', 'must hold a JSON object'],
    'no version' => ['hexablock/card', ['styles' => ['color' => []]], '"version"'],
    'version as text' => ['hexablock/card', ['version' => '3'], '"version"'],
    'version zero' => ['hexablock/card', ['version' => 0], '"version"'],
    'settings not an object' => ['hexablock/card', ['version' => 3, 'settings' => 'x'], 'The "settings"'],
    'styles as a list' => ['hexablock/card', ['version' => 3, 'styles' => ['a', 'b']], 'The "styles"'],
]);
