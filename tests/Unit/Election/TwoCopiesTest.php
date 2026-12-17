<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Pollora\HexaBlock\Core\Tests\Fixtures\Copies\LegacyCopy;
use Pollora\HexaBlock\Core\Tests\Fixtures\Copies\RenamedCopy;

require_once __DIR__.'/ElectionDoubles.php';

/*
 * The acceptance test of #30: copies of hexablock-core, renamed as a plugin's build renames them and of different
 * versions, are loaded together. Each is enlisted by its own project with its own block; the most recent copy alone
 * starts and registers both blocks, once each. The hooks run as WordPress runs them (see ElectionDoubles.php).
 */

const PLUGIN_BLOCKS = __DIR__.'/../../Fixtures/projects/plugin/blocks';
const THEME_BLOCKS = __DIR__.'/../../Fixtures/projects/theme/blocks';

/**
 * Runs after_setup_theme then init, as WordPress does after loading the plugins and the theme.
 */
function load_site(): void
{
    fire_hook('after_setup_theme');
    fire_hook('init');
}

/**
 * The class whose code registered the blocks on init: the copy that started.
 */
function booted_by(): ?string
{
    $callbacks = wp_hook('init')->callbacks[10] ?? [];

    return $callbacks === [] ? null : (new ReflectionFunction(Closure::fromCallable($callbacks[0]['function'])))->getClosureScopeClass()?->getName();
}

beforeEach(function (): void {
    wire_election_hooks();
    $this->older = RenamedCopy::make('PluginVendor', '0.2.0');
    $this->newer = RenamedCopy::make('ThemeVendor', '0.3.0');
});

it('starts only the most recent copy, which registers the block of each copy once', function (string $first): void {
    [$plugin, $theme] = $first === 'older' ? [$this->older, $this->newer] : [$this->newer, $this->older];

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.3.0', $this->newer->path);

    $plugin->register(PLUGIN_BLOCKS);
    $theme->register(THEME_BLOCKS);
    load_site();

    expect(wp_hook('after_setup_theme')->callbacks[PHP_INT_MAX - 1000])->toHaveCount(2)
        ->and(wp_hook('init')->callbacks[10])->toHaveCount(1)
        ->and(booted_by())->toBe($this->newer->class('Infrastructure\Blocks\BlockTypeRegistrar'))
        ->and(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
})->with([
    'older copy enlisted first' => ['older'],
    'newer copy enlisted first' => ['newer'],
]);

it('starts the copy enlisted first when both have the same version', function (): void {
    $twin = RenamedCopy::make('TwinVendor', '0.2.0');

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.2.0', $this->older->path);

    $this->older->register(PLUGIN_BLOCKS);
    $twin->register(THEME_BLOCKS);
    load_site();

    expect(booted_by())->toBe($this->older->class('Infrastructure\Blocks\BlockTypeRegistrar'))
        ->and(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
});

it('lets a copy enlisted by the theme, after the plugins, win', function (): void {
    // the plugin enlists while plugins load, the theme from functions.php, after plugins_loaded
    $this->older->register(PLUGIN_BLOCKS);
    do_action('plugins_loaded');
    $this->newer->register(THEME_BLOCKS);
    load_site();

    expect(did_action('pollora/hexablock/elected'))->toBe(1)
        ->and(booted_by())->toBe($this->newer->class('Infrastructure\Blocks\BlockTypeRegistrar'))
        ->and(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
});

it('registers a block given twice only once', function (): void {
    $this->older->register(PLUGIN_BLOCKS);
    $this->newer->register(PLUGIN_BLOCKS.'/', PLUGIN_BLOCKS.'/plugin-note', THEME_BLOCKS);
    load_site();

    expect(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
});

it('is started by an older copy whose code differs, which runs the election and passes on a key it does not know', function (): void {
    // the old copy loads first (a plugin), so its elector runs; the newer copy is the theme's
    LegacyCopy::register('0.0.9', PLUGIN_BLOCKS);
    $this->newer->register(THEME_BLOCKS);

    // a later version of the contract adds a key to the newer entry; the spy around its boot sees what it receives
    $received = null;
    add_filter('pollora/hexablock/candidates', function (array $entries) use (&$received): array {
        foreach ($entries as $index => $entry) {
            if ($entry['version'] === '0.3.0') {
                $boot = $entry['boot'];
                $entries[$index]['added_in_a_later_version'] = ['some' => 'value'];
                $entries[$index]['boot'] = static function (array $entries) use ($boot, &$received): void {
                    $received = $entries;
                    $boot($entries);
                };
            }
        }

        return $entries;
    }, 20);

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.3.0', $this->newer->path);

    load_site();

    expect(array_column(wp_hook('after_setup_theme')->callbacks[PHP_INT_MAX - 1000], 'function')[0])->toBe([LegacyCopy::class, 'elect'])
        ->and($received)->toHaveCount(2)
        ->and($received[1]['added_in_a_later_version'])->toBe(['some' => 'value'])
        ->and($received[0]['path'])->toBe(LegacyCopy::PATH)
        ->and(booted_by())->toBe($this->newer->class('Infrastructure\Blocks\BlockTypeRegistrar'))
        ->and(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
});

it('lets an older copy whose code differs win the election of the newer elector when it is more recent', function (): void {
    $this->older->register(PLUGIN_BLOCKS);
    LegacyCopy::register('0.9.0', THEME_BLOCKS);

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.9.0', LegacyCopy::PATH);

    load_site();

    expect(registered_blocks())->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);
});

it('registers a block name shipped by two projects once, from the copy enlisted first, whichever copy wins', function (): void {
    $root = sys_get_temp_dir().'/hexablock-same-name-'.getmypid();

    foreach (['plugin', 'theme'] as $project) {
        mkdir("{$root}/{$project}/card", 0o777, true);
        file_put_contents("{$root}/{$project}/card/block.json", json_encode(['name' => 'acme/card']));
    }

    $registered = wire_election_hooks();
    $this->older->register("{$root}/plugin");
    $this->newer->register("{$root}/theme");
    load_site();
    exec('rm -rf '.escapeshellarg($root));

    expect($registered->getArrayCopy())->toBe(["{$root}/plugin/card/block.json"])
        ->and(booted_by())->toBe($this->newer->class('Infrastructure\Blocks\BlockTypeRegistrar'));
});
