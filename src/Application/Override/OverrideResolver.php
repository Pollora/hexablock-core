<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Override;

use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Contracts\OverrideCache;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideDirectoryException;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLocation;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;
use Pollora\HexaBlock\Core\Domain\Override\ResolvedFile;

/**
 * Finds the file each layer of a block uses, along the override chain:
 *
 * 1. the active theme: `{stylesheet_dir}/hexablock/{block}`;
 * 2. the parent theme: `{template_dir}/hexablock/{block}`;
 * 3. the directories registered by plugins and projects, `{directory}/{block}`, highest priority first;
 * 4. the directory of the block itself.
 *
 * Each layer is looked up on its own: the first directory of the chain that holds a file of that layer wins it, and
 * the other layers may come from elsewhere. Then the filter of the layer (`pollora/hexablock/view`...) may replace the
 * file. What the chain found is cached; the filter runs on every call, so a callback added late is still heard.
 */
final class OverrideResolver
{
    /** @var list<array{directory: string, priority: int}> highest priority first, then in the order of registration */
    private array $directories = [];

    /** @var list<OverrideLocation>|null */
    private ?array $themeLocations = null;

    /** @var array<string, list<ResolvedFile>> */
    private array $found = [];

    /**
     * @param  string  $themeDirectory  the folder of a theme that holds its overrides, one sub-folder per block
     *
     * @throws InvalidOverrideDirectoryException when the folder name is empty or holds a path
     */
    public function __construct(
        private readonly ThemeDirectories $themes,
        private readonly Files $files,
        private readonly Hooks $hooks,
        private readonly ViewRendererRegistry $renderers,
        private readonly OverrideCache $cache = new InMemoryOverrideCache,
        private readonly string $themeDirectory = 'hexablock',
    ) {
        if (preg_match('~^[A-Za-z0-9._-]+\z~', $themeDirectory) !== 1 || trim($themeDirectory, '.') === '') {
            throw InvalidOverrideDirectoryException::name($themeDirectory);
        }
    }

