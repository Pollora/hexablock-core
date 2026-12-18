<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Blocks;

use Pollora\HexaBlock\Core\Domain\Contracts\DebugMessages;
use WP_Block_Type_Registry;

/**
 * What the elected copy starts: it registers, on `init`, every block found in the directories the projects gave,
 * with register_block_type(), and nothing else yet. The metadata merge, the assets and the theme.json defaults will be
 * wired in with the single entry point that follows the version election.
 *
 * What a project may give, for each path (absolute; a relative one is ignored, with a debug message):
 * - a block: a directory that holds a block.json;
 * - a folder of blocks: a directory whose sub-directories, one level down, each hold a block.json (deeper ones are
 *   not searched);
 * - a block.json file itself, as register_block_type() accepts it (a file whose name ends in block.json).
 *
 * Each block is registered once, by name: when two paths hold a block of the same name, the first one given wins, in
 * the order the copies enlisted (plugins before the theme), then the order of the paths, then by name within a folder
 * of blocks; the other is ignored, with a debug message (silently when both are the same directory, a symbolic link
 * included). A name another plugin or theme already registered is left to it, with a debug message.
 */
final readonly class BlockTypeRegistrar
{
    private const string METADATA = 'block.json';

    public function __construct(private DebugMessages $messages) {}

    /**
     * Registers the blocks on init, or at once when init has passed (a copy enlisted from wp_loaded, for example).
     *
     * @param  list<string>  $paths
     */
    public function boot(array $paths): void
    {
        if (did_action('init') > 0) {
            $this->register($paths);

            return;
        }

        add_action('init', function () use ($paths): void {
            $this->register($paths);
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function register(array $paths): void
    {
        $registry = WP_Block_Type_Registry::get_instance();

        foreach ($this->blocks($paths) as $name => $metadata) {
            if ($registry->is_registered($name)) {
                $this->messages->warning(sprintf('The block %s of hexablock-core (%s) is not registered: another plugin or theme already registered a block of that name.', $name, $metadata));

                continue;
            }

            register_block_type($metadata);
        }
    }

    /**
     * The block.json of every block found, by block name, in the order they register.
     *
     * @param  list<string>  $paths
     * @return array<string, string>
     */
    public function blocks(array $paths): array
    {
        $blocks = [];
        $seen = [];

        foreach ($paths as $path) {
            foreach ($this->metadataFiles($path) as $metadata) {
                $real = realpath($metadata) ?: $metadata;

                if (isset($seen[$real])) {
                    continue;
                }

                $seen[$real] = true;
                $name = $this->nameOf($metadata);

                if ($name === null) {
                    continue;
                }

                if (isset($blocks[$name])) {
                    $this->messages->warning(sprintf('Two blocks of hexablock-core are named %s: %s is registered, %s is ignored.', $name, $blocks[$name], $metadata));

                    continue;
                }

                $blocks[$name] = $metadata;
            }
        }

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private function metadataFiles(string $path): array
    {
        if (! self::isAbsolute($path)) {
            $this->messages->warning(sprintf('The block directory "%s" given to hexablock-core is not an absolute path: it is ignored. Build it from __DIR__.', $path));

            return [];
        }

        $path = rtrim($path, '/\\') ?: $path;

        if (is_file($path)) {
            if (str_ends_with($path, self::METADATA)) {
                return [$path];
            }

            $this->messages->warning(sprintf('The path "%s" given to hexablock-core is a file but not a block.json: it is ignored.', $path));

            return [];
        }

        if (! is_dir($path)) {
            $this->messages->warning(sprintf('The block directory "%s" given to hexablock-core does not exist: it is ignored.', $path));

            return [];
        }

        if (is_file($path.'/'.self::METADATA)) {
            return [$path.'/'.self::METADATA];
        }

        $found = [];

        foreach (scandir($path) ?: [] as $child) {
            if ($child !== '.' && $child !== '..' && is_file("{$path}/{$child}/".self::METADATA)) {
                $found[] = "{$path}/{$child}/".self::METADATA;
            }
        }

        sort($found, SORT_STRING);

        if ($found === []) {
            $this->messages->warning(sprintf('The block directory "%s" given to hexablock-core holds no block.json, nor any sub-directory that holds one: no block is registered from it.', $path));
        }

        return $found;
    }

    private function nameOf(string $metadata): ?string
    {
        $contents = is_readable($metadata) ? file_get_contents($metadata) : false;
        $data = is_string($contents) ? json_decode($contents, true) : null;
        $name = is_array($data) ? ($data['name'] ?? null) : null;

        if (! is_string($name) || $name === '') {
            $this->messages->warning(sprintf('The file %s is not a block.json with a "name": its block is not registered.', $metadata));

            return null;
        }

        return $name;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
