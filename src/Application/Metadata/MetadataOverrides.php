<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Metadata;

use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Domain\Contracts\DebugWarnings;
use Pollora\HexaBlock\Core\Domain\Contracts\MetadataFiles;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidMetadataFileException;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;
use Pollora\HexaBlock\Core\Domain\Metadata\MergedMetadata;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataMerger;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataPatch;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;

/**
 * The metadata of a block as the project wants it: its own `block.json`, then every partial `block.json` of the
 * override chain, least specific first (registered directories from the lowest priority, the parent theme, the active
 * theme), then what code asked with {@see self::extend()}, in the order of the calls.
 *
 * Every partial file of the chain is merged, not only the winner, so a child theme can change one default and keep
 * what its parent theme changed.
 */
final class MetadataOverrides
{
    /** @var array<string, list<MetadataPatch>> */
    private array $patches = [];

    /** @var array<string, BlockExtension> */
    private array $extensions = [];

    /** @var array<string, true> the blocks merged so far: registered, so a patch made by code comes too late */
    private array $merged = [];

    /** @var array<string, true> the blocks registered without a block.json: their metadata is never merged */
    private array $withoutMetadata = [];

    /** The block merged last: the one WordPress registers next, unless it was registered without a block.json. */
    private ?string $lastMerged = null;

    /** @var array<string, list<array<array-key, mixed>>> per block, the variations kept for its variations file */
    private array $pendingVariations = [];

    /** The overrides that took these over: the extensions handed out before record their calls there. */
    private ?self $successor = null;

    public function __construct(
        private readonly OverrideResolver $resolver,
        private readonly MetadataFiles $files,
        private readonly MetadataMerger $merger = new MetadataMerger,
        private readonly ?DebugWarnings $warnings = null,
    ) {}

    /**
     * The extension of a block by code. Call it before the block is registered: the merge runs once, when WordPress
     * reads the `block.json` of the block.
     *
     * @throws InvalidOverridableBlockException when the name is not a block name
     */
    public function extend(string $block): BlockExtension
    {
        if (preg_match('~^[a-z0-9-]+/[a-z0-9-]+\z~', $block) !== 1) {
            throw InvalidOverridableBlockException::name($block);
        }

        return $this->extensions[$block] ??= new BlockExtension($block, function (MetadataPatch $patch) use ($block): void {
            $this->record($block, $patch);
        });
    }

    /**
     * Takes over what code asked from other overrides, before what was asked here: used when the overrides hooked
     * into WordPress are swapped for new ones, so that a `Blocks::extend()` call made before the swap is kept. The
     * extensions the previous overrides handed out keep working: their next calls are recorded here.
     */
    public function takeOver(self $previous): void
    {
        if ($previous === $this) {
            return;
        }

        foreach ($previous->patches as $block => $patches) {
            $this->patches[$block] = [...$patches, ...($this->patches[$block] ?? [])];
        }

        $this->extensions += $previous->extensions;
        $this->merged += $previous->merged;
        $this->withoutMetadata += $previous->withoutMetadata;
        $this->pendingVariations += $previous->pendingVariations;
        $previous->patches = [];
        $previous->successor = $this;
        $this->successor = null; // These are the overrides in use again, when they had been taken over before.
    }

    /**
     * Merges the overrides of a block into its metadata, as WordPress read it from its `block.json` (with its `name`,
     * and its `file` when it has one: the files of the chain are looked up from the directory of that file).
     *
     * @param  array<array-key, mixed>  $metadata
     */
    public function merge(array $metadata): MergedMetadata
    {
        $name = $metadata['name'] ?? null;

        if (! is_string($name)) {
            return new MergedMetadata($metadata);
        }

        [$patches, $warnings] = $this->filePatches($name, $metadata['file'] ?? null);
        $merged = $this->merger->merge($metadata, ...$patches, ...($this->patches[$name] ?? []));

        $this->merged[$name] = true;
        $this->lastMerged = $name;
        $this->pendingVariations[$name] = $merged->pendingVariations;

        if ($merged->pendingVariations === []) {
            unset($this->pendingVariations[$name]);
        }

        return new MergedMetadata($merged->metadata, [...$warnings, ...$merged->warnings], $merged->pendingVariations);
    }

    /**
     * Notes that WordPress registers a block (`register_block_type_args`, which runs in the constructor of
     * `WP_Block_Type`: for every registration the registry accepts, after the `block.json` of the block was read and
     * merged when it has one, and for a block type other code builds). A block registered without a
     * `block.json` of its name (`register_block_type()` given a name and arguments, or a `name` that replaces the one of
     * the file) never goes through the merge: what code asked for it does not apply, and the warnings returned say so,
     * for debug mode. A call made afterwards warns too.
     *
     * @return list<string>
     */
    public function registered(string $block): array
    {
        $merged = $this->lastMerged === $block;
        $this->lastMerged = null;

        if ($merged) {
            unset($this->withoutMetadata[$block]);

            return [];
        }

        $this->withoutMetadata[$block] = true;

        return array_map(
            static fn (MetadataPatch $patch): string => self::withoutMetadataWarning($patch, $block),
            $this->patches[$block] ?? [],
        );
    }

    /**
     * The variations of a block whose `block.json` names a variations file, once WordPress has loaded that file:
     * what the overrides asked for, merged into the list by name. Anything else is returned as it is.
     */
    public function variations(string $block, mixed $variations): mixed
    {
        $pending = $this->pendingVariations[$block] ?? [];

        if ($pending === [] || ! is_array($variations) || ! array_is_list($variations)) {
            return $variations;
        }

        return $this->merger->mergeVariations($variations, $pending);
    }

    private function record(string $block, MetadataPatch $patch): void
    {
        if ($this->successor instanceof self) {
            $this->successor->record($block, $patch);

            return;
        }

        if (isset($this->withoutMetadata[$block])) {
            $this->warnings?->warn(self::withoutMetadataWarning($patch, $block));
        } elseif (isset($this->merged[$block])) {
            $this->warnings?->warn(sprintf(
                '%s comes too late: the block "%s" is already registered, and its metadata was merged then. Call Blocks::extend() before the block is registered (before init).',
                $patch->origin,
                $block,
            ));
        }

        $this->patches[$block][] = $patch;
    }

    private static function withoutMetadataWarning(MetadataPatch $patch, string $block): string
    {
        return sprintf(
            '%s never applies: WordPress registered the block "%s" without reading a block.json of that name, and metadata overrides are merged when it reads one. Register the block from its block.json (register_block_type() given its directory).',
            $patch->origin,
            $block,
        );
    }

    /**
     * The partial `block.json` files of the chain, least specific first. The block's own file is the base, not a patch.
     *
     * @return array{list<MetadataPatch>, list<string>}
     */
    private function filePatches(string $name, mixed $file): array
    {
        if (! is_string($file) || $file === '') {
            return [[], []];
        }

        try {
            $block = new OverridableBlock($name, dirname($file));
        } catch (InvalidOverridableBlockException) {
            return [[], []];
        }

        $patches = [];
        $warnings = [];

        foreach (array_reverse($this->resolver->candidates($block, OverrideLayer::Metadata)) as $candidate) {
            if ($candidate->source === OverrideSource::Block) {
                continue;
            }

            try {
                $patches[] = new MetadataPatch($this->files->read($candidate->path), $candidate->path);
            } catch (InvalidMetadataFileException $exception) {
                $warnings[] = $exception->getMessage();
            }
        }

        return [$patches, $warnings];
    }
}
