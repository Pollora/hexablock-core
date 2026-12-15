<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidOverridableBlockException extends InvalidArgumentException
{
    public static function name(string $name): self
    {
        return new self(sprintf('"%s" is not a block name: expected namespace/name in lowercase, such as "hexablock/card".', $name));
    }

    public static function directory(string $name): self
    {
        return new self(sprintf('The block "%s" needs the directory of its own files.', $name));
    }
}
