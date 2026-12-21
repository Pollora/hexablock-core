<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Override\InMemoryOverrideCache;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\OverrideCache;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideDirectoryException;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

/**
 * A filesystem made of the given paths, which counts the lookups.
 */
final class FakeFiles implements Files
{
    public int $lookups = 0;

    /** @param list<string> $paths */
    public function __construct(public array $paths = []) {}

    public function exists(string $path): bool
    {
        $this->lookups++;

        return in_array($path, $this->paths, true);
    }
}

/**
 * Filters as plain callbacks, by hook name.
 */
final class FakeHooks implements Hooks
{
    /** @var array<string, list<Closure>> */
    public array $callbacks = [];

    public function add(string $name, Closure $callback): self
    {
        $this->callbacks[$name][] = $callback;

        return $this;
    }

    public function filter(string $name, mixed $value, mixed ...$arguments): mixed
    {
        foreach ($this->callbacks[$name] ?? [] as $callback) {
            $value = $callback($value, ...$arguments);
        }

        return $value;
    }
}

function theme_directories(string $stylesheet, string $template): ThemeDirectories
{
    return new readonly class($stylesheet, $template) implements ThemeDirectories
    {
        public function __construct(private string $stylesheet, private string $template) {}

        public function stylesheet(): string
        {
            return $this->stylesheet;
        }

        public function template(): string
        {
            return $this->template;
        }
    };
}

function renderers(string ...$extensions): ViewRendererRegistry
{
    $engine = new class implements ViewRenderer
    {
        public function render(string $path, ViewContext $context): string
        {
            return '';
        }
    };

    return new ViewRendererRegistry(array_fill_keys($extensions === [] ? ['php'] : $extensions, $engine));
}

/**
 * @param  list<string>  $paths
 */
function resolver(
    array $paths,
    ?FakeHooks $hooks = null,
    ?ViewRendererRegistry $renderers = null,
    ?OverrideCache $cache = null,
    string $stylesheet = '/child',
    string $template = '/parent',
    ?FakeFiles &$files = null,
): OverrideResolver {
    $files = new FakeFiles($paths);

    return new OverrideResolver(
        theme_directories($stylesheet, $template),
        $files,
        $hooks ?? new FakeHooks,
        $renderers ?? renderers(),
        $cache ?? new InMemoryOverrideCache,
    );
}

function card(): OverridableBlock
{
    return new OverridableBlock('hexablock/card', '/plugins/hexablock/blocks/card');
}

const CARD_DEFAULTS = [
    '/plugins/hexablock/blocks/card/render.php',
    '/plugins/hexablock/blocks/card/style.css',
    '/plugins/hexablock/blocks/card/editor.css',
    '/plugins/hexablock/blocks/card/view.js',
    '/plugins/hexablock/blocks/card/block.json',
];

it('uses the files of the block when nothing overrides them', function (OverrideLayer $layer, string $file): void {
    $resolved = resolver(CARD_DEFAULTS)->resolve(card(), $layer);

    expect($resolved?->path)->toBe('/plugins/hexablock/blocks/card/'.$file)
        ->and($resolved?->source)->toBe(OverrideSource::Block)
        ->and($resolved?->layer)->toBe($layer);
})->with([
    [OverrideLayer::View, 'render.php'],
    [OverrideLayer::Style, 'style.css'],
    [OverrideLayer::EditorStyle, 'editor.css'],
    [OverrideLayer::Script, 'view.js'],
    [OverrideLayer::Metadata, 'block.json'],
]);

it('tries the child theme, the parent theme, the registered directories, then the block', function (): void {
    expect(array_map(
        static fn ($location): array => [$location->source, $location->directory],
        resolver([])->addDirectory('/plugins/acme/overrides/')->locations(card()),
    ))->toBe([
        [OverrideSource::ChildTheme, '/child/hexablock/card'],
        [OverrideSource::ParentTheme, '/parent/hexablock/card'],
        [OverrideSource::Directory, '/plugins/acme/overrides/card'],
        [OverrideSource::Block, '/plugins/hexablock/blocks/card'],
    ]);
});

it('lets the child theme win over the parent theme', function (): void {
    $resolved = resolver([...CARD_DEFAULTS, '/parent/hexablock/card/render.php', '/child/hexablock/card/render.php'])
        ->resolve(card(), OverrideLayer::View);

    expect($resolved?->path)->toBe('/child/hexablock/card/render.php')
        ->and($resolved?->source)->toBe(OverrideSource::ChildTheme);
});

