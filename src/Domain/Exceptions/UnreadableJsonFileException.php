<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;
use Throwable;

final class UnreadableJsonFileException extends RuntimeException
{
    public static function unreadable(string $path): self
    {
        return new self(sprintf('%s cannot be read.', $path));
    }

    public static function malformed(string $path, Throwable $previous): self
    {
        return new self(sprintf('%s is not valid JSON: %s.', $path, $previous->getMessage()), 0, $previous);
    }
}
