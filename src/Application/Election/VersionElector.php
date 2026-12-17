<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Election;

use Pollora\HexaBlock\Core\Domain\Election\Candidate;

/**
 * Orders the copies of hexablock-core for the election: the most recent version first, and among equals the first
 * enlisted. The first one starts; the next ones are the fallbacks, in that order, when a boot fails. Only the version
 * counts: a copy of another major version still wins when it is newer, the winner reports it once it runs.
 */
final class VersionElector
{
    /**
     * @param  list<Candidate>  $candidates  in the order they enlisted
     * @return list<Candidate>
     */
    public function rank(array $candidates): array
    {
        // usort() is stable since PHP 8.0: copies of the same version keep the order they enlisted in
        usort($candidates, static fn (Candidate $a, Candidate $b): int => version_compare($b->version->value, $a->version->value));

        return $candidates;
    }
}
