<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Metadata;

/**
 * The metadata of a block once every patch is merged, and what was left out on the way.
 */
final readonly class MergedMetadata
{
    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  list<string>  $warnings  one sentence per thing a patch asked and did not get, for debug mode
     * @param  list<array<array-key, mixed>>  $pendingVariations  when the block gives its variations as a PHP file
     *                                                            (`"variations": "file:./variations.php"`), the items
     *                                                            the patches asked for, to merge into the list that
     *                                                            file returns ({@see MetadataMerger::mergeVariations()})
     */
    public function __construct(
        public array $metadata,
        public array $warnings = [],
        public array $pendingVariations = [],
    ) {}
}
