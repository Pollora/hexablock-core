<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Tests\Fixtures\Copies;

use Closure;

/**
 * An older copy of hexablock-core, as a release published before this code could have been. Unlike RenamedCopy, its
 * code is not the code of this repository: it is written by hand against the contract alone, and knows only what an
 * elector must know (the two hook names, the priority, the lock and the `version` and `boot` keys). Loaded first, it
 * runs the election, and must still start a newer copy, and hand it every entry as it is, keys it never heard of
 * included.
 */
final class LegacyCopy
{
    public const string PATH = __DIR__.'/legacy-copy';

    /**
     * What the project of this copy calls: enlists it, with its version and its block directories.
     */
    public static function register(string $version, string ...$blockDirectories): void
    {
        add_filter('pollora/hexablock/candidates', function ($entries) use ($version, $blockDirectories) {
            $entries = is_array($entries) ? $entries : [];
            $entries[] = [
                'version' => $version,
                'path' => self::PATH,
                'block_directories' => $blockDirectories,
                'boot' => static function (array $entries): void {
                    // this old copy registers the blocks of every entry it understands, as it did then
                    foreach ($entries as $entry) {
                        foreach ((array) ($entry['block_directories'] ?? []) as $directory) {
                            foreach (glob($directory.'/*/block.json') ?: [] as $metadata) {
                                register_block_type(dirname((string) $metadata));
                            }
                        }
                    }
                },
            ];

            return $entries;
        });

        if (! has_action('after_setup_theme', [self::class, 'elect'])) {
            add_action('after_setup_theme', [self::class, 'elect'], PHP_INT_MAX - 1000, 0);
        }
    }

    /**
     * The elector of this old copy: the newest version wins, the first among equals; nothing else is read.
     */
    public static function elect(): void
    {
        if (isset($GLOBALS['pollora_hexablock_election_v1'])) {
            return;
        }

        $GLOBALS['pollora_hexablock_election_v1'] = true;
        $entries = apply_filters('pollora/hexablock/candidates', []);
        $entries = is_array($entries) ? $entries : [];
        $winner = null;

        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['version'] ?? null) && ($entry['boot'] ?? null) instanceof Closure
                && ($winner === null || version_compare($entry['version'], $winner['version'], '>'))) {
                $winner = $entry;
            }
        }

        if ($winner !== null) {
            $winner['boot']($entries);
            do_action('pollora/hexablock/elected', $winner['version'], $winner['path'] ?? '');
        }
    }
}
