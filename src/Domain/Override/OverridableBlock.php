<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Override;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;

/**
 * A block whose files can be overridden: its name and the directory of its own files, the last link of the chain.
 */
final readonly class OverridableBlock
{
    /** The namespace of the HexaBlock blocks, left out of the override directory of a block. */
    public const string DEFAULT_NAMESPACE = 'hexablock';

    public string $directory;

    /**
     * @throws InvalidOverridableBlockException when the name is not a block name or the directory is empty
     */
    public function __construct(
        public string $name,
        string $directory,
    ) {
        if (preg_match('~^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*\z~', $name) !== 1) {
            throw InvalidOverridableBlockException::name($name);
        }

        $directory = rtrim(trim($directory), '/\\');

        if ($directory === '') {
            throw InvalidOverridableBlockException::directory($name);
        }

        $this->directory = $directory;
    }

    /**
     * The directory of the block under an override directory: `card` for `hexablock/card`, `acme/card` for
     * `acme/card`, so two blocks of different namespaces never share their overrides.
     */
    public function overridePath(): string
    {
        [$namespace, $slug] = explode('/', $this->name, 2);

        return $namespace === self::DEFAULT_NAMESPACE ? $slug : $this->name;
    }
}
