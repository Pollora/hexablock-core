<?php

declare(strict_types=1);

/**
 * Bootstrap of the UNIT suite (phpunit.xml.dist): Composer's autoloader, then the doubles of WordPress the unit tests need.
 *
 * Declare the doubles here (a WP_Error class, wp_parse_args(), a WP_CLI stand-in...), never in tests/Pest.php or in
 * tests/Helpers/: Pest loads those two in EVERY run, the integration suite included, before the PHPUnit bootstrap, and
 * a double declared there collides with the real WordPress that the integration bootstrap loads ("Cannot redeclare
 * class WP_Error", and Pest exits without a message). The PHPUnit bootstrap is read from the configuration given to
 * Pest: phpunit.xml.dist for the unit suite, phpunit.integration.xml (another bootstrap) for the integration suite.
 */
require_once dirname(__DIR__).'/vendor/autoload.php';

// The directories of a Bedrock site (tests/Fixtures/assets/bedrock): WordPress in web/wp, the content directory moved
// to web/app. WordPressAssetUrls reads them as WordPress defines them.
$bedrock = __DIR__.'/Fixtures/assets/bedrock/web';
define('ABSPATH', $bedrock.'/wp/');
define('WP_CONTENT_DIR', $bedrock.'/app');
define('WP_PLUGIN_DIR', $bedrock.'/app/plugins');
define('WPMU_PLUGIN_DIR', $bedrock.'/app/mu-plugins');
unset($bedrock);
