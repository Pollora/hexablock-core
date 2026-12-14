<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidWordPressVersionException;

/**
 * A WordPress release, compared by its major and minor numbers: HexaBlock supports 6.8 and later, and turns on the
 * features of a later release (7.0+) only when the site runs it.
 */
final readonly class WordPressVersion
{
    /** The oldest release HexaBlock supports. */
    public const string MINIMUM = '6.8';

    private function __construct(
        public int $major,
        public int $minor,
        public int $patch,
    ) {}

    /**
     * Reads a version as WordPress writes it (`6.8`, `6.8.3`, `7.0-RC1`, `7.1-alpha-60123-src`).
     *
     * @throws InvalidWordPressVersionException when the string does not start with a major and a minor number
     */
    public static function fromString(string $version): self
    {
        if (preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?(?:-[0-9A-Za-z.-]+)?$/', trim($version), $matches) !== 1) {
            throw InvalidWordPressVersionException::for($version);
        }

        return new self((int) $matches[1], (int) $matches[2], (int) ($matches[3] ?? 0));
    }

    public static function minimum(): self
    {
        return self::fromString(self::MINIMUM);
    }

    /**
     * True when this release is the given one or a later one. A pre-release of 7.0 counts as 7.0: its features are
     * those the release will ship.
     */
    public function isAtLeast(self|string $other): bool
    {
        $other = is_string($other) ? self::fromString($other) : $other;

        return [$this->major, $this->minor, $this->patch] >= [$other->major, $other->minor, $other->patch];
    }

    public function isSupported(): bool
    {
        return $this->isAtLeast(self::minimum());
    }

    public function toString(): string
    {
        return "{$this->major}.{$this->minor}.{$this->patch}";
    }
}
