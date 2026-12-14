<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;
use Throwable;

final class ViewRenderingException extends RuntimeException
{
    public static function in(string $path, Throwable $previous): self
    {
        return new self(sprintf('The view "%s" failed: %s', $path, $previous->getMessage()), 0, $previous);
    }
}