it('falls back to the parent theme when the child theme does not override the layer', function (): void {
    $resolved = resolver([...CARD_DEFAULTS, '/parent/hexablock/card/render.php'])->resolve(card(), OverrideLayer::View);

    expect($resolved?->path)->toBe('/parent/hexablock/card/render.php')
        ->and($resolved?->source)->toBe(OverrideSource::ParentTheme);
});

it('looks in the active theme once when it has no parent', function (): void {
    $locations = resolver([], stylesheet: '/theme', template: '/theme/')->locations(card());

    expect(array_map(static fn ($location): OverrideSource => $location->source, $locations))
        ->toBe([OverrideSource::ChildTheme, OverrideSource::Block]);
});

it('resolves each layer on its own', function (): void {
    $resolver = resolver([
        ...CARD_DEFAULTS,
        '/child/hexablock/card/render.php',
        '/parent/hexablock/card/style.css',
        '/plugins/acme/overrides/card/view.js',
    ])->addDirectory('/plugins/acme/overrides');

    expect($resolver->resolve(card(), OverrideLayer::View)?->source)->toBe(OverrideSource::ChildTheme)
        ->and($resolver->resolve(card(), OverrideLayer::Style)?->source)->toBe(OverrideSource::ParentTheme)
        ->and($resolver->resolve(card(), OverrideLayer::Script)?->source)->toBe(OverrideSource::Directory)
        ->and($resolver->resolve(card(), OverrideLayer::EditorStyle)?->source)->toBe(OverrideSource::Block);
});

it('tries registered directories by priority, highest first, then in the order they were added', function (): void {
    $resolver = resolver([
        ...CARD_DEFAULTS,
        '/low/card/view.js',
        '/first/card/view.js',
        '/second/card/view.js',
        '/high/card/view.js',
    ])
        ->addDirectory('/low', 5)
        ->addDirectory('/first')
        ->addDirectory('/second')
        ->addDirectory('/high', 20);

    expect(array_map(static fn ($file): string => $file->path, $resolver->candidates(card(), OverrideLayer::Script)))->toBe([
        '/high/card/view.js',
        '/first/card/view.js',
        '/second/card/view.js',
        '/low/card/view.js',
        '/plugins/hexablock/blocks/card/view.js',
    ]);
});

it('lets the themes win over the registered directories', function (): void {
    $resolved = resolver([...CARD_DEFAULTS, '/parent/hexablock/card/style.css', '/plugins/acme/overrides/card/style.css'])
        ->addDirectory('/plugins/acme/overrides', 1000)
        ->resolve(card(), OverrideLayer::Style);

    expect($resolved?->source)->toBe(OverrideSource::ParentTheme);
});

it('lists every file of the chain, the winner first, for metadata to merge', function (): void {
    $candidates = resolver([...CARD_DEFAULTS, '/child/hexablock/card/block.json', '/plugins/acme/overrides/card/block.json'])
        ->addDirectory('/plugins/acme/overrides')
        ->candidates(card(), OverrideLayer::Metadata);

    expect(array_map(static fn ($file): OverrideSource => $file->source, $candidates))
        ->toBe([OverrideSource::ChildTheme, OverrideSource::Directory, OverrideSource::Block]);
});

it('looks for a view of every registered engine, the longest extension first, a directory at a time', function (): void {
    $renderers = renderers('php', 'blade.php');
    $block = new OverridableBlock('hexablock/quote', '/blocks/quote');

    expect(resolver(['/blocks/quote/render.php', '/blocks/quote/render.blade.php'], renderers: $renderers)->resolve($block, OverrideLayer::View)?->path)
        ->toBe('/blocks/quote/render.blade.php')
        ->and(resolver(['/blocks/quote/render.blade.php', '/child/hexablock/quote/render.php'], renderers: $renderers)->resolve($block, OverrideLayer::View)?->path)
        ->toBe('/child/hexablock/quote/render.php');
});

it('returns null when no directory of the chain holds the layer', function (): void {
    expect(resolver([])->resolve(card(), OverrideLayer::Script))->toBeNull();
});

it('keeps the namespace of a block that is not a HexaBlock block in its override directory', function (): void {
    $block = new OverridableBlock('acme/card', '/plugins/acme/blocks/card');

    expect(resolver(['/child/hexablock/acme/card/render.php', '/child/hexablock/card/render.php'])->resolve($block, OverrideLayer::View)?->path)
        ->toBe('/child/hexablock/acme/card/render.php');
});

