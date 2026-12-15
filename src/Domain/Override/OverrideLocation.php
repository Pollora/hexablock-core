<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Override;

/**
 * A directory of the override chain, for one block.
 */
final readonly class OverrideLocation
{
    public function __construct(
        public string $directory,
        public OverrideSource $source,
    ) {}
}
