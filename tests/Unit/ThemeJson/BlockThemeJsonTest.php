<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidBlockThemeJsonException;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;

it('keeps the settings and styles of the block with the schema version', function (): void {
    $defaults = BlockThemeJson::fromArray('hexablock/card', [
        '$schema' => 'https://schemas.wp.org/trunk/theme.json',
        'version' => 3,
        'settings' => ['color' => ['custom' => false]],
        'styles' => ['spacing' => ['padding' => '1rem']],
    ]);

    expect($defaults->block)->toBe('hexablock/card')
        ->and($defaults->version)->toBe(3)
        ->and($defaults->settings)->toBe(['color' => ['custom' => false]])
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
    'uppercase' => ['Acme/Card', ['version' => 3], 'is not a block name'],
    'underscore' => ['acme/my_card', ['version' => 3], 'is not a block name'],
    'a list' => ['hexablock/card', [1, 2], 'must hold a JSON object'],
    'a string' => ['hexablock/card', 'styles', 'must hold a JSON object'],
    'no version' => ['hexablock/card', ['styles' => ['color' => []]], '"version"'],
    'version as text' => ['hexablock/card', ['version' => '3'], '"version"'],
    'version zero' => ['hexablock/card', ['version' => 0], '"version"'],
    'settings not an object' => ['hexablock/card', ['version' => 3, 'settings' => 'x'], 'The "settings"'],
    'styles as a list' => ['hexablock/card', ['version' => 3, 'styles' => ['a', 'b']], 'The "styles"'],
]);

it('accepts every block name WordPress accepts', function (string $block): void {
    expect(BlockThemeJson::fromArray($block, ['version' => 3])->block)->toBe($block);
})->with(['10up/card', 'acme/3d-card', 'my-plugin/card-2', '-x/-y']);

it('leaves out the presets, which a theme could not replace, and keeps the other settings', function (): void {
    $defaults = BlockThemeJson::fromArray('hexablock/card', [
        'version' => 3,
        'settings' => [
            'color' => ['palette' => [['slug' => 'accent', 'color' => '#00f', 'name' => 'Accent']], 'custom' => false],
            'typography' => ['fontSizes' => [], 'fontFamilies' => []],
            'spacing' => ['spacingScale' => ['steps' => 3], 'units' => ['px']],
            'shadow' => ['presets' => []],
            'border' => ['radiusSizes' => []],
            'dimensions' => ['aspectRatios' => [], 'dimensionSizes' => []],
        ],
        'styles' => ['color' => ['text' => '#000']],
    ]);

    expect($defaults->settings)->toBe(['color' => ['custom' => false], 'spacing' => ['units' => ['px']]])
        ->and($defaults->ignoredPresets)->toBe([
            'color.palette', 'typography.fontSizes', 'typography.fontFamilies', 'spacing.spacingScale',
            'shadow.presets', 'dimensions.aspectRatios', 'dimensions.dimensionSizes', 'border.radiusSizes',
        ])
        ->and($defaults->styles)->toBe(['color' => ['text' => '#000']]);
});

it('leaves out every preset setting WordPress defines', function (string $group, string $key): void {
    $defaults = BlockThemeJson::fromArray('hexablock/card', ['version' => 3, 'settings' => [$group => [$key => []]]]);

    expect($defaults->settings)->toBe([])->and($defaults->ignoredPresets)->toBe([$group.'.'.$key]);
})->with(BlockThemeJson::PRESET_PATHS);

it('ignores a preset group that is not an object', function (): void {
    expect(BlockThemeJson::fromArray('hexablock/card', ['version' => 3, 'settings' => ['color' => true]])->ignoredPresets)->toBe([]);
});

it('lists the places of a tree another one no longer holds, each at the highest level it is missing from', function (array $given, array $kept, array $expected): void {
    expect(BlockThemeJson::missingPaths($given, $kept, 'styles'))->toBe($expected);
})->with([
    'nothing left out' => [['color' => ['text' => '#000']], ['color' => ['text' => '#000']], []],
    'a key' => [['color' => ['text' => '#000', 'nope' => 'x']], ['color' => ['text' => '#000']], ['styles.color.nope']],
    'a whole group' => [['color' => 'red', 'spacing' => ['padding' => '1rem']], ['spacing' => ['padding' => '1rem']], ['styles.color']],
    'deep, in order' => [['a' => ['b' => ['c' => 1, 'd' => 2]], 'e' => 3], ['a' => ['b' => ['c' => 1]]], ['styles.a.b.d', 'styles.e']],
    'a list item' => [['l' => ['x', 'y']], ['l' => ['x']], ['styles.l.1']],
    'a value changed, not left out' => [['color' => ['text' => ['x']]], ['color' => ['text' => 'x']], []],
    'everything' => [['color' => ['text' => '#000']], [], ['styles.color']],
]);

it('names the faulty key inside a group the schema removed once emptied, when the schema knows the group', function (): void {
    $known = [['color'], ['elements'], ['elements', 'link']];
    $asked = [];
    $knows = static function (array $keys) use ($known, &$asked): bool {
        $asked[] = $keys;

        return in_array($keys, $known, true);
    };

    $paths = BlockThemeJson::missingPaths(
        ['color' => ['nope' => true], 'nope' => ['a' => true], 'elements' => ['link' => [':nope' => ['color' => ['text' => 'x']]]], 'shadow' => 'x'],
        [],
        'styles',
        $knows,
    );

    expect($paths)->toBe(['styles.color.nope', 'styles.nope', 'styles.elements.link.:nope', 'styles.shadow'])
        // Only a group (an object with keys) is asked about: a value is reported where it is.
        ->and($asked)->toBe([['color'], ['nope'], ['elements'], ['elements', 'link'], ['elements', 'link', ':nope']]);
});
