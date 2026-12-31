<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Assets;

use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetOverride;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideSource;
use Pollora\HexaBlock\Core\Domain\Override\ResolvedFile;

/**
 * Which files of a block the override chain replaces: for each asset field of `block.json` (`style`, `editorStyle`,
 * `viewScriptModule`), the file of its layer that won the chain, when it is not the block's own.
 *
 * A field whose winner is the block's own file, or that has no file at all, is left to WordPress: without an
 * override, nothing changes.
 */
final readonly class BlockAssetOverrides
{
    public function __construct(private OverrideResolver $resolver) {}

    /**
     * Forgets the folders of the active theme the resolver read: after a switch of theme or of site, the next block
     * registered gets the overrides of the new theme.
     */
    public function forgetThemes(): void
    {
        $this->resolver->forgetThemes();
    }

    /**
     * The overrides of a block, from its metadata as WordPress read it from its `block.json` (with its `name` and the
     * `file` it was read from). A block of WordPress itself (`core/*`) is left alone: WordPress may load its styles from
     * one shared stylesheet, which a file cannot replace.
     *
     * @param  array<array-key, mixed>  $metadata
     * @return list<BlockAssetOverride>
     *
     * @throws InvalidOverrideFilterResultException when a callback of a layer's filter returns something else than a path or null
     */
    public function find(array $metadata): array
    {
        $name = $metadata['name'] ?? null;
        $file = $metadata['file'] ?? null;

        if (! is_string($name) || $name === '' || $name === '0' || ! is_string($file) || $file === '' || str_starts_with($name, 'core/')) {
            return [];
        }

        try {
            $block = new OverridableBlock($name, dirname($file));
        } catch (InvalidOverridableBlockException) {
            return [];
        }

        $overrides = [];

        foreach (BlockAssetField::cases() as $field) {
            $winner = $this->resolver->resolve($block, $field->layer());

            if (! $winner instanceof ResolvedFile || $winner->source === OverrideSource::Block) {
                continue;
            }

            $overrides[] = new BlockAssetOverride($name, $field, $winner);
        }

        return $overrides;
    }
}
