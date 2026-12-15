<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Override;

use Pollora\HexaBlock\Core\Domain\Contracts\OverrideCache;

/**
 * The cache of one request: what a layer resolved to is kept until the end of the request, and never longer.
 */
final class InMemoryOverrideCache implements OverrideCache
{
    /** @var array<string, list<array{path: string, source: string}>> */
    private array $entries = [];

    public function get(string $key): ?array
    {
        return $this->entries[$key] ?? null;
    }

    public function set(string $key, array $files): void
    {
        $this->entries[$key] = $files;
    }

    public function flush(): void
    {
        $this->entries = [];
    }
}
