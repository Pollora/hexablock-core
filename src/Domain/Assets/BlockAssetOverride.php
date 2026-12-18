<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Assets;

use Pollora\HexaBlock\Core\Domain\Override\ResolvedFile;

/**
 * A field of `block.json` whose file the override chain replaced: the file WordPress loads instead of the block's own.
 */
final readonly class BlockAssetOverride
{
    /**
     * @param  non-falsy-string  $block  the name of the block
     */
    public function __construct(
        public string $block,
        public BlockAssetField $field,
        public ResolvedFile $file,
    ) {}
}
