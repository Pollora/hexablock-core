<?php

declare(strict_types=1);

/*
 * Loads the WordPress of WP_PATH in a new process, as a request does, with a must-use plugin that turns the theme.json
 * defaults on at the moment given as first argument (see mu-plugins/). Prints, as JSON, the warnings of HexaBlock
 * raised while WordPress loaded and the default styles of hexablock/swatch WordPress ended up with, on the last line.
 */

$warnings = [];
set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
    if (str_contains($message, 'HexaBlock')) {
        $warnings[] = $message;
    }

    return true;
}, E_USER_WARNING);

define('HEXABLOCK_THEME_JSON_HOOKS_ON', $argv[1] ?? 'init');
defined('WP_USE_THEMES') || define('WP_USE_THEMES', false);
defined('DISABLE_WP_CRON') || define('DISABLE_WP_CRON', true);
define('WPMU_PLUGIN_DIR', __DIR__.'/mu-plugins');

require dirname(__DIR__, 4).'/vendor/autoload.php';
require (getenv('WP_PATH') ?: (getenv('WP_CORE_DIR') ?: '')).'/wp-load.php';

// On a line of its own: WordPress may print notices of its own before it in debug mode.
echo "\n".json_encode([
    'warnings' => $warnings,
    'styles' => WP_Theme_JSON_Resolver::get_core_data()->get_raw_data()['styles']['blocks']['hexablock/swatch'] ?? null,
]);