it('reads the override folder of a theme from its configuration', function (): void {
    $resolver = new OverrideResolver(theme_directories('/child', '/child'), new FakeFiles(['/child/blocks/card/render.php']), new FakeHooks, renderers(), themeDirectory: 'blocks');

    expect($resolver->resolve(card(), OverrideLayer::View)?->path)->toBe('/child/blocks/card/render.php');
});

it('refuses an override folder that is not a single folder name', function (string $name): void {
    expect(fn (): OverrideResolver => new OverrideResolver(theme_directories('/t', '/t'), new FakeFiles, new FakeHooks, renderers(), themeDirectory: $name))
        ->toThrow(InvalidOverrideDirectoryException::class);
})->with(['', 'over/rides', '..', "hexablock\n"]);

it('refuses an empty registered directory', function (): void {
    expect(fn (): OverrideResolver => resolver([])->addDirectory(' / '))->toThrow(InvalidOverrideDirectoryException::class);
});

it('lets a filter replace the file of a layer, with the block name and the files of the chain', function (): void {
    $hooks = (new FakeHooks)->add('pollora/hexablock/view', function (?string $path, string $block, array $candidates): string {
        expect($path)->toBe('/child/hexablock/card/render.php')
            ->and($block)->toBe('hexablock/card')
            ->and($candidates)->toBe(['/child/hexablock/card/render.php', '/plugins/hexablock/blocks/card/render.php']);

        return '/somewhere/else.php';
    });

    $resolved = resolver([...CARD_DEFAULTS, '/child/hexablock/card/render.php'], $hooks)->resolve(card(), OverrideLayer::View);

    expect($resolved?->path)->toBe('/somewhere/else.php')
        ->and($resolved?->source)->toBe(OverrideSource::Filter);
});

it('fires one filter per layer', function (OverrideLayer $layer, string $filter): void {
    $hooks = (new FakeHooks)->add($filter, fn (): string => '/filtered');

    expect(resolver(CARD_DEFAULTS, $hooks)->resolve(card(), $layer)?->path)->toBe('/filtered');
})->with([
    [OverrideLayer::View, 'pollora/hexablock/view'],
    [OverrideLayer::Style, 'pollora/hexablock/style'],
    [OverrideLayer::EditorStyle, 'pollora/hexablock/editor_style'],
    [OverrideLayer::Script, 'pollora/hexablock/script'],
    [OverrideLayer::Metadata, 'pollora/hexablock/metadata'],
]);

it('lets a filter drop a layer', function (mixed $nothing): void {
    $hooks = (new FakeHooks)->add('pollora/hexablock/style', fn (): mixed => $nothing);

    expect(resolver(CARD_DEFAULTS, $hooks)->resolve(card(), OverrideLayer::Style))->toBeNull();
})->with([null, false, '']);

it('keeps the source of the file when a filter returns it unchanged', function (): void {
    $hooks = (new FakeHooks)->add('pollora/hexablock/view', fn (?string $path): ?string => $path);

    expect(resolver(CARD_DEFAULTS, $hooks)->resolve(card(), OverrideLayer::View)?->source)->toBe(OverrideSource::Block);
});

it('refuses a filter result that is not a path', function (): void {
    $hooks = (new FakeHooks)->add('pollora/hexablock/view', fn (): array => ['/a.php']);

    expect(fn () => resolver(CARD_DEFAULTS, $hooks)->resolve(card(), OverrideLayer::View))
        ->toThrow(InvalidOverrideFilterResultException::class, 'pollora/hexablock/view');
});

it('looks a layer up once per request', function (): void {
    $resolver = resolver([...CARD_DEFAULTS, '/child/hexablock/card/render.php'], files: $files);

    $resolver->resolve(card(), OverrideLayer::View);
    $lookups = $files->lookups;
    $resolver->resolve(card(), OverrideLayer::View);
    $resolver->candidates(card(), OverrideLayer::View);

    expect($lookups)->toBeGreaterThan(0)
        ->and($files->lookups)->toBe($lookups);
});

it('runs the filter on every call, so a callback added later is heard', function (): void {
    $hooks = new FakeHooks;
    $resolver = resolver(CARD_DEFAULTS, $hooks);

    $resolver->resolve(card(), OverrideLayer::View);
    $hooks->add('pollora/hexablock/view', fn (): string => '/late.php');

    expect($resolver->resolve(card(), OverrideLayer::View)?->path)->toBe('/late.php');
});

