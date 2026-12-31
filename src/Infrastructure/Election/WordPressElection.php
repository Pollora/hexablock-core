<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Election;

use Pollora\HexaBlock\Core\Application\Election\VersionElector;
use Pollora\HexaBlock\Core\Domain\Contracts\DebugMessages;
use Pollora\HexaBlock\Core\Domain\Election\Candidate;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;
use Throwable;
use WP_Hook;

/**
 * Runs the version election between the copies of hexablock-core a site loads, through WordPress only.
 *
 * Each copy enlists on the `pollora/hexablock/candidates` filter, whose name no renaming changes, and hooks its own
 * elector late on `after_setup_theme`: after the plugins and the theme's functions.php have loaded, before `init`
 * registers blocks. The first elector to run takes the lock, ranks the copies by version alone and calls the boot of
 * the first with the raw entries of every copy; the electors of the other copies find the lock taken and do nothing.
 *
 * Everything an elector relies on is part of the contract between copies, older and newer, and never changes: the
 * two hook names, the priority, the lock and the `version` and `boot` keys of an entry.
 */
final class WordPressElection
{
    /** The filter every copy enlists on: a list of entries, see Candidate. */
    public const string CANDIDATES_HOOK = 'pollora/hexablock/candidates';

    /** Fired once per request, after a copy has started, with its version and its path. */
    public const string ELECTED_HOOK = 'pollora/hexablock/elected';

    /** Late on after_setup_theme, so that a theme enlisting from an after_setup_theme callback is counted. */
    public const int PRIORITY = PHP_INT_MAX - 1000;

    /**
     * The key of $GLOBALS an elector sets when it runs the election, so that it runs once per request. A key of its
     * own, and not did_action() of the elected hook, so that no third party can fire it and stop the election; its
     * name is versioned, should the election itself ever have to change.
     */
    public const string LOCK = 'pollora_hexablock_election_v1';

    public function __construct(
        private readonly DebugMessages $messages,
        private readonly VersionElector $elector = new VersionElector,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(AdminDebugMessages::fromEnvironment());
    }

    /**
     * Puts a copy's entry on the hook and makes sure the election runs: on after_setup_theme, or at once when that
     * moment has passed. Enlisting after the election has run is too late: the entry is ignored, with a debug message.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function enlist(array $entry): void
    {
        // not static: Brain Monkey, which the unit tests use for WordPress hooks, binds the closures it is given
        add_filter(self::CANDIDATES_HOOK, fn (mixed $entries): array => [...(is_array($entries) ? $entries : []), $entry]);

        if (self::hasRun()) {
            AdminDebugMessages::fromEnvironment()->warning(sprintf(
                'A copy of hexablock-core enlisted after the election, which runs on after_setup_theme: it is ignored, and its blocks are not registered. Call the entry point from the main file of the plugin or from functions.php (%s).',
                is_string($entry['path'] ?? null) ? $entry['path'] : 'unknown path',
            ));

            return;
        }

        if (self::electionTimeHasPassed()) {
            self::run();

            return;
        }

        if (has_action('after_setup_theme', [self::class, 'run']) === false) {
            add_action('after_setup_theme', [self::class, 'run'], self::PRIORITY, 0);
        }
    }

    /**
     * The callback hooked on after_setup_theme.
     */
    public static function run(): void
    {
        self::fromEnvironment()->elect();
    }

    public static function hasRun(): bool
    {
        return isset($GLOBALS[self::LOCK]);
    }

    /**
     * Starts the most recent copy, unless an elector already ran in this request. When a boot throws, the next copy in
     * the order of the election starts instead.
     *
     * @return Candidate|null the copy that started
     */
    public function elect(): ?Candidate
    {
        if (self::hasRun()) {
            return null;
        }

        $GLOBALS[self::LOCK] = true;
        $entries = $this->entries();
        $candidates = [];
        $refused = [];

        foreach ($entries as $entry) {
            try {
                $candidates[] = Candidate::fromEntry($entry);
            } catch (InvalidCandidateException $exception) {
                // the winner reads the entries again and reports them; nobody will when no copy can start
                $refused[] = $exception->getMessage();
            }
        }

        if ($candidates === [] && $refused !== []) {
            $this->messages->warning('No copy of hexablock-core can start: '.implode(' ', $refused));
        }

        foreach ($this->elector->rank($candidates) as $candidate) {
            try {
                ($candidate->boot)($entries);
            } catch (Throwable $exception) {
                $this->messages->warning(sprintf(
                    'The copy %s of hexablock-core failed to start (%s: %s): the next most recent copy starts instead, if any.',
                    $candidate->describe(),
                    $exception::class,
                    $exception->getMessage(),
                ));

                continue;
            }

            do_action(self::ELECTED_HOOK, $candidate->version->value, $candidate->path);

            return $candidate;
        }

        return null;
    }

    /**
     * True once after_setup_theme is over, or while it runs past the elector's priority: an elector hooked now would
     * never run.
     */
    private static function electionTimeHasPassed(): bool
    {
        if (did_action('after_setup_theme') === 0) {
            return false;
        }

        if (! doing_action('after_setup_theme')) {
            return true;
        }

        $priority = self::hook('after_setup_theme')?->current_priority() ?? false;

        return $priority !== false && $priority >= self::PRIORITY;
    }

    /**
     * The entries of the candidates filter. When a callback of the filter returns something other than an array, the
     * entries are lost: no copy is elected, and a debug message says so.
     *
     * @return array<array-key, mixed>
     */
    private function entries(): array
    {
        $entries = apply_filters(self::CANDIDATES_HOOK, []);

        if (! is_array($entries)) {
            $this->messages->warning(sprintf(
                'The %s filter returned a %s instead of the list of copies: no copy of hexablock-core starts. A callback of that filter must return the array it receives.',
                self::CANDIDATES_HOOK,
                get_debug_type($entries),
            ));

            return [];
        }

        return $entries;
    }

    private static function hook(string $name): ?WP_Hook
    {
        $filters = $GLOBALS['wp_filter'] ?? null;
        $hook = is_array($filters) ? ($filters[$name] ?? null) : null;

        return $hook instanceof WP_Hook ? $hook : null;
    }
}
