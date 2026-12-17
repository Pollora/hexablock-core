<?php

declare(strict_types=1);

/*
 * Copies of hexablock-core in one real WordPress: a plugin and a theme each ship a copy and a block
 * (tests/Fixtures/site). Each case loads WordPress in a process of its own, as a request does, and reads what happened.
 */

/**
 * Runs tests/Fixtures/site/load.php and returns what it printed.
 *
 * @param  array<string, string>  $options  more variables of the environment (HEXABLOCK_SCENARIO, HEXABLOCK_REQUEST...)
 */
function run_site(string $plugin, string $theme, bool $debug, array $options = []): string
{
    $environment = [
        'WP_PATH' => (string) (getenv('WP_PATH') ?: getenv('WP_CORE_DIR')),
        'HEXABLOCK_PLUGIN_COPY' => $plugin,
        'HEXABLOCK_THEME_COPY' => $theme,
        'HEXABLOCK_DEBUG' => $debug ? '1' : '0',
        'PATH' => (string) getenv('PATH'),
        ...$options,
    ];
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/Fixtures/site/load.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    assert(is_resource($process));

    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    proc_close($process);

    return $output.$errors;
}

/**
 * @param  array<string, string>  $options
 * @return array<string, mixed>
 */
function load_site_with(string $plugin, string $theme, bool $debug = true, array $options = []): array
{
    $log = tempnam(sys_get_temp_dir(), 'hexablock-debug-log');
    $output = run_site($plugin, $theme, $debug, ['HEXABLOCK_LOG' => $log, ...$options]);
    unlink($log);

    $result = json_decode($output, true);
    expect($result)->toBeArray("The site did not load: {$output}");

    return $result;
}

/**
 * The messages of hexablock-core shown to a user of that role, as text.
 *
 * @param  array<string, mixed>  $site
 * @return list<string>
 */
function notices(array $site, string $role = 'administrator'): array
{
    preg_match_all('~<div class="notice notice-(info|warning)"><p><strong>hexablock-core</strong>: (.*?)</p></div>~s', $site['notices'][$role], $matches, PREG_SET_ORDER);

    return array_map(static fn (array $match): string => "{$match[1]}: ".html_entity_decode($match[2], ENT_QUOTES), $matches);
}

it('loads the plugin before the theme, and elects between them before init', function (): void {
    $site = load_site_with('0.2.0', '0.3.0');

    // [what, plugins_loaded, setup_theme(, after_setup_theme)]: wp-settings.php includes the active plugins, fires
    // plugins_loaded and setup_theme, includes the theme's functions.php, then fires after_setup_theme and init
    expect($site['theme'])->toBe('hexablock-test-theme')
        ->and($site['timeline'])->toBe([['plugin enlists', 0, 0], ['theme enlists', 1, 1, 0]])
        ->and($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['during_after_setup_theme'])->toBeTrue()
        ->and($site['elected'][0]['init'])->toBe(0);
});

it('registers the block of each copy once, with the most recent copy', function (string $plugin, string $theme, string $winner): void {
    $site = load_site_with($plugin, $theme);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['path'])->toEndWith("/{$winner}")
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner'])
        ->and($site['doing_it_wrong'])->toBe([])
        ->and($site['rendered'])->toContain('Plugin note')->toContain('Theme banner');
})->with([
    'the theme ships the newer copy' => ['0.2.0', '0.3.0', 'ThemeVendor'],
    'the plugin ships the newer copy' => ['0.3.0', '0.2.0', 'PluginVendor'],
    'same version: the plugin, enlisted first, wins' => ['0.3.0', '0.3.0', 'PluginVendor'],
]);

it('lists the copies found and the winner in debug mode, in an admin notice and the debug log, without printing it', function (): void {
    $site = load_site_with('0.3.0', '0.3.4');

    expect(notices($site))->toHaveCount(1)
        ->and(notices($site)[0])->toMatch('~^info: 2 copies of hexablock-core found: 0\.3\.0 \(.*/PluginVendor\), 0\.3\.4 \(.*/ThemeVendor\)\. One copy runs and registers the blocks of all: 0\.3\.4 \(.*/ThemeVendor\)\.$~')
        ->and($site['log'])->toMatch('~\] hexablock-core: 2 copies of hexablock-core found: .*\n$~')
        ->and($site['printed'])->toBe('')
        ->and($site['errors'])->toBe([]);
});

