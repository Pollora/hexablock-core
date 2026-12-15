<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: the hooks of WordPress, through which code changes what the engine decided.
 */
interface Hooks
{
    /**
     * Passes a value through the callbacks of a filter and returns what they made of it.
     */
    public function filter(string $name, mixed $value, mixed ...$arguments): mixed;
}
