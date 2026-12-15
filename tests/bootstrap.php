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

if (! class_exists('WP_REST_Request')) {
    /** Double of WordPress' REST request: the route is all the editor preview reads. */
    final class WP_REST_Request
    {
        public function __construct(private readonly string $method = '', private readonly string $route = '') {}

        public function get_method(): string
        {
            return $this->method;
        }

        public function get_route(): string
        {
            return $this->route;
        }
    }
}

if (! class_exists('WP_Error')) {
    /** Double of WordPress' error: what a failed editor preview answers the REST request with. */
    final class WP_Error
    {
        /**
         * @param  array<string, mixed>  $data
         */
        public function __construct(public readonly string $code = '', public readonly string $message = '', public readonly array $data = []) {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_error_data(): array
        {
            return $this->data;
        }
    }
}
