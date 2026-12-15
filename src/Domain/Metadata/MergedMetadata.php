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
     */
    public function __construct(
        public array $metadata,
        public array $warnings = [],
    ) {}
}
