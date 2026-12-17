<?php

/**
 * Plugin Name: HexaBlock test plugin
 * Description: Ships its own renamed copy of hexablock-core and one block (integration tests of the version election).
 */

declare(strict_types=1);

use Pollora\HexaBlock\Core\Tests\Fixtures\Copies\LegacyCopy;
use Pollora\HexaBlock\Core\Tests\Fixtures\Copies\RenamedCopy;

$GLOBALS['hexablock_timeline'][] = ['plugin enlists', did_action('plugins_loaded'), did_action('setup_theme')];

$hexablockCopy = (string) getenv('HEXABLOCK_PLUGIN_COPY');
$hexablockBlocks = dirname(__DIR__, 3).'/projects/plugin/blocks';

if (str_starts_with($hexablockCopy, 'legacy:')) {
    LegacyCopy::register(substr($hexablockCopy, strlen('legacy:')), $hexablockBlocks);
} else {
    RenamedCopy::make('PluginVendor', $hexablockCopy)->register($hexablockBlocks);
}

unset($hexablockCopy, $hexablockBlocks);
