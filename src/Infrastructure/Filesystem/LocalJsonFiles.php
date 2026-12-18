<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Filesystem;

use JsonException;
use Pollora\HexaBlock\Core\Domain\Contracts\JsonFiles;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableJsonFileException;

/**
 * Adapter: JSON files of the local filesystem.
 */
final class LocalJsonFiles implements JsonFiles
{
    public function decode(string $path): mixed
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw UnreadableJsonFileException::unreadable($path);
        }

        try {
            return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw UnreadableJsonFileException::malformed($path, $exception);
        }
    }
}
