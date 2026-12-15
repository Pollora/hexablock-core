<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidOverrideDirectoryException extends InvalidArgumentException
{
    public static function empty(): self
    {
        return new self('An override directory cannot be empty: give the absolute path of the directory that holds one folder per block.');
    }

    public static function name(string $name): self
    {
        return new self(sprintf('"%s" cannot be the name of the override directory of a theme: give a single folder name, such as "hexablock".', $name));
    }
}
