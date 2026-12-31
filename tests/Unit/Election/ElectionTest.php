<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Election\Candidate;
use Pollora\HexaBlock\Core\Domain\Election\Election;
use Pollora\HexaBlock\Core\Domain\Election\Version;

function entry_at(string $version, string $path = '', array $directories = []): Candidate
{
    return new Candidate(Version::from($version), static function (array $entries): void {}, $path, $directories);
}

it('hands the winner the block directories of every copy, each once, in the order they enlisted', function (): void {
    $election = new Election('0.3.0 (/theme)', [
        entry_at('0.2.0', '/plugin', ['/plugin/blocks']),
        entry_at('0.3.0', '/theme', ['/theme/blocks/', '/plugin/blocks']),
    ]);

    expect($election->blockDirectories())->toBe(['/plugin/blocks', '/theme/blocks']);
});

it('keeps the root directory as it is', function (): void {
    expect((new Election('0.3.0', [entry_at('0.3.0', '', ['/'])]))->blockDirectories())->toBe(['/']);
});

it('counts entries that share a path as one copy', function (): void {
    // Bedrock: one root copy, enlisted by a plugin and by the theme
    $election = new Election('0.3.0 (/vendor/hexablock-core)', [entry_at('0.3.0', '/vendor/hexablock-core', ['/plugin/blocks']), entry_at('0.3.0', '/vendor/hexablock-core', ['/theme/blocks'])]);

    expect($election->copies())->toHaveCount(1)
        ->and($election->isContested())->toBeFalse()
        ->and($election->blockDirectories())->toBe(['/plugin/blocks', '/theme/blocks']);
});

it('counts entries without a path as copies of their own', function (): void {
    expect((new Election('0.3.0', [entry_at('0.3.0'), entry_at('0.3.0')]))->isContested())->toBeTrue();
});

it('reports the copies found and the one that runs', function (): void {
    $election = new Election('0.3.0 (/theme/vendor/hexablock-core)', [entry_at('0.2.0', '/plugin/vendor/hexablock-core'), entry_at('0.3.0', '/theme/vendor/hexablock-core')]);

    expect($election->isContested())->toBeTrue()
        ->and($election->report())->toBe('2 copies of hexablock-core found: 0.2.0 (/plugin/vendor/hexablock-core), 0.3.0 (/theme/vendor/hexablock-core). One copy runs and registers the blocks of all: 0.3.0 (/theme/vendor/hexablock-core).');
});

it('flags copies of incompatible versions: a minor version before 1.0.0, a major version from 1.0.0 on', function (array $versions, ?string $lines): void {
    $election = new Election('x', array_map(static fn (string $version): Candidate => entry_at($version, "/copies/{$version}"), $versions));

    expect($election->hasIncompatibleVersions())->toBe($lines !== null);

    if ($lines !== null) {
        expect($election->incompatibility())->toContain("({$lines})")->toContain(': x runs');
    }
})->with([
    '0.3.0 and 0.3.4' => [['0.3.0', '0.3.4'], null],
    '0.2.0 and 0.3.0' => [['0.2.0', '0.3.0'], '0.2.x, 0.3.x'],
    '1.2.0 and 1.4.1' => [['1.2.0', '1.4.1'], null],
    '1.4.1 and 2.0.0' => [['1.4.1', '2.0.0'], '1.x, 2.x'],
    '0.9.0 and 1.0.0' => [['0.9.0', '1.0.0'], '0.9.x, 1.x'],
]);
