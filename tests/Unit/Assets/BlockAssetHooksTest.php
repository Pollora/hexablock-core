<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Contracts\WordPressRuntime;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnavailableAssetBuildException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\WordPressVersion;
use Pollora\HexaBlock\Core\Infrastructure\Assets\BlockAssetHooksFactory;
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteBuild;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\View\PhpViewRenderer;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockAssetHooks;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressAssetUrls;

function assets_fixture(string $path = ''): string
{
    return dirname(__DIR__, 2).'/Fixtures/assets'.($path === '' ? '' : '/'.$path);
}

const STYLE_HANDLE = 'hexablock-override/hexablock/asset-card/style';
const EDITOR_STYLE_HANDLE = 'hexablock-override/hexablock/asset-card/editor-style';
const MODULE_ID = 'hexablock-override/hexablock/asset-card/view-script-module';

/**
 * The hooks of a site whose theme is tests/Fixtures/assets/{theme}, where every file gets the URL `served` gives it.
 *
 * @param  Closure(string): ?AssetUrl  $served
 */
function block_asset_hooks(Closure $served, string $version = '7.0', ?Hooks $resolverHooks = null, ?Hooks $urlHooks = null, string $theme = 'theme'): BlockAssetHooks
{
    $passThrough = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };

    $themes = new readonly class($theme) implements ThemeDirectories
    {
        public function __construct(private string $theme) {}

        public function stylesheet(): string
        {
            return assets_fixture($this->theme);
        }

        public function template(): string
        {
            return assets_fixture($this->theme);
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
        'generate_block_asset_handle' => static fn (string $block, string $field, int $index = 0): string => str_replace('/', '-', $block).'-'.strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $field)).($index > 0 ? '-'.($index + 1) : ''),
        'wp_style_is' => static fn (): bool => false,
        'is_rtl' => static fn (): bool => false,
        'wp_register_style' => static fn (): bool => true,
        'wp_style_add_data' => static fn (): bool => true,
        'wp_deregister_script_module' => static fn (): null => null,
        'wp_register_script_module' => static fn (): null => null,
        'wp_trigger_error' => static fn (): null => null,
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
        ->and(has_filter('render_block', [$hooks, 'enqueueDependencies']))->toBe(10)
        ->and(has_action('switch_theme', [$hooks, 'forgetThemes']))->toBe(10)
        ->and(has_action('switch_blog', [$hooks, 'forgetThemes']))->toBe(10);

    $hooks->unregister();

    expect(has_filter('block_type_metadata', [$hooks, 'filter']))->toBeFalse()
        ->and(has_filter('render_block', [$hooks, 'enqueueDependencies']))->toBeFalse()
        ->and(has_action('switch_theme', [$hooks, 'forgetThemes']))->toBeFalse()
        ->and(has_action('switch_blog', [$hooks, 'forgetThemes']))->toBeFalse();
});

it('makes the entries of block.json the overrides stand for name their handles, and keeps the others', function (): void {
    stub_asset_functions('wp_register_style', 'wp_style_add_data');
    Functions\expect('wp_register_style')->once()->with(STYLE_HANDLE, 'https://example.test/theme/style.css', [], '111')->andReturn(true);
    Functions\expect('wp_register_style')->once()->with(EDITOR_STYLE_HANDLE, 'https://example.test/theme/editor.css', [], '111')->andReturn(true);
    Functions\expect('wp_style_add_data')->once()->with(STYLE_HANDLE, 'path', assets_fixture('theme/hexablock/asset-card/style.css'));
    Functions\expect('wp_style_add_data')->once()->with(EDITOR_STYLE_HANDLE, 'path', assets_fixture('theme/hexablock/asset-card/editor.css'));

    $metadata = block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());

    expect($metadata)->toBe(asset_card_metadata([
        'style' => STYLE_HANDLE,
        'editorStyle' => ['wp-components', EDITOR_STYLE_HANDLE],
        'viewScriptModule' => MODULE_ID,
    ]));
});

it('names the handle of an override outside the scheme of the handles WordPress generates', function (string $block, BlockAssetField $field, string $handle): void {
    expect(BlockAssetHooks::handle($block, $field))->toBe($handle);
})->with([
    'style' => ['hexablock/card', BlockAssetField::Style, 'hexablock-override/hexablock/card/style'],
    'editorStyle' => ['acme/card', BlockAssetField::EditorStyle, 'hexablock-override/acme/card/editor-style'],
    'viewScriptModule' => ['10up/card', BlockAssetField::ViewScriptModule, 'hexablock-override/10up/card/view-script-module'],
]);

