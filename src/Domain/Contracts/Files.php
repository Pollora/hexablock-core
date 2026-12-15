<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: what the engine asks of the filesystem.
 */
interface Files
{
    /** True when the path is a file the process can read. */
    public function exists(string $path): bool;
}
