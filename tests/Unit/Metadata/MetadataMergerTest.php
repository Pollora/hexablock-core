<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Metadata\MergedMetadata;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataMerger;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataPatch;

it('merges objects key by key, deeply (rule 1)', function (): void {
    $merged = merge_card(['attributes' => ['color' => ['default' => 'rouge']], 'supports' => ['spacing' => ['padding' => true]]]);

    expect($merged['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'rouge'],
        'title' => ['type' => 'string', 'default' => ''],
    ])->and($merged['supports'])->toBe(['align' => ['wide', 'full'], 'html' => false, 'spacing' => ['padding' => true]])
        ->and($merged['title'])->toBe('Card');
});

it('replaces a list as a whole (rule 2)', function (array $patch, string $key, mixed $expected): void {
    expect(data_get_path(merge_card($patch), $key))->toBe($expected);
})->with([
    'keywords are not appended' => [['keywords' => ['fiche']], 'keywords', ['fiche']],
    'an item is taken out' => [['supports' => ['align' => ['wide']]], 'supports.align', ['wide']],
    'an empty list empties it' => [['keywords' => []], 'keywords', []],
    'a scalar replaces a list' => [['supports' => ['align' => true]], 'supports.align', true],
]);

it('keeps an object when the patch gives an empty one (rule 1)', function (): void {
    expect(merge_card(['supports' => []])['supports'])->toBe(card_metadata()['supports']);
});

it('merges variations and styles by name (rule 3)', function (string $key): void {
    $existing = card_metadata()[$key];
    $first = $key === 'variations' ? 'horizontal' : 'default';

    $merged = merge_card([$key => [['name' => $first, 'description' => 'Changed'], ['name' => 'new', 'title' => 'New']]])[$key];

    expect($merged)->toBe([
        [...$existing[0], 'description' => 'Changed'],
        $existing[1],
        ['name' => 'new', 'title' => 'New'],
    ]);
})->with(['variations', 'styles']);

it('removes a key set to null (rule 4)', function (): void {
    $merged = merge_card(['attributes' => ['color' => null, 'title' => ['default' => null]], 'keywords' => null]);

    expect($merged['attributes'])->toBe(['title' => ['type' => 'string']])
        ->and($merged)->not->toHaveKey('keywords');
});

it('removes a variation or a style named with remove: true (rule 4)', function (string $key): void {
    $existing = card_metadata()[$key];

    $merged = merge_card([$key => [['name' => $existing[0]['name'], 'remove' => true], ['name' => 'unknown', 'remove' => true]]]);

    expect($merged[$key])->toBe([$existing[1]]);
})->with(['variations', 'styles']);

it('removes nulls from a new variation, and never keeps the remove flag', function (): void {
    $merged = merge_card(['variations' => [['name' => 'new', 'title' => 'New', 'icon' => null, 'remove' => false]]]);

    expect($merged['variations'][2])->toBe(['name' => 'new', 'title' => 'New']);
});

it('applies the patches in order, each over the previous ones (rule 5)', function (): void {
    $merged = merge_card(
        ['attributes' => ['color' => ['default' => 'vert']], 'title' => 'Plugin card'],
        ['attributes' => ['color' => ['default' => 'rouge']]],
    );

    expect($merged['attributes']['color']['default'])->toBe('rouge')
        ->and($merged['title'])->toBe('Plugin card');
});

it('never changes name or apiVersion, and says so (rule 6)', function (): void {
    $result = (new MetadataMerger)->merge(card_metadata(), new MetadataPatch(
        ['name' => 'acme/card', 'apiVersion' => 2, 'title' => 'Fiche'],
        '/theme/hexablock/card/block.json',
    ));

    expect($result->metadata['name'])->toBe('hexablock/card')
        ->and($result->metadata['apiVersion'])->toBe(3)
        ->and($result->metadata['title'])->toBe('Fiche')
        ->and($result->warnings)->toHaveCount(2)
        ->and($result->warnings[0])->toContain('"name"', '/theme/hexablock/card/block.json');
});

