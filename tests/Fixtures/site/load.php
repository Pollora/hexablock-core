<?php

declare(strict_types=1);

/**
 * Loads a real WordPress, in a process of its own, with the test plugin and the test theme active, each shipping its own
 * copy of hexablock-core, then prints what happened as JSON. Read by tests/Integration/VersionElectionTest.php.
 *
 * Environment:
 * - WP_PATH;
 * - HEXABLOCK_PLUGIN_COPY, HEXABLOCK_THEME_COPY: the version of each copy (empty: the plugin or the theme is not
 *   active); the plugin's may be `legacy:<version>`, a hand-written older copy (LegacyCopy);
 * - HEXABLOCK_DEBUG: 1 to load WordPress with WP_DEBUG; HEXABLOCK_DISPLAY: 1 for WP_DEBUG_DISPLAY too, PHP errors then
 *   being printed as WordPress prints them, instead of being collected;
 * - HEXABLOCK_LOG: the file of WP_DEBUG_LOG (empty: no log);
 * - HEXABLOCK_SCENARIO: a comma-separated list, read here and by the theme (see below);
 * - HEXABLOCK_REQUEST: `rest` serves a REST request (GET /) and prints only its response; `activate` leaves the plugin
 *   inactive and activates it once WordPress has loaded, as the Plugins screen does.
 */
require dirname(__DIR__, 3).'/vendor/autoload.php';

$display = getenv('HEXABLOCK_DISPLAY') === '1';
$request = (string) getenv('HEXABLOCK_REQUEST');
$scenario = array_filter(explode(',', (string) getenv('HEXABLOCK_SCENARIO')));
$log = (string) getenv('HEXABLOCK_LOG');
$errors = [];

if (! $display) {
    set_error_handler(static function (int $level, string $message) use (&$errors): bool {
        $errors[] = ['level' => $level, 'message' => $message];

        return true;
    });
}

define('WP_DEBUG', getenv('HEXABLOCK_DEBUG') === '1');
define('WP_DEBUG_DISPLAY', $display);
define('WP_DEBUG_LOG', $log === '' ? false : $log);
define('WP_USE_THEMES', $request === 'rest');
define('WP_PLUGIN_DIR', __DIR__.'/plugins');

$plugin = (string) getenv('HEXABLOCK_PLUGIN_COPY');
$theme = (string) getenv('HEXABLOCK_THEME_COPY');
$GLOBALS['hexablock_timeline'] = [];
$GLOBALS['hexablock_elected'] = [];
$GLOBALS['hexablock_wrong'] = [];
$GLOBALS['hexablock_boot_entries'] = null;

/**
 * Hooks added before WordPress loads (WP_Hook::build_preinitialized_hooks()): they make the test plugin and theme the
 * active ones without touching the database of the site.
 */
