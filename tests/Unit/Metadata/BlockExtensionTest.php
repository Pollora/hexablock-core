<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Metadata\BlockExtension;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataMerger;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataPatch;

/**
 * Applies the calls of an extension to the reference card, with the merger of the files.
 *
 * @param  Closure(BlockExtension): mixed  $calls
 * @return array<array-key, mixed>
 */
function extend_card(Closure $calls, ?array &$origins = null): array
{
    $patches = [];
    $calls(new BlockExtension('hexablock/card', function (MetadataPatch $patch) use (&$patches): void {
        $patches[] = $patch;
    }));
    $origins = array_map(static fn (MetadataPatch $patch): string => $patch->origin, $patches);

    return (new MetadataMerger)->merge(card_metadata(), ...$patches)->metadata;
}

it('sets attribute defaults, and removes one with null', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->defaults(['color' => 'rouge', 'title' => null]));

    expect($merged['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'rouge'],
        'title' => ['type' => 'string'],
    ]);
});

it('merges supports, a list replacing the list', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->supports(['align' => ['wide'], 'html' => null, 'anchor' => true]));

    expect($merged['supports'])->toBe(['align' => ['wide'], 'anchor' => true]);
});

it('adds an attribute and merges into an existing one', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->attributes([
        'badge' => ['type' => 'string', 'default' => 'new'],
        'color' => ['enum' => ['bleu', 'rouge']],
    ]));

    expect($merged['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'bleu', 'enum' => ['bleu', 'rouge']],
        'title' => ['type' => 'string', 'default' => ''],
        'badge' => ['type' => 'string', 'default' => 'new'],
    ]);
});

it('merges variations by name', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->variations([
        ['name' => 'compact', 'isDefault' => true],
        ['name' => 'wide', 'title' => 'Wide'],
    ]));

    expect($merged['variations'])->toBe([
        card_metadata()['variations'][0],
        ['name' => 'compact', 'title' => 'Compact', 'isDefault' => true],
        ['name' => 'wide', 'title' => 'Wide'],
    ]);
});

it('merges styles by name', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->styles([['name' => 'outline', 'label' => 'Bordered'], ['name' => 'plain', 'label' => 'Plain']]));

    expect($merged['styles'])->toBe([
        card_metadata()['styles'][0],
        ['name' => 'outline', 'label' => 'Bordered'],
        ['name' => 'plain', 'label' => 'Plain'],
    ]);
});

it('removes a variation', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->removeVariation('horizontal'));

    expect(array_column($merged['variations'], 'name'))->toBe(['compact']);
});

it('removes a style', function (): void {
    $merged = extend_card(fn (BlockExtension $card) => $card->removeStyle('outline'));

    expect(array_column($merged['styles'], 'name'))->toBe(['default']);
});

it('records one patch per call, in order, named after the call', function (): void {
    extend_card(fn (BlockExtension $card) => $card->defaults(['color' => 'vert'])->defaults(['color' => 'rouge']), $origins);

    expect($origins)->toBe([
        "Blocks::extend('hexablock/card')->defaults()",
        "Blocks::extend('hexablock/card')->defaults()",
    ])->and(extend_card(fn (BlockExtension $card) => $card->defaults(['color' => 'vert'])->defaults(['color' => 'rouge']))['attributes']['color']['default'])->toBe('rouge');
});

it('sets an object default as a whole, and empties it with an empty one', function (): void {
    $patches = [];
    $card = new BlockExtension('hexablock/card', function (MetadataPatch $patch) use (&$patches): void {
        $patches[] = $patch;
    });
    $metadata = ['name' => 'hexablock/card', 'attributes' => ['style' => ['type' => 'object', 'default' => ['color' => 'bleu', 'size' => 'm']]]];

    $card->defaults(['style' => ['color' => 'rouge']]);
    $replaced = (new MetadataMerger)->merge($metadata, ...$patches)->metadata;
    $card->defaults(['style' => []]);
    $emptied = (new MetadataMerger)->merge($metadata, ...$patches)->metadata;

    expect($replaced['attributes']['style']['default'])->toBe(['color' => 'rouge'])
        ->and($emptied['attributes']['style']['default'])->toBe([]);
});

it('refuses a default for an attribute the block does not have, with a warning', function (): void {
    $patches = [];
    (new BlockExtension('hexablock/card', function (MetadataPatch $patch) use (&$patches): void {
        $patches[] = $patch;
    }))->defaults(['typo' => 'x', 'color' => 'rouge']);

    $result = (new MetadataMerger)->merge(card_metadata(), ...$patches);

    expect($result->metadata['attributes'])->not->toHaveKey('typo')
        ->and($result->metadata['attributes']['color']['default'])->toBe('rouge')
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('"typo"', "Blocks::extend('hexablock/card')->defaults()");
});
