<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Election\WinnerStartup;

require_once __DIR__.'/ElectionDoubles.php';

function raw_entry(string $version, string $path, array $directories = []): array
{
    return ['version' => $version, 'path' => $path, 'block_directories' => $directories, 'boot' => static function (array $entries): void {}];
}

it('reads the raw entries itself and returns the block directories of every copy', function (): void {
    $messages = recording_messages();

    $election = (new WinnerStartup($messages))->read([raw_entry('0.3.0', '/theme', ['/theme/blocks']), raw_entry('0.3.0', '/theme', ['/plugin/blocks'])], '0.3.0 (/theme)');

    expect($election->blockDirectories())->toBe(['/theme/blocks', '/plugin/blocks'])
        ->and($messages->messages)->toBe([]);
});

it('lists the copies found and the one that runs, when there are several', function (): void {
    $messages = recording_messages();

    (new WinnerStartup($messages))->read([raw_entry('0.3.0', '/plugin'), raw_entry('0.3.4', '/theme')], '0.3.4 (/theme)');

    expect($messages->messages)->toBe([
        ['info', '2 copies of hexablock-core found: 0.3.0 (/plugin), 0.3.4 (/theme). One copy runs and registers the blocks of all: 0.3.4 (/theme).'],
    ]);
});

it('warns when the copies are of incompatible versions', function (): void {
    $messages = recording_messages();

    (new WinnerStartup($messages))->read([raw_entry('0.2.0', '/plugin'), raw_entry('0.3.0', '/theme')], '0.3.0 (/theme)');

    expect($messages->messages)->toHaveCount(2)
        ->and($messages->messages[1][0])->toBe('warning')
        ->and($messages->messages[1][1])->toContain('incompatible versions are loaded (0.2.x, 0.3.x): 0.3.0 (/theme) runs');
});

it('warns about each entry it cannot read, and about block directories given in another form', function (): void {
    $messages = recording_messages();

    $election = (new WinnerStartup($messages))->read([
        'not an entry',
        ['version' => '99.0.0', 'boot' => 'phpinfo'],
        ['version' => '1.0', 'boot' => static function (): void {}],
        ['version' => '0.3.0', 'path' => '/theme', 'block_directories' => '/theme/blocks', 'boot' => static function (): void {}],
    ], '0.3.0 (/theme)');

    expect(array_column($messages->messages, 0))->toBe(['warning', 'warning', 'warning', 'warning'])
        ->and($messages->messages[0][1])->toContain('is a string')
        ->and($messages->messages[1][1])->toContain('a "boot" that is a string')
        ->and($messages->messages[2][1])->toContain('the version "1.0"')
        ->and($messages->messages[3][1])->toContain('block directories as a string')
        ->and($election->candidates)->toHaveCount(1);
});
