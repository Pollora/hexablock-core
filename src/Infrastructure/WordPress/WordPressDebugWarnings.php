<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\DebugWarnings;

/**
 * Adapter: the warnings of WordPress, `wp_trigger_error()`, which says nothing unless `WP_DEBUG` is on.
 */
final class WordPressDebugWarnings implements DebugWarnings
{
    public function warn(string $message): void
    {
        wp_trigger_error('', $message, E_USER_WARNING);
    }
}
