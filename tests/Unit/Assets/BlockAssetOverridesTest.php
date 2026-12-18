<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetOverride;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;

/**
 * The overrides of a block whose theme holds the given files, with the given filters.
 *
 * @param  list<string>  $files
 * @param  array<string, Closure>  $filters
 */
function asset_overrides(array $files, array $filters = []): BlockAssetOverrides
{
    $themes = new class implements ThemeDirectories
    {
        public function stylesheet(): string
        {
            return '/theme';
        }

        public function template(): string
        {
            return '/theme';
        }
    };

    $disk = new readonly class($files) implements Files
    {
        /** @param list<string> $files */
        public function __construct(private array $files) {}

        public function exists(string $path): bool
        {
            return in_array($path, $this->files, true);
        }
    };

    $hooks = new readonly class($filters) implements Hooks
    {
        /** @param array<string, Closure> $filters */
        public function __construct(private array $filters) {}

        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return isset($this->filters[$name]) ? ($this->filters[$name])($value) : $value;
        }
    };

    return new BlockAssetOverrides(new OverrideResolver($themes, $disk, $hooks, new ViewRendererRegistry([])));
}

/**
 * @param  list<BlockAssetOverride>  $overrides
 * @return array<string, array{string, string}>
 */
function overridden(array $overrides): array
{
    $found = [];

    foreach ($overrides as $override) {
        $found[$override->field->value] = [$override->file->path, $override->file->source->value];
    }

    return $found;
}

const ASSET_CARD = ['name' => 'hexablock/card', 'file' => '/plugins/hexablock/card/block.json'];

const ASSET_CARD_FILES = ['/plugins/hexablock/card/style.css', '/plugins/hexablock/card/editor.css', '/plugins/hexablock/card/view.js'];

it('leaves the files of the block to WordPress when nothing overrides them', function (): void {
    expect(asset_overrides(ASSET_CARD_FILES)->find(ASSET_CARD))->toBe([]);
});

it('finds the file of the theme that replaces each field', function (): void {
    $overrides = asset_overrides([...ASSET_CARD_FILES, '/theme/hexablock/card/style.css', '/theme/hexablock/card/view.js'])->find(ASSET_CARD);

    expect(overridden($overrides))->toBe([
        'style' => ['/theme/hexablock/card/style.css', 'child-theme'],
        'viewScriptModule' => ['/theme/hexablock/card/view.js', 'child-theme'],
    ])->and($overrides[0]->block)->toBe('hexablock/card');
});

it('overrides a field the block has no file for', function (): void {
    expect(overridden(asset_overrides(['/theme/hexablock/card/editor.css'])->find(ASSET_CARD)))
        ->toBe(['editorStyle' => ['/theme/hexablock/card/editor.css', 'child-theme']]);
});

it('takes the file a callback of the layer filter gives', function (): void {
    $overrides = asset_overrides(ASSET_CARD_FILES, ['pollora/hexablock/style' => fn (): string => '/cdn/card.css'])->find(ASSET_CARD);

    expect(overridden($overrides))->toBe(['style' => ['/cdn/card.css', OverrideSource::Filter->value]])
        ->and($overrides[0]->field)->toBe(BlockAssetField::Style);
});

it('keeps the file of the block when a callback of the layer filter removes the override', function (): void {
    $overrides = asset_overrides([...ASSET_CARD_FILES, '/theme/hexablock/card/style.css'], ['pollora/hexablock/style' => fn (): null => null]);

    expect($overrides->find(ASSET_CARD))->toBe([]);
});

it('leaves alone a block it cannot place', function (array $metadata): void {
    expect(asset_overrides(['/theme/hexablock/card/style.css', '/theme/core/paragraph/style.css'])->find($metadata))->toBe([]);
})->with([
    'no name' => [['file' => '/plugins/hexablock/card/block.json']],
    'no file' => [['name' => 'hexablock/card']],
    'a file of null' => [['name' => 'hexablock/card', 'file' => null]],
    'an invalid name' => [['name' => 'Card', 'file' => '/plugins/hexablock/card/block.json']],
    'a block of WordPress' => [['name' => 'core/paragraph', 'file' => '/wp-includes/blocks/paragraph/block.json']],
]);
