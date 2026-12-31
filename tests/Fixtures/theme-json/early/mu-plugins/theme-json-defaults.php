<?php

declare(strict_types=1);

/*
 * Plugin Name: Theme.json defaults, turned on from a hook
 * Description: Stands for a plugin that turns the theme.json defaults on from a callback of init that runs before its
 * blocks register (priority 5, blocks at 10), or, to check the warning, after init (wp_loaded).
 */

use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;

$hooks = new ThemeJsonDefaultsHooks;

if (HEXABLOCK_THEME_JSON_HOOKS_ON === 'init') {
    add_action('init', [$hooks, 'register'], 5);
} else {
    add_action('wp_loaded', [$hooks, 'register']);
}

add_action('init', static function (): void {
    register_block_type(dirname(__DIR__, 2).'/blocks/swatch');
});

unset($hooks);
