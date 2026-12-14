<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

final class InvalidViewVariableException extends InvalidArgumentException
{
    public static function notAName(string $name): self
    {
        return new self(sprintf('"%s" cannot be a view variable: a key of the block context must be a PHP variable name, such as "posts" or "menuItems".', $name));
    }

    public static function reserved(string $name): self
    {
        return new self(sprintf('"%s" is a variable every view receives (%s): give the block context another key.', $name, implode(', ', ViewContext::RESERVED)));
    }

    public static function internal(string $name): self
    {
        return new self(sprintf('"%s" starts with "__", which the view engines keep for themselves: give the block context another key.', $name));
    }
}
