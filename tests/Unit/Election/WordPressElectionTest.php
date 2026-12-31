<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Pollora\HexaBlock\Core\HexaBlock;
use Pollora\HexaBlock\Core\Infrastructure\Election\WordPressElection;

require_once __DIR__.'/ElectionDoubles.php';

const ELECTION_BLOCKS = __DIR__.'/../../Fixtures/projects';

/**
 * An entry as a copy of another version would put it on the hook, whose boot records the entries it receives.
 *
 * @param  ArrayObject<int, array{string, array<array-key, mixed>}>  $boots
 */
function enlist_entry(string $version, ArrayObject $boots, ?Throwable $failure = null): void
{
    WordPressElection::enlist([
        'version' => $version,
        'path' => "/copies/{$version}",
        'boot' => static function (array $entries) use ($version, $boots, $failure): void {
            $boots[] = [$version, $entries];

            if ($failure instanceof Throwable) {
                throw $failure;
            }
        },
    ]);
}

beforeEach(function (): void {
    wire_election_hooks();
    $this->boots = new ArrayObject;
    $this->messages = recording_messages();
    $this->election = new WordPressElection($this->messages);
});

it('calls the boot of the winner with the raw entries of every copy, once', function (): void {
    enlist_entry('0.2.0', $this->boots);
    enlist_entry('0.3.0', $this->boots);

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.3.0', '/copies/0.3.0');

    $winner = $this->election->elect();
    $again = (new WordPressElection($this->messages))->elect();

    expect($winner?->version->value)->toBe('0.3.0')
        ->and($again)->toBeNull()
        ->and($this->boots)->toHaveCount(1)
        ->and($this->boots[0][1])->toHaveCount(2)
        ->and(array_column($this->boots[0][1], 'version'))->toBe(['0.2.0', '0.3.0'])
        ->and($GLOBALS[WordPressElection::LOCK])->toBeTrue();
});

it('is not stopped by a third party that fires the elected action first', function (): void {
    enlist_entry('0.3.0', $this->boots);
    do_action('pollora/hexablock/elected', '9.9.9', '/somewhere');

    expect($this->election->elect()?->version->value)->toBe('0.3.0')
        ->and($this->boots)->toHaveCount(1);
});

it('fires the elected action only once a copy has started', function (): void {
    enlist_entry('0.3.0', $this->boots, new RuntimeException('broken'));

    Actions\expectDone('pollora/hexablock/elected')->never();

    expect($this->election->elect())->toBeNull();
});

it('starts the next copy in the order of the election when a boot throws, and says so', function (): void {
    enlist_entry('0.2.0', $this->boots);
    enlist_entry('0.3.0', $this->boots, new RuntimeException('a broken build'));
    enlist_entry('0.2.0', $this->boots);

    Actions\expectDone('pollora/hexablock/elected')->once()->with('0.2.0', '/copies/0.2.0');

    $winner = $this->election->elect();

    expect($winner?->version->value)->toBe('0.2.0')
        ->and(array_column($this->boots->getArrayCopy(), 0))->toBe(['0.3.0', '0.2.0'])
        ->and($this->messages->messages)->toBe([[
            'warning',
            'The copy 0.3.0 (/copies/0.3.0) of hexablock-core failed to start (RuntimeException: a broken build): the next most recent copy starts instead, if any.',
        ]]);
});

it('catches an error thrown by a boot, not only an exception', function (): void {
    enlist_entry('0.3.0', $this->boots, new TypeError('wrong type'));
    enlist_entry('0.2.0', $this->boots);

    expect($this->election->elect()?->version->value)->toBe('0.2.0')
        ->and($this->messages->messages[0][1])->toContain('(TypeError: wrong type)');
});

it('refuses an entry whose boot is not a Closure, whatever its version', function (): void {
    enlist_entry('0.2.0', $this->boots);
    add_filter('pollora/hexablock/candidates', fn (array $entries): array => [...$entries, ['version' => '99.0.0', 'boot' => 'phpinfo']]);

    expect($this->election->elect()?->version->value)->toBe('0.2.0')
        ->and($this->boots)->toHaveCount(1);
});

it('says so when no entry can start', function (): void {
    add_filter('pollora/hexablock/candidates', fn (array $entries): array => [...$entries, ['version' => '99.0.0', 'boot' => 'phpinfo'], ['version' => 'next']]);

    expect($this->election->elect())->toBeNull()
        ->and($this->messages->messages)->toHaveCount(1)
        ->and($this->messages->messages[0][1])->toStartWith('No copy of hexablock-core can start: ')->toContain('99.0.0')->toContain('"next"');
});

it('starts no copy, without failing, and says so, when the filter returns something other than an array', function (mixed $result): void {
    enlist_entry('0.3.0', $this->boots);
    add_filter('pollora/hexablock/candidates', fn (): mixed => $result, 20);

    expect($this->election->elect())->toBeNull()
        ->and($this->boots)->toHaveCount(0)
        ->and($this->messages->messages)->toBe([[
            'warning',
            'The pollora/hexablock/candidates filter returned a '.get_debug_type($result).' instead of the list of copies: no copy of hexablock-core starts. A callback of that filter must return the array it receives.',
        ]]);
})->with([
    'null' => [null],
    'a string' => ['oops'],
    'false' => [false],
]);

