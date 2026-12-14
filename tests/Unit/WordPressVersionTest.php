<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidWordPressVersionException;
use Pollora\HexaBlock\Core\Domain\WordPressVersion;

it('reads the versions WordPress writes', function (string $written, string $read): void {
    expect(WordPressVersion::fromString($written)->toString())->toBe($read);
})->with([
    'major.minor' => ['6.8', '6.8.0'],
    'major.minor.patch' => ['6.9.12', '6.9.12'],
    'release candidate' => ['7.0-RC1', '7.0.0'],
    'nightly' => ['7.3-alpha-61234-src', '7.3.0'],
    'surrounding spaces' => [' 7.2 ', '7.2.0'],
]);

it('refuses what is not a version', function (string $written): void {
    WordPressVersion::fromString($written);
})->with(['', '7', 'latest', 'v7.0', '7.0.1.2', '7.x'])->throws(InvalidWordPressVersionException::class);

it('compares releases by major, minor and patch', function (string $version, string $other, bool $atLeast): void {
    expect(WordPressVersion::fromString($version)->isAtLeast($other))->toBe($atLeast)
        ->and(WordPressVersion::fromString($version)->isAtLeast(WordPressVersion::fromString($other)))->toBe($atLeast);
})->with([
    'same release' => ['7.0', '7.0', true],
    'later patch' => ['6.8.1', '6.8', true],
    'earlier patch' => ['6.8', '6.8.1', false],
    'later minor' => ['6.10', '6.9', true],
    'earlier major' => ['6.9', '7.0', false],
    'later major' => ['7.0', '6.9.12', true],
    'pre-release of the release' => ['7.0-beta2', '7.0', true],
]);

it('supports WordPress 6.8 and later only', function (string $version, bool $supported): void {
    expect(WordPressVersion::fromString($version)->isSupported())->toBe($supported);
})->with([
    ['6.7.2', false],
    ['6.8', true],
    ['7.2', true],
]);

it('names 6.8 as the minimum', function (): void {
    expect(WordPressVersion::minimum()->toString())->toBe('6.8.0');
});
