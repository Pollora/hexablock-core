<?php

declare(strict_types=1);

/*
 * Plugin Name: Fixture blocks
 * Description: Stands for a plugin that ships blocks (the HexaBlock collection): it registers them on init, with
 * WordPress alone.
 */

add_action('init', static function (): void {
    register_block_type(dirname(__DIR__).'/blocks/theme-card');
});
