<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: tells a developer about a mistake that does not stop the site (a call made too late, an override ignored),
 * in debug mode only.
 */
interface DebugWarnings
{
    public function warn(string $message): void;
}
