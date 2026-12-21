<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Metadata\MetadataOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\DebugWarnings;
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
function metadata_overrides(bool $child = false, bool $broken = false, ?DebugWarnings $warnings = null): MetadataOverrides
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

    return new MetadataOverrides($resolver, new LocalMetadataFiles, warnings: $warnings);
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

it('refuses to extend something that is not a block name', function (string $name): void {
    metadata_overrides()->extend($name);
})->with(['card', 'Acme/Card', "acme/card\n", 'acme/card/extra'])->throws(InvalidOverridableBlockException::class);

it('extends every block name WordPress accepts, digits first included', function (string $name): void {
    expect(metadata_overrides()->extend($name)->block)->toBe($name);
})->with(['10up/card', 'acme/3d-model']);

/**
 * A spy of the debug warnings: what was reported, in order.
 */
function debug_warnings(): DebugWarnings
{
    return new class implements DebugWarnings
    {
        /** @var list<string> */
        public array $messages = [];

        public function warn(string $message): void
        {
            $this->messages[] = $message;
        }
    };
}

it('warns when code extends a block that is already registered, and not before', function (): void {
    $warnings = debug_warnings();
    $overrides = metadata_overrides(warnings: $warnings);

    $overrides->extend('hexablock/merge-card')->defaults(['color' => 'noir']);
    $overrides->merge(merge_card_fixture());
    $overrides->extend('hexablock/merge-card')->supports(['html' => true]);
    $overrides->extend('hexablock/other')->supports(['html' => true]);

    expect($warnings->messages)->toHaveCount(1)
        ->and($warnings->messages[0])->toContain("Blocks::extend('hexablock/merge-card')->supports()", 'already registered');
});

it('says, when WordPress registers a block extended by code without a block.json, that the extension never applies', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/raw')->defaults(['color' => 'noir'])->supports(['html' => true]);

    $warnings = $overrides->registered('hexablock/raw');

    expect($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain("Blocks::extend('hexablock/raw')->defaults()", 'never applies', 'without reading a block.json')
        ->and($warnings[1])->toContain("Blocks::extend('hexablock/raw')->supports()")
        ->and($overrides->registered('hexablock/other'))->toBe([]);
});

it('says nothing when WordPress registers a block it read the block.json of, extensions included', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->defaults(['color' => 'noir']);

    $overrides->merge(merge_card_fixture());

    expect($overrides->registered('hexablock/merge-card'))->toBe([]);
});

it('warns about the extension of a block registered under another name than the one of its block.json', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('acme/card')->defaults(['color' => 'noir']);

    // register_block_type($directory, ['name' => 'acme/card']): WordPress merged hexablock/merge-card, registers acme/card.
    $overrides->merge(merge_card_fixture());

    expect($overrides->registered('acme/card'))->toHaveCount(1);
});

it('warns about a call made after the block was registered without a block.json, and forgets it once registered from one', function (): void {
    $warnings = debug_warnings();
    $overrides = metadata_overrides(warnings: $warnings);

    $overrides->registered('hexablock/merge-card');
    $overrides->extend('hexablock/merge-card')->defaults(['color' => 'noir']);
    $overrides->merge(merge_card_fixture());
    $overrides->registered('hexablock/merge-card');
    $overrides->extend('hexablock/merge-card')->supports(['html' => true]);

    expect($warnings->messages)->toHaveCount(2)
        ->and($warnings->messages[0])->toContain('->defaults()', 'never applies')
        ->and($warnings->messages[1])->toContain('->supports()', 'already registered')->not->toContain('never applies');
});

it('keeps the blocks registered without a block.json when the overrides are taken over', function (): void {
    $warnings = debug_warnings();
    $previous = metadata_overrides();
    $previous->registered('hexablock/raw');
    $next = metadata_overrides(warnings: $warnings);

    $next->takeOver($previous);
    $next->extend('hexablock/raw')->defaults(['color' => 'noir']);

    expect($warnings->messages)->toHaveCount(1)
        ->and($warnings->messages[0])->toContain('never applies');
});

it('keeps the extensions handed out before the overrides are taken over: their calls reach the new overrides', function (): void {
    $previous = metadata_overrides();
    $card = $previous->extend('hexablock/merge-card');
    $next = metadata_overrides();

    $next->takeOver($previous);
    $card->defaults(['color' => 'noir']);

    expect($next->extend('hexablock/merge-card'))->toBe($card)
        ->and($next->merge(merge_card_fixture())->metadata['attributes']['color']['default'])->toBe('noir');
});

it('applies the variations asked by the overrides to the list a variations file returns', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->removeVariation('compact')->variations([['name' => 'wide', 'title' => 'Wide']]);
    $overrides->merge([...merge_card_fixture(), 'variations' => 'file:./variations.php']);
    $fromFile = [['name' => 'horizontal', 'title' => 'Horizontal'], ['name' => 'compact', 'title' => 'Compact']];

    expect($overrides->variations('hexablock/merge-card', $fromFile))->toBe([['name' => 'horizontal', 'title' => 'Horizontal'], ['name' => 'wide', 'title' => 'Wide']])
        ->and($overrides->variations('hexablock/other', $fromFile))->toBe($fromFile)
        ->and($overrides->variations('hexablock/merge-card', 'not a list'))->toBe('not a list');
});

it('forgets the variations kept for a file once the block is merged again with a list', function (): void {
    $overrides = metadata_overrides();
    $overrides->extend('hexablock/merge-card')->removeVariation('compact');
    $overrides->merge([...merge_card_fixture(), 'variations' => 'file:./variations.php']);
    $overrides->merge(merge_card_fixture());
    $fromFile = [['name' => 'compact', 'title' => 'Compact']];

    expect($overrides->variations('hexablock/merge-card', $fromFile))->toBe($fromFile);
});

it('takes back overrides it was taken over by, without recording a call twice or forever', function (): void {
    $first = metadata_overrides();
    $card = $first->extend('hexablock/merge-card');
    $second = metadata_overrides();

    $second->takeOver($first);
    $first->takeOver($second);
    $card->defaults(['color' => 'noir']);
    $second->extend('hexablock/merge-card')->supports(['html' => true]);

    $metadata = $first->merge(merge_card_fixture())->metadata;

    expect($metadata['attributes']['color']['default'])->toBe('noir')
        ->and($metadata['supports']['html'])->toBeTrue();
});
