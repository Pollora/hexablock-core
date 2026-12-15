<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;

it('reads each field from the layer of its file', function (BlockAssetField $field, OverrideLayer $layer): void {
    expect($field->layer())->toBe($layer);
})->with([
    'style.css' => [BlockAssetField::Style, OverrideLayer::Style],
    'editor.css' => [BlockAssetField::EditorStyle, OverrideLayer::EditorStyle],
    'view.js' => [BlockAssetField::ViewScriptModule, OverrideLayer::Script],
]);

it('replaces the files of the block by the handle of the override and keeps the other handles', function (mixed $value, string|array $expected): void {
    expect(BlockAssetField::Style->replaceFiles($value, 'hexablock-card-style'))->toBe($expected);
})->with([
    'one file' => ['file:./style.css', 'hexablock-card-style'],
    'no field' => [null, 'hexablock-card-style'],
    'an empty field' => [[], 'hexablock-card-style'],
    'a handle only' => ['wp-components', ['wp-components', 'hexablock-card-style']],
    'files and handles' => [['wp-components', 'file:./style.css', 'file:./extra.css', 'acme-base'], ['wp-components', 'hexablock-card-style', 'acme-base']],
    'handles only' => [['wp-components'], ['wp-components', 'hexablock-card-style']],
    'entries that are not names' => [['', 42, 'file:./style.css'], ['hexablock-card-style']],
]);
