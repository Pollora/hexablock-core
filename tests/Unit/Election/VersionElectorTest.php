<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Election\VersionElector;
use Pollora\HexaBlock\Core\Domain\Election\Candidate;
use Pollora\HexaBlock\Core\Domain\Election\Version;

function candidate_at(string $version, string $path = '', array $directories = []): Candidate
{
    return new Candidate(Version::from($version), static function (array $entries): void {}, $path, $directories);
}

/**
 * @return list<string>
 */
function ranked(Candidate ...$candidates): array
{
    return array_map(static fn (Candidate $candidate): string => $candidate->describe(), (new VersionElector)->rank(array_values($candidates)));
}

it('ranks the most recent copy first, whatever the order they enlisted in', function (array $versions, string $expected): void {
    $candidates = array_map(static fn (string $version): Candidate => candidate_at($version), $versions);

    expect(ranked(...$candidates)[0])->toBe($expected);
})->with([
    'newest last' => [['0.2.0', '0.3.0'], '0.3.0'],
    'newest first' => [['0.3.0', '0.2.0'], '0.3.0'],
    'newest in the middle' => [['0.2.0', '0.10.0', '0.9.1'], '0.10.0'],
    'a release beats its pre-release' => [['1.0.0-beta.2', '1.0.0'], '1.0.0'],
    'a newer major wins' => [['2.0.0', '1.9.9'], '2.0.0'],
]);

it('keeps the order they enlisted in among copies of the same version, for the winner and the fallbacks', function (): void {
    expect(ranked(candidate_at('0.3.0', '/plugin'), candidate_at('0.2.0', '/old'), candidate_at('0.3.0', '/theme'), candidate_at('0.3.0', '/mu')))
        ->toBe(['0.3.0 (/plugin)', '0.3.0 (/theme)', '0.3.0 (/mu)', '0.2.0 (/old)']);
});

it('ranks nothing when no copy enlisted', function (): void {
    expect((new VersionElector)->rank([]))->toBe([]);
});
