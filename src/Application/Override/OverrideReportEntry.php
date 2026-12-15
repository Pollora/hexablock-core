<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Override;

use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\ResolvedFile;

/**
 * One layer of one block in an {@see OverrideReport}.
 */
final readonly class OverrideReportEntry
{
    /**
     * @param  ResolvedFile|null  $winner  the file the layer uses, null when it has none
     * @param  list<ResolvedFile>  $shadowed  the files of the chain the winner hides, in the order of the chain
     */
    public function __construct(
        public string $block,
        public OverrideLayer $layer,
        public ?ResolvedFile $winner,
        public array $shadowed,
    ) {}
}
