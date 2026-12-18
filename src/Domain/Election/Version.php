<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Election;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;

/**
 * The version of a copy of hexablock-core: major.minor.patch, with an optional alpha, beta or rc pre-release suffix
 * (1.0.0-beta.2, 1.0.0-rc1). Versions are ordered by version_compare().
 *
 * The suffix is restricted because version_compare() orders any other one oddly: it puts 1.0.0-1 after 1.0.0, and
 * reads 0.3 as older than 0.3.0. A version outside this form is refused, so that the election never rests on it.
 */
final readonly class Version
{
    private const string PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-(?:alpha|beta|rc)(?:\.?\d+)*)?\z/';

    private function __construct(
        public string $value,
        public int $major,
        public int $minor,
    ) {}

    /**
     * @throws InvalidCandidateException when the value is not a version of that form
     */
    public static function from(mixed $value): self
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value, $parts) !== 1) {
            throw InvalidCandidateException::version($value);
        }

        return new self($value, (int) $parts[1], (int) $parts[2]);
    }

    public function isNewerThan(self $other): bool
    {
        return version_compare($this->value, $other->value, '>');
    }

    /**
     * The versions this one is meant to be compatible with, as semantic versioning reads them: before 1.0.0 a minor
     * version may break (0.2.x and 0.3.x differ), from 1.0.0 on only a major version does (1.x and 2.x differ).
     */
    public function compatibilityLine(): string
    {
        return $this->major === 0 ? "0.{$this->minor}.x" : "{$this->major}.x";
    }
}
