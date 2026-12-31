<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Election\Candidate;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;

it('reads the entry a copy puts on the hook, and leaves the keys it does not know alone', function (): void {
    $booted = null;
    $candidate = Candidate::fromEntry([
        'version' => '0.3.0',
        'path' => '/theme/vendor/hexablock-core',
        'block_directories' => ['/theme/blocks'],
        'boot' => static function (array $entries) use (&$booted): void {
            $booted = $entries;
        },
        'added_by_a_later_version' => true,
    ]);

    ($candidate->boot)(['raw entries']);

    expect($candidate->version->value)->toBe('0.3.0')
        ->and($candidate->path)->toBe('/theme/vendor/hexablock-core')
        ->and($candidate->blockDirectories)->toBe(['/theme/blocks'])
        ->and($candidate->problems)->toBe([])
        ->and($candidate->describe())->toBe('0.3.0 (/theme/vendor/hexablock-core)')
        ->and($booted)->toBe(['raw entries']);
});

it('needs only a version and a boot Closure', function (): void {
    $candidate = Candidate::fromEntry(['version' => '1.0.0-beta.1', 'boot' => static function (array $entries): void {}]);

    expect($candidate->path)->toBe('')
        ->and($candidate->blockDirectories)->toBe([])
        ->and($candidate->describe())->toBe('1.0.0-beta.1');
});

it('refuses an entry the election cannot read', function (mixed $entry, string $message): void {
    expect(static fn (): Candidate => Candidate::fromEntry($entry))
        ->toThrow(InvalidCandidateException::class, $message);
})->with([
    'not an array' => ['0.3.0', 'is a string'],
    'no version' => [['boot' => static function (): void {}], 'the version null'],
    'a version without patch' => [['version' => '0.3', 'boot' => static function (): void {}], 'the version "0.3"'],
    'a version with a v' => [['version' => 'v0.3.0', 'boot' => static function (): void {}], 'the version "v0.3.0"'],
    'a numeric suffix' => [['version' => '1.0.0-1', 'boot' => static function (): void {}], 'the version "1.0.0-1"'],
    'no boot' => [['version' => '0.3.0'], 'a "boot" that is a null'],
    'a function name as boot' => [['version' => '99.0.0', 'boot' => 'phpinfo'], 'a "boot" that is a string'],
    'an array callable as boot' => [['version' => '99.0.0', 'boot' => [new ArrayObject, 'count']], 'a "boot" that is a array'],
    'an invokable object as boot' => [['version' => '99.0.0', 'boot' => new class
    {
        public function __invoke(): void {}
    }], 'a "boot" that is a class@anonymous'],
]);

it('ignores block directories given in another form, and says what it ignored', function (mixed $directories, array $kept, string $problem): void {
    $candidate = Candidate::fromEntry(['version' => '0.3.0', 'path' => '/theme', 'boot' => static function (): void {}, 'block_directories' => $directories]);

    expect($candidate->blockDirectories)->toBe($kept)
        ->and($candidate->problems)->toHaveCount(1)
        ->and($candidate->problems[0])->toContain('0.3.0 (/theme)')->toContain($problem);
})->with([
    'a string' => ['/theme/blocks', [], 'as a string, not a list of paths'],
    'non-string items' => [['/theme/blocks', 42, null], ['/theme/blocks'], 'gave 2 block directories that are not strings'],
]);

it('ignores a path that is not a string', function (): void {
    expect(Candidate::fromEntry(['version' => '0.3.0', 'path' => 42, 'boot' => static function (): void {}])->path)->toBe('');
});
