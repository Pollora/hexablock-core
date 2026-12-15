<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Override;

/**
 * The file that one layer of a block uses, and where it comes from.
 */
final readonly class ResolvedFile
{
    public function __construct(
        public OverrideLayer $layer,
        public string $path,
        public OverrideSource $source,
    ) {}
}