function hexablock_preload(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void
{
    $GLOBALS['wp_filter'][$hook][$priority][] = ['function' => $callback, 'accepted_args' => $arguments];
}

hexablock_preload('pre_option_active_plugins', static fn (): array => $plugin === '' || $request === 'activate' ? [] : ['hexablock-test-plugin/hexablock-test-plugin.php']);
hexablock_preload('pre_option_template', static fn (mixed $value): mixed => $theme === '' ? $value : 'hexablock-test-theme');
hexablock_preload('pre_option_stylesheet', static fn (mixed $value): mixed => $theme === '' ? $value : 'hexablock-test-theme');
hexablock_preload('theme_root', static fn (string $root): string => $theme === '' ? $root : __DIR__.'/themes');
hexablock_preload('pollora/hexablock/elected', static function (string $version, string $path): void {
    $GLOBALS['hexablock_elected'][] = ['version' => $version, 'path' => $path, 'during_after_setup_theme' => doing_action('after_setup_theme'), 'init' => did_action('init')];
}, 10, 2);
hexablock_preload('doing_it_wrong_run', static function (string $function, string $message): void {
    $GLOBALS['hexablock_wrong'][] = "{$function}: {$message}";
}, 10, 2);

if (in_array('broken-newest', $scenario, true)) {
    // a copy more recent than the others whose boot throws: the next one must start instead
    hexablock_preload('pollora/hexablock/candidates', static fn (array $entries): array => [...$entries, [
        'version' => '98.0.0',
        'path' => '/broken/copy',
        'boot' => static function (): void {
            throw new RuntimeException('a broken build');
        },
    ]], 20);
}

if (in_array('not-a-closure', $scenario, true)) {
    hexablock_preload('pollora/hexablock/candidates', static fn (array $entries): array => [...$entries, ['version' => '99.0.0', 'boot' => 'phpinfo']], 20);
}

if (in_array('later-key', $scenario, true)) {
    // a later version of the contract adds a key to the theme's entry; a spy around its boot keeps what it receives
    hexablock_preload('pollora/hexablock/candidates', static function (array $entries): array {
        foreach ($entries as $index => $entry) {
            if (is_array($entry) && str_contains((string) ($entry['path'] ?? ''), 'ThemeVendor') && $entry['boot'] instanceof Closure) {
                $boot = $entry['boot'];
                $entries[$index]['added_in_a_later_version'] = ['some' => 'value'];
                $entries[$index]['boot'] = static function (array $entries) use ($boot): void {
                    $GLOBALS['hexablock_boot_entries'] = array_map(static fn (mixed $entry): mixed => is_array($entry) ? array_diff_key($entry, ['boot' => true]) : $entry, $entries);
                    $boot($entries);
                };
            }
        }

        return $entries;
    }, 30);
}

if (in_array('third-party-block', $scenario, true)) {
    // another plugin registers a block of the theme's block name first
    hexablock_preload('init', static function (): void {
        register_block_type('hexablock-test/theme-banner', ['title' => 'Somebody else']);
    }, 5, 0);
}

if ($request === 'rest') {
    $_GET['rest_route'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/?rest_route=/';

    // serves the response and exits: what the process prints is the response, and nothing else may be printed
    require rtrim((string) getenv('WP_PATH'), '/').'/wp-blog-header.php';

    exit(1);
}

ob_start();
require rtrim((string) getenv('WP_PATH'), '/').'/wp-load.php';
$printedWhileLoading = (string) ob_get_clean();

$activation = null;

if ($request === 'activate') {
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    // the activation must not change the database of the test site
    add_filter('pre_update_option_active_plugins', static fn (mixed $value, mixed $old): mixed => $old, 10, 2);
    $result = activate_plugin('hexablock-test-plugin/hexablock-test-plugin.php');
    $activation = is_wp_error($result) ? ['error' => $result->get_error_code(), 'output' => $result->get_error_data()] : ['error' => null, 'output' => null];
}

/**
 * What admin_notices prints for a user of the given role (built in memory, not saved).
 */
function hexablock_admin_notices_for(string $role): string
{
    $user = new WP_User;
    $user->ID = 999999;
    $user->caps = [$role => true];
    $user->get_role_caps();
    $GLOBALS['current_user'] = $user;

    ob_start();
    do_action('admin_notices');

    return (string) ob_get_clean();
}

$registry = WP_Block_Type_Registry::get_instance();
$blocks = array_values(array_filter(array_keys($registry->get_all_registered()), static fn (string $name): bool => str_starts_with($name, 'hexablock-test/')));
sort($blocks);
$rendered = do_blocks('<!-- wp:hexablock-test/plugin-note /--><!-- wp:hexablock-test/theme-banner /-->');

echo json_encode([
    'timeline' => $GLOBALS['hexablock_timeline'],
    'elected' => $GLOBALS['hexablock_elected'],
    'blocks' => $blocks,
    'theme_banner_title' => $registry->get_registered('hexablock-test/theme-banner')?->title,
    'rendered' => $rendered,
    'printed' => $printedWhileLoading,
    'errors' => array_values(array_filter($errors, static fn (array $error): bool => in_array($error['level'], [E_USER_NOTICE, E_USER_WARNING], true))),
    'doing_it_wrong' => $GLOBALS['hexablock_wrong'],
    'theme' => get_stylesheet(),
    'activation' => $activation,
    'boot_entries' => $GLOBALS['hexablock_boot_entries'],
    'notices' => ['administrator' => hexablock_admin_notices_for('administrator'), 'editor' => hexablock_admin_notices_for('editor')],
    'log' => $log !== '' && is_file($log) ? (string) file_get_contents($log) : '',
], JSON_THROW_ON_ERROR);