it('reads a warm cache without touching the filesystem, as with a persistent object cache', function (): void {
    $cache = new InMemoryOverrideCache;
    resolver([...CARD_DEFAULTS, '/child/hexablock/card/render.php'], cache: $cache)->resolve(card(), OverrideLayer::View);

    // Another request: a new resolver, the same cache, and a filesystem where the override is gone.
    $resolved = resolver(CARD_DEFAULTS, cache: $cache, files: $files)->resolve(card(), OverrideLayer::View);

    expect($files->lookups)->toBe(0)
        ->and($resolved?->path)->toBe('/child/hexablock/card/render.php')
        ->and($resolved?->source)->toBe(OverrideSource::ChildTheme);
});

it('stores nothing but strings in the cache', function (): void {
    $cache = new InMemoryOverrideCache;
    resolver([...CARD_DEFAULTS, '/child/hexablock/card/render.php'], cache: $cache)->resolve(card(), OverrideLayer::View);

    $entries = (fn (): array => $this->entries)->call($cache);

    expect($entries)->toHaveCount(1)
        ->and(unserialize(serialize($entries), ['allowed_classes' => false]))->toBe($entries)
        ->and(array_values($entries)[0])->toBe([
            ['path' => '/child/hexablock/card/render.php', 'source' => 'child-theme'],
            ['path' => '/plugins/hexablock/blocks/card/render.php', 'source' => 'block'],
        ]);
});

it('never reads an entry cached for another chain', function (Closure $change): void {
    $cache = new InMemoryOverrideCache;
    resolver([...CARD_DEFAULTS, '/child/hexablock/card/render.php'], cache: $cache)->resolve(card(), OverrideLayer::View);

    $resolver = $change($cache);

    expect($resolver->resolve(card(), OverrideLayer::View)?->path)->not->toBe('/child/hexablock/card/render.php');
})->with([
    'another theme' => [fn (OverrideCache $cache): OverrideResolver => resolver(CARD_DEFAULTS, cache: $cache, stylesheet: '/other')],
    'another directory' => [fn (OverrideCache $cache): OverrideResolver => resolver([...CARD_DEFAULTS, '/acme/card/render.php'], cache: $cache)->addDirectory('/acme')],
    'another engine' => [fn (OverrideCache $cache): OverrideResolver => resolver([...CARD_DEFAULTS, '/plugins/hexablock/blocks/card/render.blade.php'], renderers: renderers('blade.php', 'php'), cache: $cache)],
]);

it('sees a new directory registered after a lookup', function (): void {
    $resolver = resolver([...CARD_DEFAULTS, '/acme/card/style.css']);
    $resolver->resolve(card(), OverrideLayer::Style);

    expect($resolver->addDirectory('/acme')->resolve(card(), OverrideLayer::Style)?->path)->toBe('/acme/card/style.css');
});

it('looks the files up again once flushed', function (): void {
    $cache = new InMemoryOverrideCache;
    $resolver = resolver(CARD_DEFAULTS, cache: $cache, files: $files);
    $resolver->resolve(card(), OverrideLayer::View);
    $files->paths[] = '/child/hexablock/card/render.php';

    $resolver->flush();

    expect($resolver->resolve(card(), OverrideLayer::View)?->path)->toBe('/child/hexablock/card/render.php');
});

it('reads the folders of the theme again once told the theme changed, and keeps what it found', function (): void {
    $active = '/child';
    $themes = new class($active) implements ThemeDirectories
    {
        public function __construct(public string $stylesheet) {}

        public function stylesheet(): string
        {
            return $this->stylesheet;
        }

        public function template(): string
        {
            return $this->stylesheet;
        }
    };
    $files = new FakeFiles([...CARD_DEFAULTS, '/child/hexablock/card/style.css', '/other/hexablock/card/style.css']);
    $resolver = new OverrideResolver($themes, $files, new FakeHooks, renderers());

    expect($resolver->resolve(card(), OverrideLayer::Style)?->path)->toBe('/child/hexablock/card/style.css');

    $themes->stylesheet = '/other';

    // Read once per request: the switch is not seen until the resolver is told.
    expect($resolver->resolve(card(), OverrideLayer::Style)?->path)->toBe('/child/hexablock/card/style.css');

    $resolver->forgetThemes();

    expect($resolver->resolve(card(), OverrideLayer::Style)?->path)->toBe('/other/hexablock/card/style.css');

    // What was found for the first theme is kept, by directory: a file removed since is not seen without a flush.
    $files->paths = array_values(array_diff($files->paths, ['/child/hexablock/card/style.css']));
    $themes->stylesheet = '/child';
    $resolver->forgetThemes();

    expect($resolver->resolve(card(), OverrideLayer::Style)?->path)->toBe('/child/hexablock/card/style.css');
});