/**
 * @param  array<array-key, mixed>  $array
 */
function data_get_path(array $array, string $path): mixed
{
    foreach (explode('.', $path) as $key) {
        $array = is_array($array) ? $array[$key] : null;
    }

    return $array;
}

/**
 * @param  array<array-key, mixed>  $metadata
 * @param  array<array-key, mixed>  ...$patches
 */
function merge_with_warnings(array $metadata, array ...$patches): MergedMetadata
{
    return (new MetadataMerger)->merge(
        $metadata,
        ...array_map(static fn (array $values): MetadataPatch => new MetadataPatch($values, '/theme/hexablock/card/block.json'), $patches),
    );
}

it('never changes file or render, and says so (rule 6)', function (string $key, mixed $original, mixed $patch): void {
    $metadata = [...card_metadata(), $key => $original];
    $result = merge_with_warnings(array_filter($metadata, static fn (mixed $value): bool => $value !== null), [$key => $patch]);

    expect($result->metadata[$key] ?? null)->toBe($original)
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"'.$key.'"', '/theme/hexablock/card/block.json');
})->with([
    'file moved' => ['file', '/plugin/blocks/card/block.json', '/theme/card/block.json'],
    'file removed' => ['file', '/plugin/blocks/card/block.json', null],
    'render set on a block that has none (ADR 0001, R2)' => ['render', null, 'file:./render.php'],
    'render changed' => ['render', 'file:./render.php', 'file:./other.php'],
    'render removed' => ['render', 'file:./render.php', null],
]);

it('says nothing about a protected key that the override leaves as it is (a full block.json copied in a theme)', function (string $key, mixed $value): void {
    $metadata = [...card_metadata(), 'render' => 'file:./render.php'];

    $result = merge_with_warnings($metadata, [$key => $value, 'title' => 'Fiche']);

    expect($result->warnings)->toBe([])
        ->and($result->metadata['title'])->toBe('Fiche');
})->with([
    'name' => ['name', 'hexablock/card'],
    'apiVersion' => ['apiVersion', 3],
    'render' => ['render', 'file:./render.php'],
    'file absent and null' => ['file', null],
]);

it('replaces a default as a whole: a default is a value, not a structure', function (): void {
    $metadata = ['name' => 'hexablock/card', 'attributes' => ['style' => ['type' => 'object', 'default' => ['color' => 'bleu', 'size' => 'm']]]];

    expect(merge_with_warnings($metadata, ['attributes' => ['style' => ['default' => ['color' => 'rouge']]]])->metadata['attributes']['style'])
        ->toBe(['type' => 'object', 'default' => ['color' => 'rouge']])
        ->and(merge_with_warnings($metadata, ['attributes' => ['style' => ['default' => []]]])->metadata['attributes']['style']['default'])->toBe([])
        ->and(merge_with_warnings($metadata, ['attributes' => ['style' => ['default' => ['color' => null]]]])->metadata['attributes']['style']['default'])->toBe(['color' => null])
        ->and(merge_with_warnings($metadata, ['attributes' => ['style' => ['default' => null]]])->metadata['attributes']['style'])->toBe(['type' => 'object']);
});

it('replaces the attribute values of a variation and of the example as a whole', function (): void {
    $metadata = [
        'name' => 'hexablock/card',
        'example' => ['attributes' => ['style' => ['color' => 'bleu', 'size' => 'm'], 'title' => 'Example']],
        'variations' => [['name' => 'compact', 'attributes' => ['style' => ['color' => 'bleu', 'size' => 'm'], 'title' => 'Compact']]],
    ];

    $merged = merge_with_warnings($metadata, [
        'example' => ['attributes' => ['style' => ['size' => 's']]],
        'variations' => [['name' => 'compact', 'attributes' => ['style' => ['size' => 's']]]],
    ])->metadata;

    expect($merged['example']['attributes'])->toBe(['style' => ['size' => 's'], 'title' => 'Example'])
        ->and($merged['variations'][0]['attributes'])->toBe(['style' => ['size' => 's'], 'title' => 'Compact']);
});

