<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Election;

use Pollora\HexaBlock\Core\Domain\Contracts\DebugMessages;
use Pollora\HexaBlock\Core\Domain\Election\Candidate;
use Pollora\HexaBlock\Core\Domain\Election\Election;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidCandidateException;

/**
 * What the winning copy does first, with its own code: it reads the raw entries the elector passed to its boot (the
 * elector may be an older copy that knows only `version` and `boot`), reports what it found, and returns the block
 * directories of every copy.
 */
final readonly class WinnerStartup
{
    public function __construct(private DebugMessages $messages) {}

    /**
     * @param  array<array-key, mixed>  $entries  the entries of the pollora/hexablock/candidates filter, as they are
     * @param  string  $running  the copy that runs, as Candidate::describe() names it
     */
    public function read(array $entries, string $running): Election
    {
        $candidates = [];

        foreach ($entries as $entry) {
            try {
                $candidate = Candidate::fromEntry($entry);
            } catch (InvalidCandidateException $exception) {
                $this->messages->warning($exception->getMessage());

                continue;
            }

            foreach ($candidate->problems as $problem) {
                $this->messages->warning($problem);
            }

            $candidates[] = $candidate;
        }

        $election = new Election($running, $candidates);

        if ($election->isContested()) {
            $this->messages->info($election->report());
        }

        if ($election->hasIncompatibleVersions()) {
            $this->messages->warning($election->incompatibility());
        }

        return $election;
    }
}
