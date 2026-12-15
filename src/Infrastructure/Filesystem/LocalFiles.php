<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Filesystem;

use Pollora\HexaBlock\Core\Domain\Contracts\Files;

/**
 * Adapter: the local filesystem.
 */
final class LocalFiles implements Files
{
    public function exists(string $path): bool
    {
        return is_file($path) && is_readable($path);
    }
}
