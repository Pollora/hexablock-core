<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\OverrideCache;

/**
 * Adapter: the object cache of WordPress, in the `hexablock` group. Without a persistent object cache it lasts for the
 * request; with one (Redis, Memcached), the files found are kept across requests, for an hour by default.
 *
 * Every key carries the `last_changed` value of the group, as WordPress core does for its query caches: flushing
 * renews that value, so every entry written before is never read again, on any object cache, even one that cannot
 * flush a single group. The expiration bounds how long an override file added or removed on disk without a flush
 * (a deployment, say) goes unseen.
 */
final class ObjectCacheOverrideCache implements OverrideCache
{
    public const string GROUP = 'hexablock';

    /** One hour: how long an entry lives in a persistent object cache by default. */
    public const int DEFAULT_EXPIRATION = 3600;

    /**
     * @param  int  $expiration  seconds an entry lives in a persistent cache, 0 for no limit (then flush after each
     *                           deployment that adds or removes an override file)
     */
    public function __construct(private readonly int $expiration = self::DEFAULT_EXPIRATION) {}

    public function get(string $key): ?array
    {
        // Entries are arrays: the false of a miss is never one.
        $value = wp_cache_get($this->versioned($key), self::GROUP);

        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $files = [];

        foreach ($value as $file) {
            if (! is_array($file) || ! is_string($file['path'] ?? null) || ! is_string($file['source'] ?? null)) {
                return null; // Not an entry this adapter wrote: treat it as a miss.
            }

            $files[] = ['path' => $file['path'], 'source' => $file['source']];
        }

        return $files;
    }

    public function set(string $key, array $files): void
    {
        wp_cache_set($this->versioned($key), $files, self::GROUP, $this->expiration);
    }

    /**
     * Makes every entry written so far unreachable by renewing `last_changed`, then frees the group's memory when the
     * object cache can flush one group.
     */
    public function flush(): void
    {
        wp_cache_set_last_changed(self::GROUP);

        if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
            wp_cache_flush_group(self::GROUP);
        }
    }

    private function versioned(string $key): string
    {
        return $key.':'.wp_cache_get_last_changed(self::GROUP);
    }
}
