<?php

declare(strict_types=1);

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

it('replaces variations given as a file, or by a file', function (): void {
    $merged = (new MetadataMerger)->merge(
        ['variations' => 'file:./variations.php'],
        new MetadataPatch(['variations' => [['name' => 'a']]], 'test'),
    )->metadata;

    expect($merged['variations'])->toBe([['name' => 'a']])
        ->and(merge_card(['variations' => 'file:./variations.php'])['variations'])->toBe('file:./variations.php');
});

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
