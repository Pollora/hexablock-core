<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: tells the developer of a site what the engine noticed while it started (the copies found, an entry or a block
 * directory it ignored), in debug mode only, and never in the page or the response being built.
 */
interface DebugMessages
{
    /** Something worth knowing, not a mistake (several copies found, which one runs). */
    public function info(string $message): void;

    /** A mistake that does not stop the site: something was ignored. */
    public function warning(string $message): void;
}
