<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Election;

use Pollora\HexaBlock\Core\Domain\Contracts\DebugMessages;

/**
 * Adapter: with WP_DEBUG, shows the messages as a notice at the top of the administration, to users who can
 * manage_options, and writes them to the debug log when WP_DEBUG_LOG is on. Without WP_DEBUG, it does nothing.
 *
 * It never prints a message where it is raised: the engine starts on after_setup_theme, before any header is sent,
 * and a PHP notice printed there (wp_trigger_error() with WP_DEBUG_DISPLAY, the default) breaks the JSON of a REST
 * response, an admin-ajax answer or a redirect, and makes activate_plugin() report "unexpected output".
 */
final class AdminDebugMessages implements DebugMessages
{
    /** @var list<array{level: 'info'|'warning', message: string}> */
    private array $messages = [];

    public function __construct(
        private readonly bool $debug,
        private readonly bool $log = false,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(
            defined('WP_DEBUG') && (bool) constant('WP_DEBUG'),
            defined('WP_DEBUG_LOG') && (bool) constant('WP_DEBUG_LOG'),
        );
    }

    public function info(string $message): void
    {
        $this->add('info', $message);
    }

    public function warning(string $message): void
    {
        $this->add('warning', $message);
    }

    /**
     * The callback hooked on admin_notices.
     */
    public function printNotices(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        foreach ($this->messages as $message) {
            printf(
                '<div class="notice notice-%s"><p><strong>hexablock-core</strong>: %s</p></div>',
                esc_attr($message['level']),
                esc_html($message['message']),
            );
        }
    }

    /**
     * @param  'info'|'warning'  $level
     */
    private function add(string $level, string $message): void
    {
        if (! $this->debug) {
            return;
        }

        if ($this->log) {
            error_log("hexablock-core: {$message}");
        }

        if ($this->messages === []) {
            add_action('admin_notices', [$this, 'printNotices']);
        }

        $this->messages[] = ['level' => $level, 'message' => $message];
    }
}
