<?php

declare(strict_types=1);

/*
 * Doubles for the unit tests of the version election, loaded by the tests that need them (never by the integration
 * suite, which runs a real WordPress). tests/bootstrap.php is left alone: other pull requests change it.
 *
 * Brain Monkey records hooks without running them. Here, the hooks the election uses are stored in WP_Hook doubles
 * under $GLOBALS['wp_filter'], as WordPress stores them, and fire_hook() runs them the way WP_Hook does: by priority,
 * a callback added at the priority that runs waiting for the next time the hook fires.
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Domain\Contracts\DebugMessages;

if (! class_exists('WP_Hook')) {
    final class WP_Hook
    {
        /** @var array<int, list<array{function: callable, accepted_args: int}>> */
        public array $callbacks = [];

        public int|false $priority = false;

        public function current_priority(): int|false
        {
            return $this->priority;
        }
    }
}

if (! class_exists('WP_Block_Type_Registry')) {
    final class WP_Block_Type_Registry
    {
        private static ?self $instance = null;

        /** @var array<string, string> name => what register_block_type() received */
        public array $registered = [];

        public static function get_instance(): self
        {
            return self::$instance ??= new self;
        }

        public static function reset(): void
        {
            self::$instance = null;
        }

        public function is_registered(string $name): bool
        {
            return isset($this->registered[$name]);
        }
    }
}

function wp_hook(string $name): WP_Hook
{
    $GLOBALS['wp_filter'] ??= [];
    $GLOBALS['wp_filter'][$name] ??= new WP_Hook;

    return $GLOBALS['wp_filter'][$name];
}

function add_to_hook(string $name, callable $callback, int $priority = 10, int $arguments = 1): void
{
    $hook = wp_hook($name);
    $hook->callbacks[$priority][] = ['function' => $callback, 'accepted_args' => $arguments];
    ksort($hook->callbacks);
}

/**
 * Fires an action (did_action() and doing_action() see it), running its callbacks the way WP_Hook does.
 */
function fire_hook(string $name): void
{
    Actions\expectDone($name)->whenHappen(static function () use ($name): void {
        $hook = wp_hook($name);
        $done = [];

        while (true) {
            $next = array_values(array_filter(array_keys($hook->callbacks), static fn (int $priority): bool => ! in_array($priority, $done, true)));

            if ($next === []) {
                break;
            }

            $hook->priority = min($next);
            $done[] = $hook->priority;

            foreach ($hook->callbacks[$hook->priority] as $callback) {
                $callback['accepted_args'] > 0 ? call_user_func($callback['function'], null) : call_user_func($callback['function']);
            }
        }

        $hook->priority = false;
    });

    do_action($name);
}

/**
 * Stores the hooks of the election in WP_Hook doubles, makes apply_filters() run the candidates filter as WordPress
 * does, and makes register_block_type() record the blocks (by name) in the registry double.
 *
 * @return ArrayObject<int, string> the paths given to register_block_type(), in order
 */
function wire_election_hooks(): ArrayObject
{
    unset($GLOBALS['wp_filter'], $GLOBALS['pollora_hexablock_election_v1']);
    WP_Block_Type_Registry::reset();
    $registered = new ArrayObject;

    Filters\expectAdded('pollora/hexablock/candidates')->zeroOrMoreTimes()->whenHappen(
        static fn (callable $callback, int $priority = 10, int $arguments = 1) => add_to_hook('pollora/hexablock/candidates', $callback, $priority, $arguments),
    );
    Filters\expectApplied('pollora/hexablock/candidates')->zeroOrMoreTimes()->andReturnUsing(static function (mixed $value): mixed {
        foreach (wp_hook('pollora/hexablock/candidates')->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = call_user_func($callback['function'], $value);
            }
        }

        return $value;
    });

    foreach (['after_setup_theme', 'init', 'wp_loaded', 'admin_notices'] as $action) {
        Actions\expectAdded($action)->zeroOrMoreTimes()->whenHappen(
            static fn (callable $callback, int $priority = 10, int $arguments = 1) => add_to_hook($action, $callback, $priority, $arguments),
        );
    }

    Functions\when('register_block_type')->alias(static function (string $metadata) use ($registered): void {
        $file = str_ends_with($metadata, 'block.json') ? $metadata : $metadata.'/block.json';
        $data = json_decode((string) file_get_contents($file), true);
        assert(is_array($data) && is_string($data['name']));
        WP_Block_Type_Registry::get_instance()->registered[$data['name']] = $metadata;
        $registered[] = $metadata;
    });

    return $registered;
}

/**
 * The names of the blocks registered, in the order they were.
 *
 * @return list<string>
 */
function registered_blocks(): array
{
    return array_keys(WP_Block_Type_Registry::get_instance()->registered);
}

/**
 * @return DebugMessages&object{messages: list<array{string, string}>}
 */
function recording_messages(): DebugMessages
{
    return new class implements DebugMessages
    {
        /** @var list<array{string, string}> */
        public array $messages = [];

        public function info(string $message): void
        {
            $this->messages[] = ['info', $message];
        }

        public function warning(string $message): void
        {
            $this->messages[] = ['warning', $message];
        }
    };
}
