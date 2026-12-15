<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;

/**
 * Adapter: the hooks of WordPress.
 */
final class WordPressHooks implements Hooks
{
    public function filter(string $name, mixed $value, mixed ...$arguments): mixed
    {
        if ($name === '') {
            return $value;
        }

        return apply_filters($name, $value, ...array_values($arguments));
    }
}
