<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Metadata;

/**
 * A partial `block.json`, to merge over the metadata of a block: from a file of the override chain, or from code.
 */
final readonly class MetadataPatch
{
    /**
     * @param  array<array-key, mixed>  $values  the keys of `block.json` to change, with the same syntax as the file
     * @param  string  $origin  where it comes from (a path, or the code that made it), named in the warnings
     */
    public function __construct(
        public array $values,
        public string $origin,
    ) {}
}
