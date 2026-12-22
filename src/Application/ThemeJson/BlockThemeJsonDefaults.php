<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\ThemeJson;

use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\JsonFiles;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeJsonSchema;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidBlockThemeJsonException;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableJsonFileException;
use Pollora\HexaBlock\Core\Domain\ThemeJson\BlockThemeJson;

/**
 * The default settings and styles of the blocks that ship a `theme.json` next to their `block.json`, ready to be merged
 * into the lowest layer of WordPress's theme.json data, so that a theme's own `theme.json` always wins.
 *
 * Blocks are recorded as they register, and their file is read the first time the data is asked for, once: WordPress
 * builds that data again when a block registers after it was built, and only the new file is read then. A file that
 * cannot be read or that is malformed is left out and reported once through warnings(): it never stops the site.
 */
final class BlockThemeJsonDefaults
{
    public const string FILE = 'theme.json';

    /** @var array<string, string> the path of the theme.json of each block, by block name */
    private array $paths = [];

    /** @var array<string, BlockThemeJson|null> what each file holds, null when it was left out */
    private array $read = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  list<array{string, string}>  $presetPaths  the preset settings a block may not declare, as [group, key]
     * @param  ThemeJsonSchema|null  $schema  when given (debug mode), the places of a file the schema of WordPress
     *                                        leaves out are reported too; the file is merged as it is all the same
     */
    public function __construct(
        private readonly Files $files,
        private readonly JsonFiles $json,
        private readonly array $presetPaths = BlockThemeJson::PRESET_PATHS,
        private readonly ?ThemeJsonSchema $schema = null,
    ) {}

    /**
     * Records a block from the path of its `block.json`. A block without a `theme.json` beside it is not recorded, and
     * one that registers again from another directory takes the file of that directory.
     *
     * @return bool whether the block has a theme.json
     */
    public function add(string $block, string $metadataFile): bool
    {
        $path = dirname($metadataFile).'/'.self::FILE;

        if (! $this->files->exists($path)) {
            unset($this->paths[$block], $this->read[$block]);

            return false;
        }

        if (($this->paths[$block] ?? null) !== $path) {
            $this->paths[$block] = $path;
            unset($this->read[$block]);
        }

        return true;
    }

    /**
     * The blocks recorded with a theme.json.
     *
     * @return list<string>
     */
    public function blocks(): array
    {
        return array_keys($this->paths);
    }

    /**
     * The defaults of every recorded block, filed under its name: one theme.json document per schema version, since
     * WordPress migrates a document as a whole from the version it declares.
     *
     * @return list<array<string, mixed>>
     */
    public function themeJson(): array
    {
        /** @var array<int, array{settings: array<string, array<string, mixed>>, styles: array<string, array<string, mixed>>}> $byVersion */
        $byVersion = [];

        foreach (array_keys($this->paths) as $block) {
            $defaults = $this->defaults($block);

            if (! $defaults instanceof BlockThemeJson || $defaults->isEmpty()) {
                continue;
            }

            $byVersion[$defaults->version] ??= ['settings' => [], 'styles' => []];

            if ($defaults->settings !== []) {
                $byVersion[$defaults->version]['settings'][$block] = $defaults->settings;
            }

            if ($defaults->styles !== []) {
                $byVersion[$defaults->version]['styles'][$block] = $defaults->styles;
            }
        }

        ksort($byVersion);

        $documents = [];

        foreach ($byVersion as $version => $sections) {
            $document = ['version' => $version];

            foreach ($sections as $section => $blocks) {
                if ($blocks !== []) {
                    $document[$section] = ['blocks' => $blocks];
                }
            }

            $documents[] = $document;
        }

        return $documents;
    }

    /**
     * The problems found since the last call, each once: files left out, keys ignored.
     *
     * @return list<string>
     */
    public function pullWarnings(): array
    {
        $warnings = $this->warnings;
        $this->warnings = [];

        return $warnings;
    }

    private function defaults(string $block): ?BlockThemeJson
    {
        if (array_key_exists($block, $this->read)) {
            return $this->read[$block];
        }

        $path = $this->paths[$block];

        try {
            $defaults = BlockThemeJson::fromArray($block, $this->json->decode($path), $this->presetPaths);
        } catch (UnreadableJsonFileException|InvalidBlockThemeJsonException $exception) {
            $this->warnings[] = sprintf('%s The defaults of the block "%s" in %s are left out.', $exception->getMessage(), $block, $path);

            return $this->read[$block] = null;
        }

        if ($defaults->ignoredKeys !== []) {
            $this->warnings[] = sprintf(
                'The theme.json of the block "%s" (%s) may only hold "settings" and "styles"; "%s" ignored.',
                $block,
                $path,
                implode('", "', $defaults->ignoredKeys),
            );
        }

        if ($defaults->ignoredPresets !== []) {
            $this->warnings[] = sprintf(
                'The theme.json of the block "%s" (%s) may not define presets, which a theme could not replace; "%s" ignored. Use a preset of the theme with a fallback instead, such as var(--wp--preset--color--base, #fff).',
                $block,
                $path,
                implode('", "', $defaults->ignoredPresets),
            );
        }

        $leftOut = $this->schema?->leftOut($block, $defaults->version, $defaults->settings, $defaults->styles) ?? [];

        if ($leftOut !== []) {
            $this->warnings[] = sprintf(
                'WordPress leaves out "%s" of the theme.json of the block "%s" (%s): its theme.json schema has no such key there, or expects another kind of value (an object where a string is given, a boolean).',
                implode('", "', $leftOut),
                $block,
                $path,
            );
        }

        return $this->read[$block] = $defaults;
    }
}
