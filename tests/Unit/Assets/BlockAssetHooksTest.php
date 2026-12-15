<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\Asset\Asset;
use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Contracts\WordPressRuntime;
use Pollora\HexaBlock\Core\Domain\WordPressVersion;
use Pollora\HexaBlock\Core\Infrastructure\Assets\BlockAssetHooksFactory;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockAssetHooks;

function assets_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/assets'.($path === '' ? '' : '/'.$path);
}

/**
 * The hooks of a site whose theme is tests/Fixtures/assets/theme, where every file gets the URL `served` gives it.
 *
 * @param  Closure(string): ?AssetUrl  $served
 */
function block_asset_hooks(Closure $served, string $version = '7.0', ?Hooks $resolverHooks = null, ?Hooks $urlHooks = null): BlockAssetHooks
{
    $passThrough = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };

    $themes = new class implements ThemeDirectories
    {
        public function stylesheet(): string
        {
            return assets_fixture('theme');
        }

        public function template(): string
        {
            return assets_fixture('theme');
        }
    };

    $source = new readonly class($served) implements AssetUrls
    {
        public function __construct(private Closure $served) {}

        public function url(string $path): ?AssetUrl
        {
            return ($this->served)($path);
        }
    };

    $runtime = new readonly class($version) implements WordPressRuntime
    {
        public function __construct(private string $version) {}

        public function version(): WordPressVersion
        {
            return WordPressVersion::fromString($this->version);
        }
    };

    return new BlockAssetHooks(
        new BlockAssetOverrides(new OverrideResolver($themes, new LocalFiles, $resolverHooks ?? $passThrough, new ViewRendererRegistry([]))),
        new AssetUrlChain([$source], $urlHooks ?? $passThrough),
        $runtime,
    );
}

/**
 * @return array<string, mixed>
 */
function asset_card_metadata(array $extra = []): array
{
    return [
        'apiVersion' => 3,
        'name' => 'hexablock/asset-card',
        'file' => assets_fixture('plugin/blocks/asset-card/block.json'),
        'style' => 'file:./style.css',
        'editorStyle' => ['wp-components', 'file:./editor.css'],
        'viewScriptModule' => 'file:./view.js',
        ...$extra,
    ];
}

function served_from_theme(string $path): AssetUrl
{
    return new AssetUrl('https://example.test/theme/'.basename($path), '111', $path, ['wp-dom-ready']);
}

/**
 * Stubs the asset functions of WordPress a test does not expect: Brain Monkey keeps the first definition of a function.
 */
function stub_asset_functions(string ...$expected): void
{
    $stubs = [
        'generate_block_asset_handle' => static fn (string $block, string $field): string => str_replace('/', '-', $block).'-'.strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $field)),
        'wp_style_is' => static fn (): bool => false,
        'is_rtl' => static fn (): bool => false,
        'wp_register_style' => static fn (): bool => true,
        'wp_style_add_data' => static fn (): bool => true,
        'wp_deregister_script_module' => static fn (): null => null,
        'wp_register_script_module' => static fn (): null => null,
    ];

    foreach ($stubs as $function => $stub) {
        if (! in_array($function, $expected, true)) {
            Functions\when($function)->alias($stub);
        }
    }
}

it('hooks into WordPress after the metadata merge, and out again', function (): void {
    stub_asset_functions();
    $hooks = block_asset_hooks(served_from_theme(...));

    $hooks->register();

    expect(has_filter('block_type_metadata', [$hooks, 'filter']))->toBe(BlockAssetHooks::PRIORITY)
        ->and(has_filter('render_block', [$hooks, 'enqueueScripts']))->toBe(10);

    $hooks->unregister();

    expect(has_filter('block_type_metadata', [$hooks, 'filter']))->toBeFalse()
        ->and(has_filter('render_block', [$hooks, 'enqueueScripts']))->toBeFalse();
});

it('makes the fields of block.json name the handles of the overrides, and keeps the others', function (): void {
    stub_asset_functions('wp_register_style', 'wp_style_add_data');
    Functions\expect('wp_register_style')->once()->with('hexablock-asset-card-style', 'https://example.test/theme/style.css', [], '111')->andReturn(true);
    Functions\expect('wp_style_add_data')->once()->with('hexablock-asset-card-style', 'path', assets_fixture('theme/hexablock/asset-card/style.css'));

    $metadata = block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());

    expect($metadata)->toBe(asset_card_metadata([
        'style' => 'hexablock-asset-card-style',
        'viewScriptModule' => 'hexablock-asset-card-view-script-module',
    ]));
});