it('says nothing about a filter that returns something other than an array without WP_DEBUG', function (): void {
    enlist_entry('0.3.0', $this->boots);
    add_filter('pollora/hexablock/candidates', fn (): mixed => null, 20);

    WordPressElection::run();

    expect($this->boots)->toHaveCount(0)
        ->and(wp_hook('admin_notices')->callbacks)->toBe([]);
});

it('loses the copies enlisted before a third-party callback that returns something other than an array (known limit)', function (): void {
    enlist_entry('0.3.0', $this->boots);
    add_filter('pollora/hexablock/candidates', fn (): mixed => null);
    enlist_entry('0.2.0', $this->boots);

    expect($this->election->elect()?->version->value)->toBe('0.2.0')
        ->and(array_column($this->boots[0][1], 'version'))->toBe(['0.2.0']);
});

it('lets a third-party callback change the list, as a filter', function (): void {
    enlist_entry('0.3.0', $this->boots);
    enlist_entry('0.2.0', $this->boots);
    add_filter('pollora/hexablock/candidates', fn (array $entries): array => array_slice($entries, 1), 5);

    // priority 5 runs before the copies' callbacks (10): it removes nothing yet
    expect($this->election->elect()?->version->value)->toBe('0.3.0');
});

it('runs callbacks of the filter by priority', function (): void {
    add_filter('pollora/hexablock/candidates', fn (array $entries): array => array_filter($entries, static fn (array $entry): bool => $entry['version'] !== '0.3.0'), 20);
    enlist_entry('0.3.0', $this->boots);
    enlist_entry('0.2.0', $this->boots);

    expect($this->election->elect()?->version->value)->toBe('0.2.0');
});

it('elects nothing when no copy enlisted', function (): void {
    expect($this->election->elect())->toBeNull()
        ->and($this->messages->messages)->toBe([]);
});

it('hooks one elector per copy late on after_setup_theme', function (): void {
    enlist_entry('0.2.0', $this->boots);
    enlist_entry('0.3.0', $this->boots);

    expect(wp_hook('after_setup_theme')->callbacks)->toBe([PHP_INT_MAX - 1000 => [['function' => [WordPressElection::class, 'run'], 'accepted_args' => 0]]]);
});

it('counts a copy enlisted from an earlier after_setup_theme callback, at the election', function (): void {
    enlist_entry('0.2.0', $this->boots);
    add_to_hook('after_setup_theme', fn () => enlist_entry('0.3.0', $this->boots), 10, 0);

    fire_hook('after_setup_theme');

    expect(array_column($this->boots->getArrayCopy(), 0))->toBe(['0.3.0'])
        ->and($this->boots[0][1])->toHaveCount(2);
});

it('waits for the election priority when copies enlist from after_setup_theme callbacks before it', function (): void {
    add_to_hook('after_setup_theme', fn () => enlist_entry('0.2.0', $this->boots), 10, 0);
    add_to_hook('after_setup_theme', fn () => enlist_entry('0.3.0', $this->boots), 20, 0);

    fire_hook('after_setup_theme');

    expect(array_column($this->boots->getArrayCopy(), 0))->toBe(['0.3.0'])
        ->and(array_column($this->boots[0][1], 'version'))->toBe(['0.2.0', '0.3.0']);
});

it('elects at once a copy enlisted during after_setup_theme past the election priority, before any election', function (int $priority): void {
    add_to_hook('after_setup_theme', fn () => enlist_entry('0.3.0', $this->boots), $priority, 0);

    fire_hook('after_setup_theme');

    expect(array_column($this->boots->getArrayCopy(), 0))->toBe(['0.3.0'])
        ->and($GLOBALS[WordPressElection::LOCK])->toBeTrue();
})->with([
    'at the election priority' => [PHP_INT_MAX - 1000],
    'after it' => [PHP_INT_MAX],
]);

it('elects at once a copy enlisted after after_setup_theme, before any election', function (): void {
    fire_hook('after_setup_theme');

    enlist_entry('0.3.0', $this->boots);

    expect($this->boots)->toHaveCount(1)
        ->and(wp_hook('after_setup_theme')->callbacks)->toBe([]);
});

it('waits for after_setup_theme when a copy enlists before it', function (): void {
    enlist_entry('0.3.0', $this->boots);

    expect($this->boots)->toHaveCount(0);
});

it('ignores a copy enlisted after the election', function (): void {
    enlist_entry('0.2.0', $this->boots);
    fire_hook('after_setup_theme');
    enlist_entry('0.3.0', $this->boots);

    expect(array_column($this->boots->getArrayCopy(), 0))->toBe(['0.2.0']);
});

it('registers the blocks at once when the winner starts after init', function (): void {
    fire_hook('after_setup_theme');
    fire_hook('init');

    HexaBlock::register(ELECTION_BLOCKS.'/plugin/blocks');

    expect(registered_blocks())->toBe(['hexablock-test/plugin-note'])
        ->and(wp_hook('init')->callbacks)->toBe([]);
});

it('registers the blocks on init when the winner starts before it', function (): void {
    HexaBlock::register(ELECTION_BLOCKS.'/plugin/blocks');
    fire_hook('after_setup_theme');

    expect(registered_blocks())->toBe([]);

    fire_hook('init');

    expect(registered_blocks())->toBe(['hexablock-test/plugin-note']);
});