it('warns when WordPress would load a handle it generated instead of the override', function (): void {
    stub_asset_functions('wp_style_is', 'wp_trigger_error');
    Functions\when('wp_style_is')->alias(static fn (string $handle, string $status): bool => $handle === 'hexablock-asset-card-editor-style-2');
    Functions\expect('wp_trigger_error')->once()->with('', Mockery::pattern('~^HexaBlock: the style handle "hexablock-asset-card-editor-style-2" is already registered, so WordPress loads it instead of .+/editor\.css, which overrides the "editorStyle" of the block "hexablock/asset-card"~'), E_USER_WARNING);

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('registers the view script with the dependencies and version of its view.asset.php', function (): void {
    stub_asset_functions('wp_deregister_script_module', 'wp_register_script_module');
    Functions\expect('wp_deregister_script_module')->once()->with(MODULE_ID);
    Functions\expect('wp_register_script_module')->once()->with(
        MODULE_ID,
        'https://example.test/theme/view.js',
        ['@wordpress/interactivity', ['id' => '@wordpress/a11y', 'import' => 'dynamic']],
        'abc123',
        [],
    );

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('gives a view script without a view.asset.php the dependencies of the block\'s, with its own version', function (): void {
    stub_asset_functions('wp_register_script_module');
    Functions\expect('wp_register_script_module')->once()->with(MODULE_ID, Mockery::any(), ['@wordpress/interactivity'], '111', []);

    block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter(asset_card_metadata());
});

it('gives no dependencies to a view script when neither it nor the block has a view.asset.php', function (): void {
    stub_asset_functions('wp_register_script_module');
    Functions\expect('wp_register_script_module')->once()->with(MODULE_ID, Mockery::any(), [], '111', []);

    block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter(asset_card_metadata(['file' => assets_fixture('outside/block.json')]));
});

it('gives a view script the dependencies of the view.asset.php next to the view script of the block it replaces', function (): void {
    stub_asset_functions('wp_register_script_module');
    Functions\expect('wp_register_script_module')->once()->with(MODULE_ID, Mockery::any(), ['@wordpress/a11y'], '111', []);

    $metadata = block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter(asset_card_metadata(['viewScriptModule' => 'file:./build/view.js']));

    expect($metadata['viewScriptModule'] ?? null)->toBe(MODULE_ID);
});

it('does not load an overridden view.js as a module when the block loads its own as a classic script', function (string $field, mixed $value): void {
    stub_asset_functions('wp_register_script_module', 'wp_trigger_error');
    Functions\expect('wp_register_script_module')->never();
    Functions\expect('wp_trigger_error')->once()->with('', Mockery::pattern('~^HexaBlock: .+/module-theme/hexablock/asset-card/view\.js overrides the view\.js of the block "hexablock/asset-card", which loads it as a classic script \("viewScript" or "script"\), not as a script module: .+ The block keeps its own file\.$~'), E_USER_WARNING);

    $metadata = asset_card_metadata(['viewScriptModule' => null, $field => $value]);
    unset($metadata['viewScriptModule']);

    expect(block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter($metadata))->toBe($metadata);
})->with([
    'viewScript' => ['viewScript', 'file:./view.js'],
    'script, in a list' => ['script', ['wp-dom-ready', 'file:./view.js']],
]);

it('registers a view script whose URL changes with it, or must not change, without a version', function (): void {
    stub_asset_functions('wp_register_script_module');
    // null: false would append the version of WordPress.
    Functions\expect('wp_register_script_module')->once()->with(MODULE_ID, 'http://localhost:5173/view.js', ['@wordpress/interactivity'], Mockery::on(static fn (mixed $version): bool => $version === null), []);

    block_asset_hooks(fn (string $path): AssetUrl => new AssetUrl('http://localhost:5173/'.basename($path)), theme: 'module-theme')->filter(asset_card_metadata());
});

it('loads the view script of an interactive block late, and marks it for client navigation', function (string $version, int $marked): void {
    stub_asset_functions('wp_interactivity', 'wp_register_script_module');
    Functions\expect('wp_register_script_module')->once()->with(Mockery::any(), Mockery::any(), Mockery::any(), Mockery::any(), ['fetchpriority' => 'low', 'in_footer' => true]);
    $interactivity = Mockery::mock();
    $interactivity->shouldReceive('add_client_navigation_support_to_script_module')->times($marked)->with(MODULE_ID);
    Functions\when('wp_interactivity')->justReturn($interactivity);

    block_asset_hooks(served_from_theme(...), $version)->filter(asset_card_metadata(['supports' => ['interactivity' => true]]));
})->with([
    'WordPress 6.9' => ['6.9', 1],
    'WordPress 6.8, which does not mark modules' => ['6.8', 0],
]);

it('replaces a stylesheet registered under the same handle', function (): void {
    stub_asset_functions('wp_deregister_style', 'wp_register_style', 'wp_style_is');
    Functions\when('wp_style_is')->alias(static fn (string $handle): bool => str_starts_with($handle, 'hexablock-override/'));
    Functions\expect('wp_deregister_style')->once()->with(STYLE_HANDLE);
    Functions\expect('wp_deregister_style')->once()->with(EDITOR_STYLE_HANDLE);
    Functions\expect('wp_register_style')->twice()->andReturn(true);

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('uses the -rtl.css sibling of the override on a right-to-left site', function (): void {
    stub_asset_functions('is_rtl', 'wp_style_add_data');
    Functions\when('is_rtl')->justReturn(true);
    Functions\expect('wp_style_add_data')->once()->with(STYLE_HANDLE, 'path', Mockery::any())->ordered();
    Functions\expect('wp_style_add_data')->once()->with(STYLE_HANDLE, 'rtl', 'replace')->ordered();
    Functions\expect('wp_style_add_data')->once()->with(STYLE_HANDLE, 'suffix', '')->ordered();
    Functions\expect('wp_style_add_data')->once()->with(STYLE_HANDLE, 'path', assets_fixture('theme/hexablock/asset-card/style-rtl.css'))->ordered();
    // editor.css has no -rtl.css sibling.
    Functions\expect('wp_style_add_data')->once()->with(EDITOR_STYLE_HANDLE, 'path', Mockery::any());

    block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
});

it('keeps the -rtl.css sibling of the override when a filter moves its URL to a CDN', function (): void {
    stub_asset_functions('is_rtl', 'wp_register_style', 'wp_style_add_data');
    Functions\when('is_rtl')->justReturn(true);
    Functions\expect('wp_register_style')->once()->with(STYLE_HANDLE, 'https://cdn.test/style.css', [], '111')->andReturn(true);
    Functions\expect('wp_register_style')->once()->with(EDITOR_STYLE_HANDLE, 'https://cdn.test/editor.css', [], '111')->andReturn(true);
    $data = [];
    Functions\when('wp_style_add_data')->alias(static function (string $handle, string $key, string $value) use (&$data): bool {
        $data[$handle][$key] = $value;

        return true;
    });

    $cdn = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return is_string($value) ? str_replace('https://example.test/theme', 'https://cdn.test', $value) : $value;
        }
    };

    block_asset_hooks(served_from_theme(...), urlHooks: $cdn)->filter(asset_card_metadata(['viewScriptModule' => null]));

    expect($data[STYLE_HANDLE] ?? null)->toBe(['path' => assets_fixture('theme/hexablock/asset-card/style-rtl.css'), 'rtl' => 'replace', 'suffix' => '']);
});

it('registers a file served from elsewhere without a path, and keeps the field when WordPress refuses it', function (): void {
    stub_asset_functions('wp_register_style', 'wp_style_add_data');
    Functions\expect('wp_register_style')->twice()->andReturn(false);
    Functions\expect('wp_style_add_data')->never();

    $metadata = block_asset_hooks(fn (string $path): AssetUrl => new AssetUrl('http://localhost:5173/'.basename($path)))->filter(asset_card_metadata());

    expect($metadata['style'] ?? null)->toBe(STYLE_HANDLE);
});

it('keeps the file of the block, with a warning, when the override has no URL', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\expect('wp_trigger_error')->times(3)->with('', Mockery::pattern('~^HexaBlock: no URL for .+/theme/hexablock/asset-card/(style\.css|editor\.css|view\.js), which overrides the "(style|editorStyle|viewScriptModule)" of the block "hexablock/asset-card"\. .+ The block keeps its own file\.$~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    expect(block_asset_hooks(fn (): null => null)->filter(asset_card_metadata()))->toBe(asset_card_metadata());
});

it('keeps the file of the block, with a warning, when the build that holds the override cannot serve it', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\expect('wp_trigger_error')->times(3)->with('', Mockery::pattern('~^HexaBlock: .+ belongs to the Vite build of .+manifest\.json, which has no manifest and whose dev server is not running: .+ The block keeps its own file\.$~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    $unbuilt = fn (string $path): never => throw UnavailableAssetBuildException::missingManifest($path, '/theme/build/manifest.json');

    expect(block_asset_hooks($unbuilt)->filter(asset_card_metadata()))->toBe(asset_card_metadata());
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
    Functions\expect('wp_trigger_error')->times(3)->with('', Mockery::pattern('~^HexaBlock: A callback of "pollora/hexablock/asset_url" returned int .+ The block keeps its own file\.$~'), E_USER_WARNING);
    Functions\expect('wp_register_style')->never();

    expect(block_asset_hooks(served_from_theme(...), urlHooks: broken_filter_hooks())->filter(asset_card_metadata()))->toBe(asset_card_metadata());
});

it('leaves alone what is not metadata', function (): void {
    stub_asset_functions();
    expect(block_asset_hooks(served_from_theme(...))->filter('hexablock/asset-card'))->toBe('hexablock/asset-card');
});

it('enqueues the scripts and stylesheets of an overridden view script where the block renders', function (): void {
    stub_asset_functions('wp_enqueue_script', 'wp_enqueue_style', 'wp_register_style');
    Functions\expect('wp_register_style')->twice()->with(Mockery::pattern('~^hexablock-override/hexablock/asset-card/(editor-)?style$~'), Mockery::any(), [], '111')->andReturn(true);
    Functions\expect('wp_register_style')->once()->with(MODULE_ID.'/1', 'https://example.test/build/view.css', [], null)->andReturn(true);
    $hooks = block_asset_hooks(fn (string $path): AssetUrl => str_ends_with($path, '.js')
        ? new AssetUrl('https://example.test/build/view.js', scripts: ['wp-dom-ready'], styles: ['https://example.test/build/view.css'])
        : served_from_theme($path));
    $hooks->filter(asset_card_metadata());

    Functions\expect('wp_enqueue_script')->once()->with('wp-dom-ready');
    Functions\expect('wp_enqueue_style')->once()->with(MODULE_ID.'/1');

    expect($hooks->enqueueDependencies('<div></div>', ['blockName' => 'hexablock/asset-card']))->toBe('<div></div>')
        ->and($hooks->enqueueDependencies('<p></p>', ['blockName' => 'core/paragraph']))->toBe('<p></p>')
        ->and($hooks->enqueueDependencies('<p></p>', null))->toBe('<p></p>');
});

it('serves an override from a Vite build given to the factory, and no plain file of a theme WordPress does not serve', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    Functions\when('wp_normalize_path')->alias(static fn (string $path): string => $path);
    Functions\when('get_stylesheet_directory')->justReturn(assets_fixture('vite'));
    Functions\when('get_template_directory')->justReturn(assets_fixture('vite'));
    Functions\when('get_stylesheet_directory_uri')->justReturn('https://example.test/themes/acme');
    Functions\when('get_template_directory_uri')->justReturn('https://example.test/themes/acme');
    Functions\when('plugins_url')->justReturn('https://example.test/app/plugins');
    Functions\when('content_url')->justReturn('https://example.test/app');
    Functions\when('site_url')->justReturn('https://example.test/wp');
    Functions\expect('wp_register_style')->once()->with(STYLE_HANDLE, 'https://example.test/themes/acme/build/assets/style-4f2a9c.css', [], null)->andReturn(true);
    // editor.css is not an entry of the build, and the theme sits outside the content directory (as in Pollora): no URL.
    Functions\expect('wp_trigger_error')->once()->with('', Mockery::pattern('~^HexaBlock: no URL for .+/vite/hexablock/asset-card/editor\.css, which overrides the "editorStyle" .+ as in Pollora.+~'), E_USER_WARNING);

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

    $resolver = new OverrideResolver($themes, new LocalFiles, $passThrough, new ViewRendererRegistry([]), themeDirectory: 'hexablock');
    $metadata = BlockAssetHooksFactory::create($resolver, [new ViteBuild(assets_fixture('vite'), 'https://example.test/themes/acme')])
        ->filter(asset_card_metadata(['viewScriptModule' => null]));

    expect($metadata['style'] ?? null)->toBe(STYLE_HANDLE)
        ->and($metadata['editorStyle'] ?? null)->toBe(['wp-components', 'file:./editor.css']);
});

it('registers the module of a later set of hooks with the dependencies of the block\'s file the first set read', function (): void {
    stub_asset_functions('wp_register_script_module');
    $registered = [];
    Functions\when('wp_register_script_module')->alias(static function (string $id, string $src, array $dependencies) use (&$registered): void {
        $registered[] = [$src, $dependencies];
    });

    $metadata = asset_card_metadata(['viewScriptModule' => ['@wordpress/interactivity', 'file:./build/view.js']]);
    // A plugin registers its hooks first, the theme (with another source of URLs) last.
    $first = block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter($metadata);
    $second = block_asset_hooks(fn (string $path): AssetUrl => new AssetUrl('https://build.test/'.basename($path)), theme: 'module-theme')->filter($first);

    expect($second)->toBe($first)
        ->and($second['viewScriptModule'] ?? null)->toBe(['@wordpress/interactivity', MODULE_ID])
        // The dependencies of build/view.asset.php, next to the view script of the block, both times; the URL of the last set.
        ->and($registered)->toBe([
            ['https://example.test/theme/view.js', ['@wordpress/a11y']],
            ['https://build.test/view.js', ['@wordpress/a11y']],
        ]);
});

it('does not take a later set\'s module for a classic view script when the field names the override only', function (): void {
    stub_asset_functions('wp_register_script_module', 'wp_trigger_error');
    Functions\expect('wp_register_script_module')->twice();
    Functions\expect('wp_trigger_error')->never();

    $metadata = asset_card_metadata(['viewScript' => 'file:./view.js']);
    $first = block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter($metadata);
    block_asset_hooks(served_from_theme(...), theme: 'module-theme')->filter($first);
});

it('gets the overrides and the URLs of the new theme after a switch of theme or of site', function (): void {
    stub_asset_functions('wp_register_style');
    $stylesheet = bedrock_theme('child');
    $url = 'https://a.test';
    Functions\when('wp_normalize_path')->alias(static fn (string $path): string => $path);
    Functions\when('get_stylesheet_directory')->alias(static function () use (&$stylesheet): string {
        return $stylesheet;
    });
    Functions\when('get_template_directory')->justReturn(bedrock_theme('parent'));
    Functions\when('get_stylesheet_directory_uri')->alias(static function () use (&$stylesheet, &$url): string {
        return $url.'/'.basename($stylesheet);
    });
    Functions\when('get_template_directory_uri')->alias(static function () use (&$url): string {
        return $url.'/parent';
    });
    Functions\when('plugins_url')->justReturn('https://example.test/app/plugins');
    Functions\when('content_url')->justReturn('https://example.test/app');
    Functions\when('site_url')->justReturn('https://example.test/wp');

    $registered = [];
    Functions\when('wp_register_style')->alias(static function (string $handle, string $src) use (&$registered): bool {
        $registered[$handle] = $src;

        return true;
    });

    $themes = new class implements ThemeDirectories
    {
        public function stylesheet(): string
        {
            return get_stylesheet_directory();
        }

        public function template(): string
        {
            return get_template_directory();
        }
    };
    $passThrough = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };
    // Built without the factory: the hooks flush the sources of their chain that keep what they read.
    $hooks = new BlockAssetHooks(
        new BlockAssetOverrides(new OverrideResolver($themes, new LocalFiles, $passThrough, new ViewRendererRegistry([]))),
        new AssetUrlChain([new WordPressAssetUrls], $passThrough),
    );
    $metadata = asset_card_metadata(['viewScriptModule' => null]);

    $hooks->filter($metadata);

    expect($registered)->toBe([
        STYLE_HANDLE => 'https://a.test/child/hexablock/asset-card/style.css',
        EDITOR_STYLE_HANDLE => 'https://a.test/parent/hexablock/asset-card/editor.css',
    ]);

    // The parent theme becomes the active theme, served from another URL (another site).
    $stylesheet = bedrock_theme('parent');
    $url = 'https://b.test';
    $registered = [];
    $hooks->forgetThemes();
    $hooks->filter($metadata);

    expect($registered)->toBe([EDITOR_STYLE_HANDLE => 'https://b.test/parent/hexablock/asset-card/editor.css']);
});

function bedrock_theme(string $name): string
{
    return assets_fixture('bedrock/web/app/themes/'.$name);
}

it('registers the stylesheets of the last set of hooks that reads the block, without warning again', function (): void {
    stub_asset_functions('wp_register_style', 'wp_trigger_error');
    $registered = [];
    Functions\when('wp_register_style')->alias(static function (string $handle, string $src) use (&$registered): bool {
        $registered[] = [$handle, $src];

        return true;
    });
    Functions\expect('wp_trigger_error')->never();

    $first = block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
    $second = block_asset_hooks(fn (string $path): AssetUrl => new AssetUrl('https://other.test/'.basename($path)))->filter($first);

    expect($second)->toBe($first)
        ->and($registered)->toBe([
            [STYLE_HANDLE, 'https://example.test/theme/style.css'],
            [EDITOR_STYLE_HANDLE, 'https://example.test/theme/editor.css'],
            [STYLE_HANDLE, 'https://other.test/style.css'],
            [EDITOR_STYLE_HANDLE, 'https://other.test/editor.css'],
        ]);
});

it('makes a resolver shared with the views find the views of the theme of the site switched to', function (): void {
    stub_asset_functions();
    $override = dirname(__DIR__, 2).'/Fixtures/override';
    $themes = new class($override.'/parent') implements ThemeDirectories
    {
        public function __construct(public string $active) {}

        public function stylesheet(): string
        {
            return $this->active;
        }

        public function template(): string
        {
            return $this->active;
        }
    };
    $passThrough = new class implements Hooks
    {
        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            return $value;
        }
    };
    $resolver = new OverrideResolver($themes, new LocalFiles, $passThrough, new ViewRendererRegistry(['php' => new PhpViewRenderer]));
    $hooks = new BlockAssetHooks(new BlockAssetOverrides($resolver), new AssetUrlChain([], $passThrough));
    $card = new OverridableBlock('hexablock/card', $override.'/blocks/card');

    expect($resolver->resolve($card, OverrideLayer::View)?->path)->toBe($override.'/parent/hexablock/card/render.php');

    // switch_to_blog() to a site whose theme is another: what WordPress renders there is that theme's.
    $themes->active = $override.'/child';
    $hooks->forgetThemes();

    expect($resolver->resolve($card, OverrideLayer::View)?->path)->toBe($override.'/child/hexablock/card/render.php');
});

it('says the override of an earlier set of hooks stays when a later set cannot serve it', function (): void {
    stub_asset_functions('wp_trigger_error');
    $warnings = [];
    Functions\when('wp_trigger_error')->alias(static function (string $function, string $message) use (&$warnings): void {
        $warnings[] = $message;
    });

    $first = block_asset_hooks(served_from_theme(...))->filter(asset_card_metadata());
    // The later set (a theme whose build has no manifest yet) has no URL for any file.
    $second = block_asset_hooks(fn (): ?AssetUrl => null)->filter($first);

    expect($second)->toBe($first)
        ->and($warnings)->toHaveCount(3);

    foreach ($warnings as $warning) {
        expect($warning)->toMatch('~^HexaBlock: no URL for .+ The override an earlier set of hooks registered stays\.$~');
    }
});

it('forgets the scripts and stylesheets an earlier registration of the block needed when its view script is not overridden again', function (): void {
    stub_asset_functions('wp_enqueue_script', 'wp_enqueue_style');
    $vite = true;
    $hooks = block_asset_hooks(static function (string $path) use (&$vite): ?AssetUrl {
        if (! str_ends_with($path, '.js')) {
            return served_from_theme($path);
        }

        return $vite ? new AssetUrl('https://example.test/build/view.js', scripts: ['wp-dom-ready'], styles: ['https://example.test/build/view.css']) : null;
    });
    $hooks->filter(asset_card_metadata());

    // The block is registered again in the request (unregistered, then registered), and its view script gets no URL.
    $vite = false;
    $hooks->filter(asset_card_metadata());

    Functions\expect('wp_enqueue_script')->never();
    Functions\expect('wp_enqueue_style')->never();

    $hooks->enqueueDependencies('<div></div>', ['blockName' => 'hexablock/asset-card']);
});
