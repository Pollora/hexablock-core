<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;

/**
 * PCRE failed while reading the `<InnerBlocks />` tag of a view (a limit of PCRE reached): the view's HTML is kept as
 * it is, and the error is reported.
 */
final class UnreadableInnerBlocksTagException extends RuntimeException
{
    public static function because(string $pcreError): self
    {
        return new self(sprintf('The <InnerBlocks /> tag of the view could not be read: %s.', $pcreError));
    }
}
