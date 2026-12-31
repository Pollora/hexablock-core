<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core;

use Pollora\HexaBlock\Core\Application\Election\WinnerStartup;
use Pollora\HexaBlock\Core\Infrastructure\Blocks\BlockTypeRegistrar;
use Pollora\HexaBlock\Core\Infrastructure\Election\AdminDebugMessages;
use Pollora\HexaBlock\Core\Infrastructure\Election\WordPressElection;

/**
 * The entry point of a plugin or a theme: it enlists this copy of hexablock-core, with the project's block directories.
 *
 *     HexaBlock::register(__DIR__.'/blocks');
 *
 * Nothing starts when Composer loads the package. When several copies are loaded (a plugin and a theme each shipping
 * one), only the most recent starts, on after_setup_theme, and it registers the blocks of every project.
 */
final class HexaBlock
{
    /**
     * The version of this copy, compared between copies with version_compare(). Raise it in every release: a renamed
     * copy cannot ask Composer which package it is. tests/Unit/HexaBlockTest.php checks its form, and, in a clone that
     * has the tags, that it matches them.
     */
    public const string VERSION = '0.1.0';

    /**
     * Enlists this copy and the given paths (a block, a folder of blocks, or a block.json; absolute) for the election.
     */
    public static function register(string ...$blockDirectories): void
    {
        WordPressElection::enlist(self::candidate(...$blockDirectories));
    }

    /**
     * The entry this copy puts on the `pollora/hexablock/candidates` hook. The elector, which may be another copy,
     * reads `version` and `boot` only; `boot` receives the raw entries of every copy and reads the rest itself.
     *
     * @return array{version: string, path: string, block_directories: list<string>, boot: \Closure(array<array-key, mixed>): void}
     */
    public static function candidate(string ...$blockDirectories): array
    {
        $path = dirname(__DIR__);

        return [
            'version' => self::VERSION,
            'path' => $path,
            'block_directories' => array_values($blockDirectories),
            'boot' => static function (array $entries) use ($path): void {
                $messages = AdminDebugMessages::fromEnvironment();
                $election = (new WinnerStartup($messages))->read($entries, self::VERSION." ({$path})");

                (new BlockTypeRegistrar($messages))->boot($election->blockDirectories());
            },
        ];
    }
}
