<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Filesystem;

use JsonException;
use Pollora\HexaBlock\Core\Domain\Contracts\MetadataFiles;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidMetadataFileException;

/**
 * Adapter: the partial `block.json` files of the local filesystem.
 */
final class LocalMetadataFiles implements MetadataFiles
{
    public function read(string $path): array
    {
        $json = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($json === false) {
            throw InvalidMetadataFileException::unreadable($path);
        }

        try {
            $metadata = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidMetadataFileException::invalid($path, $exception);
        }

        // `{}` decodes to an empty array, a top-level list (`[...]`) is not a block.json.
        if (! is_array($metadata) || ($metadata !== [] && array_is_list($metadata))) {
            throw InvalidMetadataFileException::invalid($path);
        }

        return $metadata;
    }
}