it('empties variations and styles with an empty list', function (string $key): void {
    expect(merge_card([$key => []])[$key])->toBe([]);
})->with(['variations', 'styles']);

it('refuses variations or styles that are not a list, with a warning', function (string $key, mixed $value): void {
    $result = merge_with_warnings(card_metadata(), [$key => $value]);

    expect($result->metadata[$key])->toBe(card_metadata()[$key])
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"'.$key.'"', '/theme/hexablock/card/block.json');
})->with([
    'variations as an object' => ['variations', ['compact' => ['title' => 'Compact']]],
    'variations as a file' => ['variations', 'file:./variations.php'],
    'styles as an object' => ['styles', ['outline' => ['label' => 'Outline']]],
    'styles as a string' => ['styles', 'outline'],
]);

it('refuses an item of variations or styles without a name, and keeps the others', function (string $key, mixed $item): void {
    $result = merge_with_warnings(card_metadata(), [$key => [$item, ['name' => 'new', 'title' => 'New']]]);

    expect($result->metadata[$key])->toBe([...card_metadata()[$key], ['name' => 'new', 'title' => 'New']])
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"'.$key.'"', 'name');
})->with([
    'variation without a name' => ['variations', ['title' => 'Nameless']],
    'variation with an empty name' => ['variations', ['name' => '', 'title' => 'Empty']],
    'variation removed without a name' => ['variations', ['remove' => true]],
    'variation that is not an object' => ['variations', 'compact'],
    'style with a name that is not a string' => ['styles', ['name' => 3, 'label' => 'Three']],
]);

it('leaves variations given as a file untouched, and keeps what the overrides ask for the list the file returns', function (): void {
    $result = merge_with_warnings(
        ['name' => 'hexablock/card', 'variations' => 'file:./variations.php'],
        ['variations' => [['name' => 'wide', 'title' => 'Wide'], ['name' => 'compact', 'remove' => true]]],
        ['variations' => [['name' => 'horizontal', 'title' => 'Row']]],
    );

    expect($result->metadata['variations'])->toBe('file:./variations.php')
        ->and($result->warnings)->toBe([])
        ->and($result->pendingVariations)->toBe([
            ['name' => 'wide', 'title' => 'Wide'],
            ['name' => 'compact', 'remove' => true],
            ['name' => 'horizontal', 'title' => 'Row'],
        ]);
});

it('applies what was kept for a variations file to the list the file returns: add, remove, merge by name', function (): void {
    $fromFile = [['name' => 'horizontal', 'title' => 'Horizontal', 'attributes' => ['layout' => 'row']], ['name' => 'compact', 'title' => 'Compact']];

    $variations = (new MetadataMerger)->mergeVariations($fromFile, [
        ['name' => 'wide', 'title' => 'Wide'],
        ['name' => 'compact', 'remove' => true],
        ['name' => 'horizontal', 'title' => 'Row'],
    ]);

    expect($variations)->toBe([
        ['name' => 'horizontal', 'title' => 'Row', 'attributes' => ['layout' => 'row']],
        ['name' => 'wide', 'title' => 'Wide'],
    ]);
});

it('drops a variations file, and what was kept for it, on null or an empty list', function (mixed $value, mixed $expected, array $pending): void {
    $result = merge_with_warnings(
        ['name' => 'hexablock/card', 'variations' => 'file:./variations.php'],
        ['variations' => [['name' => 'wide', 'title' => 'Wide']]],
        ['variations' => $value],
        ['variations' => [['name' => 'late', 'title' => 'Late']]],
    );

    expect($result->metadata['variations'] ?? null)->toBe($expected)
        ->and($result->pendingVariations)->toBe($pending);
})->with([
    // With no variations left, a later item waits for the list WordPress builds, as on a block that has none.
    'null' => [null, null, [['name' => 'late', 'title' => 'Late']]],
    'an empty list' => [[], [['name' => 'late', 'title' => 'Late']], []],
]);

