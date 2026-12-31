<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Tests\Fixtures\Copies\RenamedCopy;

/*
 * HEXABLOCK_SCENARIO (see tests/Fixtures/site/load.php) may hold:
 * - non-array-filter: a third-party callback that returns null is added to the candidates filter, after the copies;
 * - theme-on-wp-loaded: the theme enlists on wp_loaded, after init;
 * - theme-at-priority-<n>: the theme enlists from an after_setup_theme callback of that priority (max: PHP_INT_MAX).
 */
$hexablockScenario = array_filter(explode(',', (string) getenv('HEXABLOCK_SCENARIO')));

$GLOBALS['hexablock_timeline'][] = ['theme enlists', did_action('plugins_loaded'), did_action('setup_theme'), did_action('after_setup_theme')];

if (in_array('non-array-filter', $hexablockScenario, true)) {
    add_filter('pollora/hexablock/candidates', '__return_null', 20);
}

$hexablockEnlist = static function (): void {
    RenamedCopy::make('ThemeVendor', (string) getenv('HEXABLOCK_THEME_COPY'))
        ->register(dirname(__DIR__, 3).'/projects/theme/blocks');
};

$hexablockPriority = null;

foreach ($hexablockScenario as $hexablockStep) {
    if (str_starts_with($hexablockStep, 'theme-at-priority-')) {
        $hexablockPriority = substr($hexablockStep, strlen('theme-at-priority-'));
    }
}

if (in_array('theme-on-wp-loaded', $hexablockScenario, true)) {
    add_action('wp_loaded', $hexablockEnlist);
} elseif ($hexablockPriority !== null) {
    add_action('after_setup_theme', $hexablockEnlist, $hexablockPriority === 'max' ? PHP_INT_MAX : (int) $hexablockPriority);
} else {
    $hexablockEnlist();
}

unset($hexablockScenario, $hexablockEnlist, $hexablockPriority, $hexablockStep);
