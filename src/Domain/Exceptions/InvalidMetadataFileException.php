<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;
use Throwable;

final class InvalidMetadataFileException extends RuntimeException
{
    public static function unreadable(string $path): self
    {
        return new self(sprintf('The metadata override "%s" cannot be read: it is ignored.', $path));
    }

    public static function invalid(string $path, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('The metadata override "%s" does not hold a JSON object: it is ignored.', $path),
            0,
            $previous,
        );
    }
}
