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

if (! class_exists('WP_Block_Type')) {
    /**
     * The block type of WordPress, as far as the unit tests need it: its name.
     */
    class WP_Block_Type
    {
        public function __construct(public string $name) {}
    }
}

if (! class_exists('WP_REST_Request')) {
    /** Double of WordPress' REST request: its route and its parameters are all the editor preview reads. */
    final class WP_REST_Request
    {
        /**
         * @param  array<string, mixed>  $params
         */
        public function __construct(private readonly string $method = '', private readonly string $route = '', private readonly array $params = []) {}

        public function get_method(): string
        {
            return $this->method;
        }

        public function get_route(): string
        {
            return $this->route;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }
}

if (! class_exists('WP_Block_Type_Registry')) {
    /**
     * Double of WordPress' block type registry: the context keys a block type uses and provides, and its render callback,
     * by block name (the editor preview); and what register_block_type() received, by block name (the election).
     */
    final class WP_Block_Type_Registry
    {
        private static ?self $instance = null;

        /** @var array<string, object> */
        private array $types = [];

        /** @var array<string, string> name => what register_block_type() received */
        public array $registered = [];

        public static function get_instance(): self
        {
            return self::$instance ??= new self;
        }

        /**
         * @param  list<string>  $usesContext
         * @param  array<string, string>|null  $providesContext
         */
        public function register(string $name, array $usesContext = [], mixed $renderCallback = null, ?array $providesContext = null): void
        {
            $this->types[$name] = new readonly class($usesContext, $renderCallback, $providesContext)
            {
                /**
                 * @param  list<string>  $usesContext
                 * @param  array<string, string>|null  $provides_context
                 */
                public function __construct(private array $usesContext, public mixed $render_callback, public ?array $provides_context) {}

                /** @return list<string> */
                public function get_uses_context(): array
                {
                    return $this->usesContext;
                }
            };
        }

        public function get_registered(string $name): ?object
        {
            return $this->types[$name] ?? null;
        }

        public function is_registered(string $name): bool
        {
            return isset($this->types[$name]) || isset($this->registered[$name]);
        }

        /** Forgets every block type: each test registers its own. */
        public function reset(): void
        {
            $this->types = [];
            $this->registered = [];
        }

        /** @return array<string, object> */
        public function get_all_registered(): array
        {
            return $this->types;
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
