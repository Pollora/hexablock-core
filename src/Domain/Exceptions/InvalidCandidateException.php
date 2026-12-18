<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

/**
 * A copy of hexablock-core enlisted for the version election with an entry the election cannot read.
 */
final class InvalidCandidateException extends InvalidArgumentException
{
    public static function notAnEntry(string $type): self
    {
        return new self(sprintf('An entry of the pollora/hexablock/candidates filter is a %s: expected an array with a "version" and a "boot" Closure. It is ignored.', $type));
    }

    public static function version(mixed $version): self
    {
        return new self(sprintf(
            'A copy of hexablock-core enlisted the version %s: expected major.minor.patch, with an optional -alpha, -beta or -rc suffix (0.3.0, 1.0.0-beta.1). It is ignored.',
            is_string($version) ? '"'.$version.'"' : get_debug_type($version),
        ));
    }

    public static function boot(string $version, mixed $boot): self
    {
        return new self(sprintf(
            'The copy %s of hexablock-core enlisted a "boot" that is a %s: expected a Closure. It is ignored.',
            $version,
            get_debug_type($boot),
        ));
    }
}
