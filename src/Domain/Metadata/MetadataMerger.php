<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Metadata;

/**
 * Merges partial `block.json` files (and the patches made by code) over the metadata of a block, in order, each one
 * over the result of the previous ones:
 *
 * 1. an object is merged key by key, deeply: a patch changes what it names and keeps the rest;
 * 2. a list is replaced as a whole, so the result reads in the patch and an item can be taken out;
 * 3. except `variations` and `styles`, merged by `name`: an item of a known name is merged with it (rule 1), an item of
 *    a new name is added at the end, the others stay;
 * 4. `null` removes the key; `{"name": "x", "remove": true}` removes the variation or style `x`;
 * 5. (the order of the patches is the caller's: least specific first);
 * 6. `name` and `apiVersion` are never changed: a patch that holds them is ignored for those keys, with a warning.
 *
 * Pure arrays in, pure arrays out: no file and no WordPress here.
 */
final class MetadataMerger
{
    /** Keys a patch cannot change: another name or API version would break the content already saved. */
    public const array PROTECTED_KEYS = ['name', 'apiVersion'];

    /** Lists of objects merged by their `name` instead of being replaced. */
    public const array NAMED_LISTS = ['variations', 'styles'];

    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public function merge(array $metadata, MetadataPatch ...$patches): MergedMetadata
    {
        $warnings = [];

        foreach ($patches as $patch) {
            foreach ($patch->values as $key => $value) {
                if (in_array($key, self::PROTECTED_KEYS, true)) {
                    $warnings[] = sprintf(
                        'The key "%s" of %s is ignored: a metadata override cannot change it, since content already saved depends on it.',
                        $key,
                        $patch->origin,
                    );

                    continue;
                }

                if ($value === null) {
                    unset($metadata[$key]);

                    continue;
                }

                $current = $metadata[$key] ?? null;

                $metadata[$key] = in_array($key, self::NAMED_LISTS, true) && self::isList($value) && ($current === null || self::isList($current))
                    ? self::mergeNamedList(self::isList($current) ? $current : [], $value)
                    : self::mergeValue($current, $value);
            }
        }

        return new MergedMetadata($metadata, $warnings);
    }

    /**
     * Rules 1, 2 and 4: an object over an object merges, anything else replaces.
     */
    private static function mergeValue(mixed $current, mixed $patch): mixed
    {
        if (! self::isMap($patch)) {
            return $patch;
        }

        // An empty array is `{}` as much as `[]`: over an object it changes nothing, over a list it empties it.
        $result = self::isMap($current) ? $current : [];

        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($result[$key]);

                continue;
            }

            $result[$key] = self::mergeValue($result[$key] ?? null, $value);
        }

        return $result;
    }

    /**
     * Rules 3 and 4: the items of a `variations` or `styles` list, merged by name.
     *
     * @param  list<mixed>  $current
     * @param  list<mixed>  $patch
     * @return list<mixed>
     */
    private static function mergeNamedList(array $current, array $patch): array
    {
        foreach ($patch as $item) {
            $name = is_array($item) && isset($item['name']) && is_string($item['name']) ? $item['name'] : null;
            $index = $name === null ? null : self::indexOf($current, $name);

            if (is_array($item) && ($item['remove'] ?? false) === true) {
                if ($index !== null) {
                    unset($current[$index]);
                }

                continue;
            }

            if (is_array($item)) {
                unset($item['remove']);
            }

            if ($index === null) {
                $current[] = self::mergeValue(null, $item);
            } else {
                $current[$index] = self::mergeValue($current[$index], $item);
            }
        }

        return array_values($current);
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private static function indexOf(array $items, string $name): ?int
    {
        foreach ($items as $index => $item) {
            if (is_array($item) && ($item['name'] ?? null) === $name) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * @phpstan-assert-if-true list<mixed> $value
     */
    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }
}
