<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidWordPressVersionException extends InvalidArgumentException
{
    public static function for(string $version): self
    {
        return new self(sprintf('"%s" is not a WordPress version: expected major.minor[.patch], such as 6.8 or 7.0.1.', $version));
    }
}