it('registers the view script with the dependencies and version of its view.asset.php', function (): void {
    stub_asset_functions('wp_deregister_script_module', 'wp_register_script_module', 'wp_register_style');
    Functions\when('wp_register_style')->justReturn(true);
    Functions\expect('wp_deregister_script_module')->once()->with('hexablock-asset-card-view-script-module');
    Functions\expect('wp_register_script_module')->once()->with(
        'hexablock-asset-card-view-script-module',
        'https://example.test/theme/view.js',
        ['@wordpress/interactivity', ['id' => '@wordpress/a11y', 'import' => 'dynamic']],
        'abc123',
        [],
    );

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('loads the view script of an interactive block late, and marks it for client navigation', function (string $version, int $marked): void {
    stub_asset_functions('wp_interactivity', 'wp_register_script_module', 'wp_register_style');
    Functions\when('wp_register_style')->justReturn(true);
    Functions\expect('wp_register_script_module')->once()->with(Mockery::any(), Mockery::any(), Mockery::any(), Mockery::any(), ['fetchpriority' => 'low', 'in_footer' => true]);
    $interactivity = Mockery::mock();
    $interactivity->shouldReceive('add_client_navigation_support_to_script_module')->times($marked)->with('hexablock-asset-card-view-script-module');
    Functions\when('wp_interactivity')->justReturn($interactivity);

    block_asset_hooks(served_from_theme(...), $version)->filter(asset_card_metadata(['supports' => ['interactivity' => true]]));
})->with([
    'WordPress 6.9' => ['6.9', 1],
    'WordPress 6.8, which does not mark modules' => ['6.8', 0],
]);

it('replaces a stylesheet registered under the same handle', function (): void {
    stub_asset_functions('wp_deregister_style', 'wp_register_style', 'wp_style_is');
    Functions\when('wp_style_is')->justReturn(true);
    Functions\expect('wp_deregister_style')->once()->with('hexablock-asset-card-style');
    Functions\expect('wp_register_style')->once()->andReturn(true);

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('uses the -rtl.css sibling of the override on a right-to-left site', function (): void {
    stub_asset_functions('is_rtl', 'wp_register_style', 'wp_style_add_data');
    Functions\when('is_rtl')->justReturn(true);
    Functions\when('wp_register_style')->justReturn(true);
    Functions\expect('wp_style_add_data')->once()->with('hexablock-asset-card-style', 'path', Mockery::any())->ordered();
    Functions\expect('wp_style_add_data')->once()->with('hexablock-asset-card-style', 'rtl', 'replace')->ordered();
    Functions\expect('wp_style_add_data')->once()->with('hexablock-asset-card-style', 'suffix', '')->ordered();
    Functions\expect('wp_style_add_data')->once()->with('hexablock-asset-card-style', 'path', assets_fixture('theme/hexablock/asset-card/style-rtl.css'))->ordered();

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('registers a file served from elsewhere without a path, and keeps the field when WordPress refuses it', function (): void {
    stub_asset_functions('wp_register_style', 'wp_style_add_data');
    Functions\expect('wp_register_style')->once()->andReturn(false);
    Functions\expect('wp_style_add_data')->never();

    $metadata = block_asset_hooks(fn (string $path): AssetUrl => new AssetUrl('http://localhost:5173/'.basename($path)))->filter(asset_card_metadata());

    expect($metadata['style'] ?? null)->toBe('hexablock-asset-card-style');
});

it('keeps the file of the block, with a warning, when the override has no URL', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\expect('wp_trigger_error')->twice()->with('', Mockery::pattern('~^HexaBlock: no URL for .+/theme/hexablock/asset-card/(style\.css|view\.js), which overrides the "(style|viewScriptModule)" of the block "hexablock/asset-card"~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    expect(block_asset_hooks(fn (): null => null)->filter(asset_card_metadata()))->toBe(asset_card_metadata());
});

/**
 * Hooks whose callbacks return something that is not a path or a URL, for every filter.
 */
function broken_filter_hooks(): Hooks
{
    return new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return 42;
        }
    };
}

it('keeps the files of the block, with a warning, when a layer filter returns no path', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\expect('wp_trigger_error')->once()->with('', Mockery::pattern('~^HexaBlock: A callback of "pollora/hexablock/style" returned int .+ The block keeps its own file\.$~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    expect(block_asset_hooks(served_from_theme(...), resolverHooks: broken_filter_hooks())->filter(asset_card_metadata()))->toBe(asset_card_metadata());
});

it('keeps the file of the block, with a warning, when the URL filter returns no URL', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\expect('wp_trigger_error')->twice()->with('', Mockery::pattern('~^HexaBlock: A callback of "pollora/hexablock/asset_url" returned int .+ The block keeps its own file\.$~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    expect(block_asset_hooks(served_from_theme(...), urlHooks: broken_filter_hooks())->filter(asset_card_metadata()))->toBe(asset_card_metadata());
});

it('leaves alone what is not metadata', function (): void {
    stub_asset_functions();
    expect(block_asset_hooks(served_from_theme(...))->filter('hexablock/asset-card'))->toBe('hexablock/asset-card');
});

it('enqueues the scripts of the build of an overridden view script where the block renders', function (): void {
    stub_asset_functions('wp_enqueue_script', 'wp_register_style');
    Functions\when('wp_register_style')->justReturn(true);
    $hooks = block_asset_hooks(served_from_theme(...));
    $hooks->filter(asset_card_metadata());

    Functions\expect('wp_enqueue_script')->once()->with('wp-dom-ready');

    expect($hooks->enqueueScripts('<div></div>', ['blockName' => 'hexablock/asset-card']))->toBe('<div></div>')
        ->and($hooks->enqueueScripts('<p></p>', ['blockName' => 'core/paragraph']))->toBe('<p></p>')
        ->and($hooks->enqueueScripts('<p></p>', null))->toBe('<p></p>');
});

it('serves an override from the Vite build of a container declared with Asset::addContainer()', function (): void {
    stub_asset_functions('wp_register_style');
    Functions\when('wp_normalize_path')->alias(static fn (string $path): string => $path);
    Functions\when('get_stylesheet_directory')->justReturn(assets_fixture('vite'));
    Functions\when('get_template_directory')->justReturn(assets_fixture('vite'));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://example.test/themes/acme');
    Functions\when('get_template_directory_uri')->justReturn('https://example.test/themes/acme');
    Functions\when('plugins_url')->justReturn('https://example.test/app/plugins');
    Functions\when('content_url')->justReturn('https://example.test/app');
    Functions\when('site_url')->justReturn('https://example.test/wp');
    Functions\expect('wp_register_style')->once()->with('hexablock-asset-card-style', 'https://example.test/themes/acme/build/assets/style-4f2a9c.css', [], null)->andReturn(true);
    // editor.css is not a Vite entry: the plain file of the theme.
    Functions\expect('wp_register_style')->once()->with('hexablock-asset-card-editor-style', 'https://example.test/themes/acme/hexablock/asset-card/editor.css', [], Mockery::type('string'))->andReturn(true);

    $themes = new class implements ThemeDirectories
    {
        public function stylesheet(): string
        {
            return assets_fixture('vite');
        }

        public function template(): string
        {
            return assets_fixture('vite');
        }
    };
    $passThrough = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };

    Asset::addContainer('theme', [
        'hot_file' => assets_fixture('vite/hot'),
        'build_directory' => 'build',
        'public_path' => assets_fixture('vite'),
        'public_url' => 'https://example.test/themes/acme',
    ]);

    try {
        $resolver = new OverrideResolver($themes, new LocalFiles, $passThrough, new ViewRendererRegistry([]), themeDirectory: 'hexablock');
        $metadata = BlockAssetHooksFactory::create($resolver)->filter(asset_card_metadata(['viewScriptModule' => null]));
    } finally {
        Asset::reset();
    }

    expect($metadata['style'] ?? null)->toBe('hexablock-asset-card-style')
        ->and($metadata['editorStyle'] ?? null)->toBe(['wp-components', 'hexablock-asset-card-editor-style']);
});