it('never writes variations into a block that has none: what the overrides ask waits for the list WordPress builds (a variation_callback)', function (): void {
    $metadata = ['name' => 'core/post-terms', 'attributes' => []];

    $result = merge_with_warnings($metadata, ['variations' => [['name' => 'post_tag', 'remove' => true]]], ['variations' => [['name' => 'extra', 'title' => 'Extra']]]);

    expect($result->metadata)->not->toHaveKey('variations')
        ->and($result->warnings)->toBe([])
        ->and($result->pendingVariations)->toBe([['name' => 'post_tag', 'remove' => true], ['name' => 'extra', 'title' => 'Extra']]);
});

it('writes an empty list of variations into a block that has none, since emptying is what was asked', function (): void {
    $result = merge_with_warnings(['name' => 'core/post-terms'], ['variations' => [['name' => 'x', 'title' => 'X']]], ['variations' => []]);

    expect($result->metadata['variations'])->toBe([])
        ->and($result->pendingVariations)->toBe([]);
});

it('says nothing about a variations file that the override repeats (a full block.json copied in a theme)', function (): void {
    $result = merge_with_warnings(['name' => 'hexablock/card', 'variations' => 'file:./variations.php'], ['variations' => 'file:./variations.php', 'title' => 'Fiche']);

    expect($result->warnings)->toBe([])
        ->and($result->metadata['variations'])->toBe('file:./variations.php')
        ->and($result->metadata['title'])->toBe('Fiche');
});

it('refuses attributes or supports that are not objects, with a warning', function (string $key, mixed $value): void {
    $result = merge_with_warnings(card_metadata(), [$key => $value]);

    expect($result->metadata[$key])->toBe(card_metadata()[$key])
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"'.$key.'"', '/theme/hexablock/card/block.json');
})->with([
    'attributes as a list' => ['attributes', ['oops']],
    'attributes as a string' => ['attributes', 'oops'],
    'supports as a boolean' => ['supports', true],
    'supports as a list' => ['supports', ['align']],
]);

it('refuses an attribute that is not an object, or a new one without a type, and keeps the others', function (mixed $attribute): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['typo' => $attribute, 'color' => ['default' => 'rouge']]]);

    expect($result->metadata['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'rouge'],
        'title' => ['type' => 'string', 'default' => ''],
    ])->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"typo"');
})->with([
    'a default for an attribute the block does not have' => [['default' => 'x']],
    'a schema without a type' => [['enum' => ['a', 'b']]],
    'a schema whose type is null' => [['type' => null, 'default' => 'x']],
    'not an object' => ['string'],
]);

it('never takes the type away from an existing attribute: "type": null is ignored with a warning, the rest of the attribute is merged', function (): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['color' => ['type' => null, 'default' => 'rouge'], 'title' => ['type' => null]]]);

    expect($result->metadata['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'rouge'],
        'title' => ['type' => 'string', 'default' => ''],
    ])->and($result->warnings)->toHaveCount(2)
        ->and($result->warnings[0])->toContain('"type": null', '"color"', '/theme/hexablock/card/block.json')
        ->and($result->warnings[1])->toContain('"type": null', '"title"');
});

it('still changes the type of an existing attribute, and removes the attribute itself with null', function (): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['color' => ['type' => ['string', 'null']], 'title' => null]]);

    expect($result->metadata['attributes'])->toBe(['color' => ['type' => ['string', 'null'], 'default' => 'bleu']])
        ->and($result->warnings)->toBe([]);
});

it('adds a new attribute that has a type, and removes an unknown one silently', function (): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['badge' => ['type' => ['string', 'null']], 'unknown' => null]]);

    expect($result->metadata['attributes']['badge'])->toBe(['type' => ['string', 'null']])
        ->and($result->warnings)->toBe([]);
});

