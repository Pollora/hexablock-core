<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use RuntimeException;

/**
 * A file belongs to a build (a Vite build) that cannot serve it: its manifest is missing or cannot be read. The file is
 * not served as it is either, since a build may have to process it first.
 */
final class UnavailableAssetBuildException extends RuntimeException
{
    public static function missingManifest(string $file, string $manifest): self
    {
        return new self(sprintf(
            '%s belongs to the Vite build of %s, which has no manifest and whose dev server is not running: run the build (vite build) or the dev server (vite).',
            $file,
            $manifest,
        ));
    }

    public static function invalidManifest(string $file, string $manifest): self
    {
        return new self(sprintf(
            '%s belongs to the Vite build whose manifest %s cannot be read as a Vite manifest: run the build again.',
            $file,
            $manifest,
        ));
    }
}
