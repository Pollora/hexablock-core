<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidMetadataFileException;

/**
 * Port: reads the partial `block.json` files found along the override chain.
 */
interface MetadataFiles
{
    /**
     * @return array<array-key, mixed> the object the file holds
     *
     * @throws InvalidMetadataFileException when the file cannot be read or does not hold a JSON object
     */
    public function read(string $path): array;
}
