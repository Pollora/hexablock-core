<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Election;

/**
 * What the copy that won the election knows of it once it reads the entries itself: the copies found, which of them
 * runs, and the block directories of all.
 *
 * An entry is one call of a project's entry point. Two projects that share one copy (a Bedrock root install) enlist it
 * twice, with the same path: that is one copy, so copies() and the debug report count it once.
 */
final readonly class Election
{
    /**
     * @param  string  $running  the copy that runs (the one reading this), as Candidate::describe() names it
     * @param  list<Candidate>  $candidates  every valid entry, in the order they enlisted
     */
    public function __construct(
        public string $running,
        public array $candidates,
    ) {}

    /**
     * The block directories of every entry, the running copy's or not, each once, in the order they enlisted: the
     * winner registers the blocks of the copies that lost.
     *
     * @return list<string>
     */
    public function blockDirectories(): array
    {
        $directories = [];

        foreach ($this->candidates as $candidate) {
            foreach ($candidate->blockDirectories as $directory) {
                $directories[self::trim($directory)] = true;
            }
        }

        return array_map(strval(...), array_keys($directories));
    }

    /**
     * One entry per copy found on disk: entries that share a path are the same copy.
     *
     * @return list<Candidate>
     */
    public function copies(): array
    {
        $copies = [];

        foreach ($this->candidates as $index => $candidate) {
            $copies[$candidate->path === '' ? "#{$index}" : $candidate->path] ??= $candidate;
        }

        return array_values($copies);
    }

    public function isContested(): bool
    {
        return count($this->copies()) > 1;
    }

    /**
     * The compatibility lines of the copies (0.2.x, 0.3.x, 1.x), each once: more than one means the running copy may
     * break blocks written for another.
     *
     * @return list<string>
     */
    public function compatibilityLines(): array
    {
        return array_values(array_unique(array_map(static fn (Candidate $copy): string => $copy->version->compatibilityLine(), $this->copies())));
    }

    public function hasIncompatibleVersions(): bool
    {
        return count($this->compatibilityLines()) > 1;
    }

    public function report(): string
    {
        $copies = array_map(static fn (Candidate $copy): string => $copy->describe(), $this->copies());

        return sprintf(
            '%d copies of hexablock-core found: %s. One copy runs and registers the blocks of all: %s.',
            count($copies),
            implode(', ', $copies),
            $this->running,
        );
    }

    public function incompatibility(): string
    {
        return sprintf(
            'Copies of hexablock-core of incompatible versions are loaded (%s): %s runs, and blocks written for another version may break. Update the plugin or theme that ships the older copy.',
            implode(', ', $this->compatibilityLines()),
            $this->running,
        );
    }

    private static function trim(string $directory): string
    {
        $trimmed = rtrim($directory, '/\\');

        return $trimmed === '' ? $directory : $trimmed;
    }
}