    /**
     * Adds a directory of overrides, which holds one folder per block, such as `{directory}/card/render.php`. It is
     * tried after the themes and before the block itself; among registered directories the highest priority wins,
     * and the first registered wins a tie.
     *
     * @throws InvalidOverrideDirectoryException when the directory is empty
     */
    public function addDirectory(string $directory, int $priority = 10): self
    {
        $directory = self::normalize($directory);

        if ($directory === '') {
            throw InvalidOverrideDirectoryException::empty();
        }

        $this->directories[] = ['directory' => $directory, 'priority' => $priority];

        // usort is stable: a tie keeps the order of registration.
        usort($this->directories, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        $this->found = [];

        return $this;
    }

    /**
     * The directories tried for a block, in order.
     *
     * @return list<OverrideLocation>
     */
    public function locations(OverridableBlock $block): array
    {
        $locations = [];

        foreach ($this->themeLocations() as $theme) {
            $locations[] = new OverrideLocation($theme->directory.'/'.$block->overridePath(), $theme->source);
        }

        foreach ($this->directories as $directory) {
            $locations[] = new OverrideLocation($directory['directory'].'/'.$block->overridePath(), OverrideSource::Directory);
        }

        $locations[] = new OverrideLocation($block->directory, OverrideSource::Block);

        return $locations;
    }

    /**
     * Every file of the layer found along the chain, the winner first, before any filter. A partial `block.json` is
     * merged from these.
     *
     * @return list<ResolvedFile>
     */
    public function candidates(OverridableBlock $block, OverrideLayer $layer): array
    {
        $locations = $this->locations($block);
        $fileNames = $layer->fileNames($this->renderers->extensions());
        $key = 'override:'.md5(serialize([
            array_map(static fn (OverrideLocation $location): string => $location->source->value.':'.$location->directory, $locations),
            $fileNames,
        ]));

        if (isset($this->found[$key])) {
            return $this->found[$key];
        }

        $cached = $this->cache->get($key);

        if ($cached !== null) {
            return $this->found[$key] = self::hydrate($layer, $cached);
        }

        $files = [];

        foreach ($locations as $location) {
            foreach ($fileNames as $fileName) {
                $path = $location->directory.'/'.$fileName;

                if ($this->files->exists($path)) {
                    $files[] = new ResolvedFile($layer, $path, $location->source);

                    break;
                }
            }
        }

        $this->cache->set($key, array_map(
            static fn (ResolvedFile $file): array => ['path' => $file->path, 'source' => $file->source->value],
            $files,
        ));

        return $this->found[$key] = $files;
    }

    /**
     * The file the layer uses, or null when it has none: the first of the chain, unless a callback of the layer's
     * filter returns another path, or null to use no file.
     *
     * @throws InvalidOverrideFilterResultException when a callback returns something else than a path or null
     */
    public function resolve(OverridableBlock $block, OverrideLayer $layer): ?ResolvedFile
    {
        $candidates = $this->candidates($block, $layer);
        $winner = $candidates[0] ?? null;

        $path = $this->hooks->filter(
            $layer->filter(),
            $winner?->path,
            $block->name,
            array_map(static fn (ResolvedFile $file): string => $file->path, $candidates),
        );

        return match (true) {
            $path === null, $path === false, $path === '' => null,
            ! is_string($path) => throw InvalidOverrideFilterResultException::for($layer->filter(), $block->name, $path),
            $path === $winner?->path => $winner,
            default => new ResolvedFile($layer, $path, OverrideSource::Filter),
        };
    }

    /**
     * Which file won each layer of the given blocks, and which ones it hides: a debugging aid.
     */
    public function report(OverridableBlock ...$blocks): OverrideReport
    {
        $entries = [];

        foreach ($blocks as $block) {
            foreach (OverrideLayer::cases() as $layer) {
                $winner = $this->resolve($block, $layer);
                $shadowed = array_values(array_filter(
                    $this->candidates($block, $layer),
                    static fn (ResolvedFile $file): bool => $file->path !== $winner?->path,
                ));

                $entries[] = new OverrideReportEntry($block->name, $layer, $winner, $shadowed);
            }
        }

        return new OverrideReport($entries);
    }

    /**
     * Forgets what the chain found, here and in the cache: call it once a file was added to or removed from an
     * override directory during the request, or to clear a persistent object cache.
     */
    public function flush(): void
    {
        $this->found = [];
        $this->themeLocations = null;
        $this->cache->flush();
    }

    /**
     * Forgets the folders of the active theme and its parent, read once per request: call it after a switch of theme
     * or of site (multisite) during the request, so that the next lookup reads them again. What the chain found is
     * kept, here and in the cache: it is stored by directory, so a theme switched back to finds it again.
     */
    public function forgetThemes(): void
    {
        $this->themeLocations = null;
    }

    /**
     * @return list<OverrideLocation>
     */
    private function themeLocations(): array
    {
        if ($this->themeLocations !== null) {
            return $this->themeLocations;
        }

        $stylesheet = self::normalize($this->themes->stylesheet());
        $template = self::normalize($this->themes->template());
        $locations = [];

        if ($stylesheet !== '') {
            $locations[] = new OverrideLocation($stylesheet.'/'.$this->themeDirectory, OverrideSource::ChildTheme);
        }

        if ($template !== '' && $template !== $stylesheet) {
            $locations[] = new OverrideLocation($template.'/'.$this->themeDirectory, OverrideSource::ParentTheme);
        }

        return $this->themeLocations = $locations;
    }

    /**
     * @param  list<array{path: string, source: string}>  $files
     * @return list<ResolvedFile>
     */
    private static function hydrate(OverrideLayer $layer, array $files): array
    {
        return array_map(
            static fn (array $file): ResolvedFile => new ResolvedFile($layer, $file['path'], OverrideSource::from($file['source'])),
            $files,
        );
    }

    private static function normalize(string $directory): string
    {
        return rtrim(trim($directory), '/\\');
    }
}
