<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Exceptions;

use InvalidArgumentException;

final class UnsupportedViewEngineException extends InvalidArgumentException
{
    /**
     * @param  list<string>  $extensions
     */
    public static function for(string $path, array $extensions): self
    {
        return new self(sprintf(
            'No view engine renders "%s". Registered extensions: %s. Register an engine for this extension, or rename the view.',
            $path,
            $extensions === [] ? 'none' : implode(', ', array_map(static fn (string $extension): string => '.'.$extension, $extensions)),
        ));
    }

    public static function invalidExtension(string $extension): self
    {
        return new self(sprintf('"%s" is not a file extension: give it without the leading dot, such as "php" or "blade.php".', $extension));
    }
}
