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

it('replaces the entry of the file the override stands for, and keeps every other entry', function (BlockAssetField $field, mixed $value, string|array $expected): void {
    expect($field->replaceEntry($value, 'override'))->toBe($expected);
})->with([
    'a file' => [BlockAssetField::Style, 'file:./style.css', 'override'],
    'a file without ./' => [BlockAssetField::Style, 'file:style.css', 'override'],
    'a file through a needless segment' => [BlockAssetField::Style, 'file:./css/../style.css', 'override'],
    'no field' => [BlockAssetField::Style, null, 'override'],
    'an empty string' => [BlockAssetField::Style, '', 'override'],
    'an empty list' => [BlockAssetField::Style, [], 'override'],
    'a named handle' => [BlockAssetField::Style, 'wp-components', ['wp-components', 'override']],
    'a file of another name (wp-scripts)' => [BlockAssetField::Style, 'file:./style-index.css', ['file:./style-index.css', 'override']],
    'the editor file of wp-scripts' => [BlockAssetField::EditorStyle, 'file:./index.css', ['file:./index.css', 'override']],
    'the file in a sub-folder' => [BlockAssetField::ViewScriptModule, 'file:./build/view.js', 'override'],
    'a stylesheet in a sub-folder' => [BlockAssetField::Style, ['wp-components', 'file:./build/style.css'], ['wp-components', 'override']],
    'the file and the same name in another folder' => [BlockAssetField::ViewScriptModule, ['file:./view.js', 'file:./build/view.js'], ['override', 'file:./build/view.js']],
    'the handle already there' => [BlockAssetField::Style, ['override', 'acme-base'], ['override', 'acme-base']],
    'the handle alone already there' => [BlockAssetField::Style, 'override', 'override'],
    'a file of another folder' => [BlockAssetField::Style, 'file:../style.css', ['file:../style.css', 'override']],
    'a handle, then the file' => [BlockAssetField::EditorStyle, ['wp-components', 'file:./editor.css'], ['wp-components', 'override']],
    'the file, then a handle' => [BlockAssetField::EditorStyle, ['file:./editor.css', 'wp-components'], ['override', 'wp-components']],
    'handles only' => [BlockAssetField::EditorStyle, ['wp-components', 'acme-base'], ['wp-components', 'acme-base', 'override']],
    'the file among other files and handles' => [BlockAssetField::Style, ['wp-components', 'file:./extra.css', 'file:./style.css', 'acme-base'], ['wp-components', 'file:./extra.css', 'override', 'acme-base']],
    'the file twice' => [BlockAssetField::Style, ['file:./style.css', 'file:style.css'], ['override']],
    'the file of another field' => [BlockAssetField::Style, ['file:./editor.css'], ['file:./editor.css', 'override']],
    'a module ID, then the script' => [BlockAssetField::ViewScriptModule, ['@wordpress/interactivity', 'file:./view.js'], ['@wordpress/interactivity', 'override']],
    'entries that are not names stay, as WordPress skips them' => [BlockAssetField::Style, ['', 42, 'file:./style.css'], ['', 42, 'override']],
    'a list with keys' => [BlockAssetField::Style, ['a' => 'wp-components', 'b' => 'file:./style.css'], ['wp-components', 'override']],
]);

it('makes the same change once, however many times it is made', function (mixed $value): void {
    $once = BlockAssetField::Style->replaceEntry($value, 'override');

    expect(BlockAssetField::Style->replaceEntry($once, 'override'))->toBe($once);
})->with([
    'a file' => ['file:./style.css'],
    'a handle and the file' => [['wp-components', 'file:./style.css']],
    'a handle only' => ['wp-components'],
    'nothing' => [null],
]);

it('finds the file of the field among the entries of a value', function (BlockAssetField $field, mixed $value, ?string $file): void {
    expect($field->fileIn($value))->toBe($file);
})->with([
    'a classic view script' => [BlockAssetField::ViewScriptModule, 'file:./view.js', 'view.js'],
    'in a list, in a sub-folder' => [BlockAssetField::ViewScriptModule, ['wp-interactivity', 'file:./build/view.js'], 'build/view.js'],
    'a handle' => [BlockAssetField::ViewScriptModule, 'acme-view', null],
    'another file' => [BlockAssetField::ViewScriptModule, 'file:./index.js', null],
    'nothing' => [BlockAssetField::ViewScriptModule, null, null],
]);
