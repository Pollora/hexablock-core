<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Metadata\MetadataMerger;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataPatch;

/**
 * The reference block of the merge rules (README, "Merging metadata").
 *
 * @return array<string, mixed>
 */
function card_metadata(): array
{
    return [
        'apiVersion' => 3,
        'name' => 'hexablock/card',
        'title' => 'Card',
        'keywords' => ['carte', 'card'],
        'attributes' => [
            'color' => ['type' => 'string', 'default' => 'bleu'],
            'title' => ['type' => 'string', 'default' => ''],
        ],
        'supports' => ['align' => ['wide', 'full'], 'html' => false],
        'variations' => [
            ['name' => 'horizontal', 'title' => 'Horizontal', 'attributes' => ['layout' => 'row']],
            ['name' => 'compact', 'title' => 'Compact'],
        ],
        'styles' => [
            ['name' => 'default', 'label' => 'Default', 'isDefault' => true],
            ['name' => 'outline', 'label' => 'Outline'],
        ],
    ];
}

/**
 * @param  array<array-key, mixed>  ...$patches
 * @return array<array-key, mixed>
 */
function merge_card(array ...$patches): array
{
    return (new MetadataMerger)->merge(
        card_metadata(),
        ...array_map(static fn (array $values): MetadataPatch => new MetadataPatch($values, 'test'), $patches),
    )->metadata;
}
