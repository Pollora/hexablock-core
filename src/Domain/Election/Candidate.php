<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Election;

use Closure;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;

/**
 * One copy of hexablock-core enlisted for the version election, read from the entry its project put on the
 * `pollora/hexablock/candidates` filter.
 *
 * Copies share no class (each is renamed by its own build, see hexablock#8), so they speak through that array, and
 * the copy that runs the election may be older than the one that wins. The array is a contract that only grows:
 * - `version` (string) and `boot` (a Closure) are required, and their meaning never changes: the elector reads them
 *   alone, picks the winner and calls its boot with the raw entries of every copy;
 * - every other key is read by the winner, with its own code: `path` (string), `block_directories` (list of
 *   strings), and whatever a later version adds. A key this version does not know is left alone.
 */
final readonly class Candidate
{
    /**
     * @param  Closure(array<array-key, mixed>): void  $boot  starts this copy with the raw entries of every copy
     * @param  list<string>  $blockDirectories
     * @param  list<string>  $problems  what was wrong in the optional keys of the entry, ignored on the way
     */
    public function __construct(
        public Version $version,
        public Closure $boot,
        public string $path = '',
        public array $blockDirectories = [],
        public array $problems = [],
    ) {}

    /**
     * Reads the entry a copy put on the hook.
     *
     * @throws InvalidCandidateException when the entry has no valid version or no Closure boot
     */
    public static function fromEntry(mixed $entry): self
    {
        if (! is_array($entry)) {
            throw InvalidCandidateException::notAnEntry(get_debug_type($entry));
        }

        $version = Version::from($entry['version'] ?? null);
        $boot = $entry['boot'] ?? null;

        if (! $boot instanceof Closure) {
            throw InvalidCandidateException::boot($version->value, $boot);
        }

        $path = $entry['path'] ?? '';
        $path = is_string($path) ? $path : '';
        $label = $path === '' ? $version->value : "{$version->value} ({$path})";
        $directories = $entry['block_directories'] ?? [];
        $problems = [];

        if (! is_array($directories)) {
            $problems[] = sprintf('The copy %s of hexablock-core gave its block directories as a %s, not a list of paths: they are ignored.', $label, get_debug_type($directories));
            $directories = [];
        }

        $strings = array_values(array_filter($directories, is_string(...)));

        if (count($strings) !== count($directories)) {
            $problems[] = sprintf('The copy %s of hexablock-core gave %d block directories that are not strings: they are ignored.', $label, count($directories) - count($strings));
        }

        return new self($version, $boot, $path, $strings, $problems);
    }

    public function describe(): string
    {
        return $this->path === '' ? $this->version->value : "{$this->version->value} ({$this->path})";
    }
}
