<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalMetadataFiles;

function metadata_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/metadata'.($path === '' ? '' : '/'.$path);
}

/**
 * The overrides of the fixtures: a child and a parent theme, two registered directories, the real files of the disk.
 * The child theme is left out unless asked, so that a test sees the merge without its warning.
 */
function metadata_overrides(bool $child = false, bool $broken = false): MetadataOverrides
{
    $themes = new readonly class($child) implements ThemeDirectories
    {
        public function __construct(private bool $child) {}

        public function stylesheet(): string
        {
            return metadata_fixture($this->child ? 'child' : 'parent');
        }

        public function template(): string
        {
            return metadata_fixture('parent');
        }
    };

    $files = new class implements Files
    {
        public function exists(string $path): bool
        {
            return is_file($path);
        }
    };

    $hooks = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };

    $resolver = (new OverrideResolver($themes, $files, $hooks, new ViewRendererRegistry))
        ->addDirectory(metadata_fixture('plugin'), priority: 5);

    if ($broken) {
        $resolver->addDirectory(metadata_fixture('broken'), priority: 1);
    }

    return new MetadataOverrides($resolver, new LocalMetadataFiles);
}

/**
 * @return array<array-key, mixed>
 */
function merge_card_fixture(): array
{
    $file = metadata_fixture('blocks/merge-card/block.json');
    $metadata = json_decode((string) file_get_contents($file), true);

    return [...(is_array($metadata) ? $metadata : []), 'file' => $file];
}

it('merges every block.json of the chain, the least specific first (rule 5)', function (): void {
    $merged = metadata_overrides()->merge(merge_card_fixture());

    expect($merged->metadata['attributes'])->toBe([
        'color' => ['type' => 'string', 'default' => 'rouge'], // the parent theme beats the plugin directory
        'title' => ['type' => 'string', 'default' => ''],
    ])
        ->and($merged->metadata['title'])->toBe('Plugin card') // only the plugin directory changes it
        ->and($merged->metadata['keywords'])->toBe(['fiche'])
        ->and($merged->metadata['supports'])->toBe(['align' => ['wide', 'full'], 'html' => false, 'spacing' => ['padding' => true]])
        ->and($merged->warnings)->toBe([]);
});

it('merges the active theme last of the files, and reports the keys it cannot change', function (): void {
    $merged = metadata_overrides(child: true)->merge(merge_card_fixture());

    expect($merged->metadata['name'])->toBe('hexablock/merge-card')
        ->and($merged->metadata['supports']['align'])->toBe(['wide'])
        ->and(array_column($merged->metadata['variations'], 'name'))->toBe(['horizontal'])
        ->and($merged->warnings)->toHaveCount(1)
        ->and($merged->warnings[0])->toContain('"name"', 'child/hexablock/merge-card/block.json');
});

it('applies the extensions by code after every file', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->defaults(['color' => 'noir']);
    $overrides->extend('hexablock/other')->defaults(['color' => 'blanc']);

    expect($overrides->merge(merge_card_fixture())->metadata['attributes']['color']['default'])->toBe('noir');
});

it('returns the same extension for the same block, so calls add up', function (): void {
    $overrides = metadata_overrides();

    expect($overrides->extend('hexablock/merge-card'))->toBe($overrides->extend('hexablock/merge-card'));
});

it('skips a block.json it cannot read, with a warning', function (): void {
    $merged = metadata_overrides(broken: true)->merge(merge_card_fixture());

    expect($merged->metadata['attributes']['color']['default'])->toBe('rouge')
        ->and($merged->warnings)->toHaveCount(1)
        ->and($merged->warnings[0])->toContain('broken/merge-card/block.json');
});

it('applies only the extensions by code to a block with no file', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->supports(['html' => true]);
    $metadata = merge_card_fixture();
    unset($metadata['file']);

    $merged = $overrides->merge($metadata);

    expect($merged->metadata['supports'])->toBe(['align' => ['wide', 'full'], 'html' => true])
        ->and($merged->metadata['keywords'])->toBe(['carte', 'card']);
});

it('leaves metadata without a valid block name as it is', function (array $metadata): void {
    expect(metadata_overrides()->merge($metadata)->metadata)->toBe($metadata);
})->with([
    'no name' => [['title' => 'x']],
    'not a block name' => [['name' => 'Card', 'file' => '/blocks/card/block.json']],
]);

it('refuses to extend something that is not a block name', function (): void {
    metadata_overrides()->extend('card');
})->throws(InvalidOverridableBlockException::class);
