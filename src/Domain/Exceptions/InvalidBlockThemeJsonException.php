<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidBlockThemeJsonException extends InvalidArgumentException
{
    public static function blockName(string $name): self
    {
        return new self(sprintf('"%s" is not a block name: expected namespace/name in lowercase letters, digits and dashes, such as "hexablock/card".', $name));
    }

    public static function notAnObject(string $block): self
    {
        return new self(sprintf('The theme.json of the block "%s" must hold a JSON object.', $block));
    }

    public static function version(string $block): self
    {
        return new self(sprintf('The "version" of the theme.json of the block "%s" must be a positive integer, such as 3.', $block));
    }

    public static function section(string $block, string $section): self
    {
        return new self(sprintf('The "%s" of the theme.json of the block "%s" must be a JSON object.', $section, $block));
    }
}
