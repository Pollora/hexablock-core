<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use UnexpectedValueException;

final class InvalidOverrideFilterResultException extends UnexpectedValueException
{
    public static function for(string $filter, string $block, mixed $value): self
    {
        return new self(sprintf(
            'A callback of "%s" returned %s for the block "%s": return the path of a file, or null to use no file.',
            $filter,
            get_debug_type($value),
            $block,
        ));
    }
}