it('shows the notice to administrators only', function (): void {
    $site = load_site_with('0.2.0', '0.3.0');

    expect(notices($site))->not->toBe([])
        ->and($site['notices']['editor'])->toBe('');
});

it('warns in debug mode when the copies are of incompatible versions', function (string $plugin, string $theme, ?string $lines): void {
    $site = load_site_with($plugin, $theme);
    $warnings = array_values(array_filter(notices($site), static fn (string $notice): bool => str_contains($notice, 'incompatible')));

    expect($warnings)->toHaveCount($lines === null ? 0 : 1)
        ->and($site['elected'][0]['version'])->toBe($theme)
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner']);

    if ($lines !== null) {
        expect($warnings[0])->toStartWith("warning: Copies of hexablock-core of incompatible versions are loaded ({$lines})");
    }
})->with([
    '0.2.0 and 0.3.0' => ['0.2.0', '0.3.0', '0.2.x, 0.3.x'],
    '0.9.0 and 1.0.0' => ['0.9.0', '1.0.0', '0.9.x, 1.x'],
    '0.3.0 and 0.3.4' => ['0.3.0', '0.3.4', null],
    '1.2.0 and 1.4.1' => ['1.2.0', '1.4.1', null],
]);

it('says nothing without WP_DEBUG, neither in the administration nor in the log', function (): void {
    $site = load_site_with('0.9.0', '1.0.0', debug: false, options: ['HEXABLOCK_SCENARIO' => 'not-a-closure,theme-on-wp-loaded']);

    expect($site['notices'])->toBe(['administrator' => '', 'editor' => ''])
        ->and($site['log'])->toBe('')
        ->and($site['errors'])->toBe([])
        ->and($site['elected'][0]['version'])->toBe('0.9.0');
});

it('runs a single copy without a notice', function (string $plugin, string $theme, array $blocks): void {
    $site = load_site_with($plugin, $theme);

    expect(notices($site))->toBe([])
        ->and($site['elected'])->toHaveCount(1)
        ->and($site['blocks'])->toBe($blocks);
})->with([
    'the plugin alone' => ['0.2.0', '', ['hexablock-test/plugin-note']],
    'the theme alone' => ['', '0.3.0', ['hexablock-test/theme-banner']],
]);

it('prints nothing in a REST response, with WP_DEBUG and WP_DEBUG_DISPLAY', function (): void {
    // several messages are raised on after_setup_theme: copies found, incompatible versions
    $output = run_site('0.2.0', '0.3.0', true, ['HEXABLOCK_DISPLAY' => '1', 'HEXABLOCK_REQUEST' => 'rest']);

    expect(json_decode($output, true))->toBeArray("The REST response holds more than JSON: {$output}")
        ->and(json_decode($output, true))->toHaveKey('namespaces');
});

it('prints nothing while activating a plugin that enlists a copy, with WP_DEBUG and WP_DEBUG_DISPLAY', function (string $theme, array $blocks, int $notices): void {
    $site = load_site_with('0.2.0', $theme, options: ['HEXABLOCK_DISPLAY' => '1', 'HEXABLOCK_REQUEST' => 'activate']);

    expect($site['activation'])->toBe(['error' => null, 'output' => null])
        ->and($site['printed'])->toBe('')
        ->and($site['blocks'])->toBe($blocks)
        ->and(notices($site))->toHaveCount($notices);
})->with([
    // the theme's copy was elected on after_setup_theme: the plugin enlists too late, and is told so
    'a theme ships a copy' => ['0.3.0', ['hexablock-test/theme-banner'], 1],
    // no election yet: the plugin's copy is elected at once, and its block registered
    'no other copy' => ['', ['hexablock-test/plugin-note'], 0],
]);

it('tells, in debug mode, a copy enlisted after the election that it is ignored', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'theme-on-wp-loaded']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['version'])->toBe('0.2.0')
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note'])
        ->and(notices($site))->toHaveCount(1)
        ->and(notices($site)[0])->toStartWith('warning: A copy of hexablock-core enlisted after the election')->toContain('ThemeVendor')
        ->and($site['log'])->toContain('hexablock-core: A copy of hexablock-core enlisted after the election');
});