it('merges into an object of supports, deeply, even the default of a layout: null takes a key out', function (): void {
    $metadata = ['name' => 'hexablock/card', 'supports' => ['layout' => ['default' => ['type' => 'flex', 'flexWrap' => 'nowrap']]]];

    expect(merge_with_warnings($metadata, ['supports' => ['layout' => ['default' => ['type' => 'constrained']]]])->metadata['supports']['layout']['default'])
        ->toBe(['type' => 'constrained', 'flexWrap' => 'nowrap'])
        ->and(merge_with_warnings($metadata, ['supports' => ['layout' => ['default' => ['type' => 'constrained', 'flexWrap' => null]]]])->metadata['supports']['layout']['default'])
        ->toBe(['type' => 'constrained'])
        ->and(merge_with_warnings($metadata, ['supports' => ['layout' => ['default' => null]]], ['supports' => ['layout' => ['default' => ['type' => 'constrained']]]])->metadata['supports']['layout']['default'])
        ->toBe(['type' => 'constrained']);
});

it('never takes the type away from a schema inside an attribute: items, properties, anyOf and the others', function (): void {
    $metadata = ['name' => 'hexablock/card', 'attributes' => ['list' => [
        'type' => 'array',
        'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'size' => ['type' => 'number']], 'additionalProperties' => ['type' => 'string']],
    ]]];
    $patch = ['attributes' => ['list' => [
        'items' => [
            'type' => null,
            'properties' => ['label' => ['type' => null, 'default' => 'x'], 'size' => null],
            'additionalProperties' => ['type' => null],
            'patternProperties' => ['^x-' => ['type' => null]],
        ],
        'anyOf' => [['type' => null, 'minItems' => 1], ['type' => 'array']],
        'oneOf' => [['type' => null]],
    ]]];

    $result = merge_with_warnings($metadata, $patch);

    expect($result->metadata['attributes']['list'])->toBe([
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => ['label' => ['type' => 'string', 'default' => 'x']],
            'additionalProperties' => ['type' => 'string'],
            'patternProperties' => ['^x-' => []],
        ],
        'anyOf' => [['minItems' => 1], ['type' => 'array']],
        'oneOf' => [[]],
    ]);

    // Each warning says what happened to its schema: it keeps the type of the block, or it is left with none.
    $said = [];

    foreach ($result->warnings as $warning) {
        preg_match('~^The "type": null of "([^"]+)"~', $warning, $match);
        $said[$match[1] ?? $warning] = str_contains($warning, 'the schema keeps its type') ? 'keeps' : (str_contains($warning, 'has no type to keep') && str_contains($warning, 'Give it a type') ? 'none' : $warning);
    }

    expect($said)->toBe([
        'list.items' => 'keeps',
        'list.items.additionalProperties' => 'keeps',
        'list.items.properties.label' => 'keeps',
        'list.items.patternProperties.^x-' => 'none', // a new entry: no schema of the block to keep a type from
        'list.anyOf.0' => 'none', // a list, replaced as a whole
        'list.oneOf.0' => 'none',
    ]);
});

it('refuses a type null inside a new attribute, and keeps the attribute', function (): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['tags' => ['type' => 'array', 'items' => ['type' => null]]]]);

    expect($result->metadata['attributes']['tags'])->toBe(['type' => 'array', 'items' => []])
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"tags.items"', 'has no type to keep', 'Give it a type')->not->toContain('keeps its type');
});

it('merges a type WordPress does not know as it is: only null is refused', function (mixed $type, mixed $expected): void {
    $result = merge_with_warnings(card_metadata(), ['attributes' => ['color' => ['type' => $type]]]);

    expect($result->metadata['attributes']['color']['type'])->toBe($expected)
        ->and($result->warnings)->toBe([]);
})->with([
    'an unknown name' => ['strng', 'strng'],
    'an empty list' => [[], []],
]);
