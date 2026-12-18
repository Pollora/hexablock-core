<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Metadata;

use Closure;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataMerger;
use Pollora\HexaBlock\Core\Domain\Metadata\MetadataPatch;

/**
 * Changes the metadata of one block by code, with the rules of a partial `block.json` ({@see MetadataMerger}): each
 * call is a patch, applied after the `block.json` files of the override chain, in the order of the calls.
 *
 * ```php
 * Blocks::extend('hexablock/card')->defaults(['color' => 'red'])->supports(['align' => ['wide']]);
 * ```
 */
final class BlockExtension
{
    /**
     * @param  Closure(MetadataPatch): void  $record
     */
    public function __construct(
        public readonly string $block,
        private readonly Closure $record,
    ) {}

    /**
     * Sets the default value of attributes, by name: `['color' => 'red']`. A default is a value, replaced as a whole,
     * an array included (`[]` empties it); `null` removes the default.
     *
     * @param  array<string, mixed>  $defaults
     */
    public function defaults(array $defaults): self
    {
        return $this->patch('defaults', ['attributes' => array_map(
            static fn (mixed $default): array => ['default' => $default],
            $defaults,
        )]);
    }

    /**
     * Merges into `supports`: `['align' => ['wide']]` (a list replaces the list), `['color' => null]` removes a key.
     *
     * @param  array<string, mixed>  $supports
     */
    public function supports(array $supports): self
    {
        return $this->patch('supports', ['supports' => $supports]);
    }

    /**
     * Adds attributes, or merges into existing ones: `['badge' => ['type' => 'string', 'default' => '']]`. An
     * attribute set to `null` is removed.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function attributes(array $attributes): self
    {
        return $this->patch('attributes', ['attributes' => $attributes]);
    }

    /**
     * Adds variations, or merges into the variations of the same `name`; `[]` empties them. Each item needs a `name`.
     *
     * @param  list<array<string, mixed>>  $variations
     */
    public function variations(array $variations): self
    {
        return $this->patch('variations', ['variations' => $variations]);
    }

    /**
     * Adds block styles, or merges into the styles of the same `name`; `[]` empties them. Each item needs a `name`.
     *
     * @param  list<array<string, mixed>>  $styles
     */
    public function styles(array $styles): self
    {
        return $this->patch('styles', ['styles' => $styles]);
    }

    /**
     * Removes the variation of that name.
     */
    public function removeVariation(string $name): self
    {
        return $this->patch('removeVariation', ['variations' => [['name' => $name, 'remove' => true]]]);
    }

    /**
     * Removes the block style of that name.
     */
    public function removeStyle(string $name): self
    {
        return $this->patch('removeStyle', ['styles' => [['name' => $name, 'remove' => true]]]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function patch(string $method, array $values): self
    {
        ($this->record)(new MetadataPatch($values, sprintf("Blocks::extend('%s')->%s()", $this->block, $method)));

        return $this;
    }
}