it('starts at once, and registers its blocks at once, a copy enlisted after init when no election ran', function (): void {
    $site = load_site_with('', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'theme-on-wp-loaded']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['during_after_setup_theme'])->toBeFalse()
        ->and($site['elected'][0]['init'])->toBe(1)
        ->and($site['blocks'])->toBe(['hexablock-test/theme-banner'])
        ->and($site['rendered'])->toContain('Theme banner')
        ->and($site['doing_it_wrong'])->toBe([]);
});

it('counts a copy enlisted from an after_setup_theme callback that runs before the election', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'theme-at-priority-10']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['version'])->toBe('0.3.0')
        ->and($site['elected'][0]['during_after_setup_theme'])->toBeTrue()
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner'])
        ->and(implode("\n", notices($site)))->not->toContain('after the election');
});

it('tells a copy enlisted from an after_setup_theme callback that runs after the election that it is ignored', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'theme-at-priority-max']);

    expect($site['elected'][0]['version'])->toBe('0.2.0')
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note'])
        ->and(notices($site)[0])->toStartWith('warning: A copy of hexablock-core enlisted after the election');
});

it('elects at once a copy enlisted during after_setup_theme past the election priority, when no elector is hooked', function (): void {
    $site = load_site_with('', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'theme-at-priority-max']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['during_after_setup_theme'])->toBeTrue()
        ->and($site['blocks'])->toBe(['hexablock-test/theme-banner']);
});

it('is started by an older copy whose code differs, which runs the election and passes on a key it does not know', function (): void {
    $site = load_site_with('legacy:0.0.9', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'later-key']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['path'])->toEndWith('/ThemeVendor')
        ->and($site['boot_entries'])->toHaveCount(2)
        ->and($site['boot_entries'][0]['path'])->toEndWith('/legacy-copy')
        ->and($site['boot_entries'][1]['added_in_a_later_version'])->toBe(['some' => 'value'])
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner'])
        ->and($site['doing_it_wrong'])->toBe([]);
});

it('starts the next copy when the boot of the most recent one throws, and says so', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'broken-newest']);

    expect($site['elected'])->toHaveCount(1)
        ->and($site['elected'][0]['version'])->toBe('0.3.0')
        ->and($site['blocks'])->toBe(['hexablock-test/plugin-note', 'hexablock-test/theme-banner'])
        ->and(implode("\n", notices($site)))->toContain('warning: The copy 98.0.0 (/broken/copy) of hexablock-core failed to start (RuntimeException: a broken build)');
});

it('refuses an entry of version 99.0.0 whose boot is not a Closure, and says so', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'not-a-closure']);

    expect($site['elected'][0]['version'])->toBe('0.3.0')
        ->and(implode("\n", notices($site)))->toContain('warning: The copy 99.0.0 of hexablock-core enlisted a "boot" that is a string: expected a Closure.');
});

it('starts no copy, without failing, when the candidates filter returns null, and says so in debug mode only', function (bool $debug): void {
    $site = load_site_with('0.3.0', '0.2.0', debug: $debug, options: ['HEXABLOCK_SCENARIO' => 'non-array-filter']);

    expect($site['elected'])->toBe([])
        ->and($site['blocks'])->toBe([])
        ->and($site['errors'])->toBe([])
        ->and(notices($site))->toBe($debug ? ['warning: The pollora/hexablock/candidates filter returned a null instead of the list of copies: no copy of hexablock-core starts. A callback of that filter must return the array it receives.'] : [])
        ->and($site['log'] === '')->toBe(! $debug);
})->with([
    'with WP_DEBUG' => [true],
    'without WP_DEBUG' => [false],
]);

it('leaves a block name another plugin registered first to it, and says so', function (): void {
    $site = load_site_with('0.2.0', '0.3.0', options: ['HEXABLOCK_SCENARIO' => 'third-party-block']);

    expect($site['theme_banner_title'])->toBe('Somebody else')
        ->and($site['doing_it_wrong'])->toBe([])
        ->and(implode("\n", notices($site)))->toContain('The block hexablock-test/theme-banner of hexablock-core');
});
