<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Election\Version;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;

it('reads a version as major.minor.patch, with an optional alpha, beta or rc suffix', function (string $version): void {
    expect(Version::from($version)->value)->toBe($version);
})->with(['0.1.0', '0.10.3', '10.0.0', '1.0.0-alpha', '1.0.0-beta.2', '1.0.0-rc1', '1.0.0-rc.1.2']);

it('refuses any other form, which version_compare() would order oddly', function (mixed $version): void {
    expect(static fn (): Version => Version::from($version))->toThrow(InvalidCandidateException::class);
})->with([
    'no patch' => ['1.0'],
    'a v' => ['v1.0.0'],
    'a numeric suffix, placed after 1.0.0 by version_compare()' => ['1.0.0-1'],
    'another suffix' => ['1.0.0-dev'],
    'an upper case suffix' => ['1.0.0-RC1'],
    'build metadata' => ['1.0.0+build.5'],
    'a leading zero' => ['01.0.0'],
    'a fourth number' => ['1.0.0.1'],
    'spaces' => [' 1.0.0'],
    'a trailing new line' => ["1.0.0\n"],
    'empty' => [''],
    'not a string' => [100],
    'null' => [null],
]);

it('orders versions as version_compare() does', function (string $newer, string $older): void {
    expect(Version::from($newer)->isNewerThan(Version::from($older)))->toBeTrue()
        ->and(Version::from($older)->isNewerThan(Version::from($newer)))->toBeFalse();
})->with([
    ['0.10.0', '0.9.1'],
    ['1.0.0', '1.0.0-rc.2'],
    ['1.0.0-rc1', '1.0.0-beta.3'],
    ['1.0.0-beta', '1.0.0-alpha'],
    ['2.0.0', '1.99.99'],
]);

it('is not newer than itself', function (): void {
    expect(Version::from('0.3.0')->isNewerThan(Version::from('0.3.0')))->toBeFalse();
});

it('reads the compatibility line: the minor version before 1.0.0, the major one from 1.0.0 on', function (string $version, string $line): void {
    expect(Version::from($version)->compatibilityLine())->toBe($line);
})->with([
    ['0.2.0', '0.2.x'],
    ['0.3.4', '0.3.x'],
    ['0.3.0-beta.1', '0.3.x'],
    ['1.0.0', '1.x'],
    ['1.9.2', '1.x'],
    ['2.0.0-rc1', '2.x'],
]);
