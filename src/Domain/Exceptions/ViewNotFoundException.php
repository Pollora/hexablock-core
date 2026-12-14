<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;

final class ViewNotFoundException extends RuntimeException
{
    public static function at(string $path): self
    {
        return new self(sprintf('The view "%s" does not exist or cannot be read.', $path));
    }
}
