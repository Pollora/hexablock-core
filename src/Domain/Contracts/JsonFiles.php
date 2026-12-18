<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableJsonFileException;

/**
 * Port: reads JSON files.
 */
interface JsonFiles
{
    /**
     * The decoded content of the file, JSON objects as associative arrays.
     *
     * @throws UnreadableJsonFileException when the file cannot be read or is not valid JSON
     */
    public function decode(string $path): mixed;
}
