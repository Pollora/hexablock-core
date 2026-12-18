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

    /**
     * No file of the block's override chain is a view, or a filter of the view chose none.
     */
    public static function forBlock(string $blockName): self
    {
        return new self(sprintf('The block "%s" has no view: no render file along its override chain, or a filter returned none.', $blockName));
    }
}
