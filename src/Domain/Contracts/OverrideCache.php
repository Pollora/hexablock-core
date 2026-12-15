<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: where the files found along the override chain are kept, so that a request looks each layer up once.
 *
 * Entries are plain arrays of strings, which any object cache can serialize. Their key already holds every directory
 * of the chain, so a change of theme or of registered directory never reads a stale entry; a file added to or removed
 * from a directory is seen once the cache is flushed.
 */
interface OverrideCache
{
    /**
     * @return list<array{path: string, source: string}>|null null when the key is not cached
     */
    public function get(string $key): ?array;

    /**
     * @param  list<array{path: string, source: string}>  $files  the files found, in the order of the chain; empty when none
     */
    public function set(string $key, array $files): void;

    public function flush(): void;
}
