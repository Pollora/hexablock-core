<?php

declare(strict_types=1);

/*
 * Plugin Name: Activate the fixture theme
 * Description: The site of the integration suite runs the classic theme of the fixtures, as if it had been activated
 * in the admin. This stands for the site, not for the engine: nothing here touches HexaBlock.
 */

$themes = dirname(__DIR__).'/themes';
register_theme_directory($themes);

foreach (['stylesheet', 'template'] as $option) {
    add_filter('pre_option_'.$option, static fn (): string => 'hexablock-classic');
    add_filter('pre_option_'.$option.'_root', static fn (): string => $themes);
}

unset($themes, $option);
