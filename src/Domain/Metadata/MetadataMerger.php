<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Metadata;

/**
 * Merges partial `block.json` files (and the patches made by code) over the metadata of a block, in order, each one
 * over the result of the previous ones:
 *
 * 1. an object is merged key by key, deeply: a patch changes what it names and keeps the rest. A value stays a value:
 *    an attribute `default`, and the attribute values of a variation or of the `example`, are replaced as a whole;
 * 2. a list is replaced as a whole, so the result reads in the patch and an item can be taken out;
 * 3. except `variations` and `styles`, merged by `name`: an item of a known name is merged with it (rule 1), an item of
 *    a new name is added at the end, the others stay; an empty list empties them. When the block gives its variations
 *    as a PHP file, the file is kept and the items are handed back, to merge into the list the file returns;
 * 4. `null` removes the key; `{"name": "x", "remove": true}` removes the variation or style `x`;
 * 5. (the order of the patches is the caller's: least specific first);
 * 6. `name`, `apiVersion`, `file` and `render` are never changed: a patch that gives them another value is ignored for
 *    those keys, with a warning.
 *
 * What a patch gives in a shape WordPress cannot use (`variations` that are not a list, an item without a name) is
 * ignored with a warning. Pure arrays in, pure arrays out: no file and no WordPress here.
 */
final class MetadataMerger
{
    /** Keys a patch cannot change, with the reason given in the warning. */
    public const array PROTECTED_KEYS = [
        'name' => 'content already saved depends on it',
        'apiVersion' => 'content already saved depends on it',
        'file' => 'WordPress resolves the view, the variations file and the assets of the block from it',
        'render' => 'a block finds its view through the override chain (ADR 0001, R2): override the view file instead',
    ];

    /**
     * The keywords of a JSON schema under which `rest_validate_value_from_schema()` validates other schemas: a schema
     * (`items`, `additionalProperties` when it is an object), or a map or a list of schemas.
     */
    private const array NESTED_SCHEMAS = [
        'items' => 'schema',
        'additionalProperties' => 'schema',
        'properties' => 'schemas',
        'patternProperties' => 'schemas',
        'anyOf' => 'schemas',
        'oneOf' => 'schemas',
    ];

    /** Lists of objects merged by their `name` instead of being replaced. */
    public const array NAMED_LISTS = ['variations', 'styles'];

    /**
     * Places where the metadata holds a value, not a structure: replaced as a whole, never merged key by key. `*` is
     * any key, or any item of a named list.
     */
    private const array VALUES = [
        ['attributes', '*', 'default'],
        ['example', 'attributes', '*'],
        ['variations', '*', 'attributes', '*'],
        ['variations', '*', 'example', 'attributes', '*'],
    ];

    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public function merge(array $metadata, MetadataPatch ...$patches): MergedMetadata
    {
        $original = $metadata;
        $warnings = [];
        $pending = [];

        foreach ($patches as $patch) {
            foreach ($patch->values as $key => $value) {
                if (is_string($key) && array_key_exists($key, self::PROTECTED_KEYS)) {
                    if (($original[$key] ?? null) !== $value) {
                        $warnings[] = sprintf(
                            'The key "%s" of %s is ignored: a metadata override cannot change it, since %s.',
                            $key,
                            $patch->origin,
                            self::PROTECTED_KEYS[$key],
                        );
                    }

                    continue;
                }

                if ($value === null) {
                    unset($metadata[$key]);
                    $pending = $key === 'variations' ? [] : $pending;

                    continue;
                }

                if (in_array($key, self::NAMED_LISTS, true)) {
                    // A full block.json copied in a theme repeats the variations file of the block: nothing to do.
                    if (is_string($value) && $value === ($original[$key] ?? null)) {
                        continue;
                    }

                    $items = $this->namedItems((string) $key, $value, $patch, $warnings);

                    if ($items === null) {
                        continue;
                    }

                    $current = $metadata[$key] ?? null;

                    // No list to merge into: the block gives its variations as a file, or not at all (WordPress may
                    // build them with a variation_callback, which a `variations` key would override). The items
                    // wait for the list WordPress builds.
                    if ($key === 'variations' && (is_string($current) || $current === null) && $value !== []) {
                        $pending = [...$pending, ...$items];

                        continue;
                    }

                    $metadata[$key] = $value === [] ? [] : self::mergeNamedList(self::isList($current) ? $current : [], $items, (string) $key);
                    $pending = $key === 'variations' ? [] : $pending;

                    continue;
                }

                if ($key === 'supports' && ! self::isMap($value)) {
                    $warnings[] = sprintf('The key "supports" of %s is ignored: an override gives it as an object.', $patch->origin);

                    continue;
                }

                if ($key === 'attributes') {
                    $value = $this->attributes($value, $metadata['attributes'] ?? [], $patch, $warnings);

                    if ($value === null) {
                        continue;
                    }
                }

                $metadata[$key] = self::mergeValue($metadata[$key] ?? null, $value, [(string) $key]);
            }
        }

        return new MergedMetadata($metadata, $warnings, $pending);
    }

    /**
     * Merges items of `variations`, as {@see self::merge()} kept them for a variations file, into the list that file
     * returns: by name, `remove: true` removing one.
     *
     * @param  list<mixed>  $variations
     * @param  list<array<array-key, mixed>>  $items
     * @return list<mixed>
     */
    public function mergeVariations(array $variations, array $items): array
    {
        return self::mergeNamedList($variations, $items, 'variations');
    }

    /**
     * The attributes of a patch WordPress can use, or null when the patch does not give an object of attributes. Every
     * schema of an attribute keeps a `type`: WordPress validates every attribute against its schema, and calls one
     * without a type a mistake (`rest_validate_value_from_schema()`, run by `/wp/v2/block-renderer` and on every
     * render), down to the schemas it reads inside it ({@see self::NESTED_SCHEMAS}). So a new attribute needs one, and
     * `"type": null` cannot take it away, at the top or deeper: that key is ignored, the rest of the attribute is merged.
     *
     * @param  list<string>  $warnings
     * @return array<array-key, mixed>|null
     */
    private function attributes(mixed $value, mixed $current, MetadataPatch $patch, array &$warnings): ?array
    {
        if (! self::isMap($value)) {
            $warnings[] = sprintf('The key "attributes" of %s is ignored: an override gives it as an object of attributes, by name.', $patch->origin);

            return null;
        }

        $current = is_array($current) ? $current : [];

        foreach ($value as $name => $attribute) {
            if ($attribute === null) {
                continue;
            }

            if (! self::isMap($attribute)) {
                $warnings[] = sprintf('The attribute "%s" of %s is ignored: an attribute is an object (its schema).', $name, $patch->origin);
                unset($value[$name]);

                continue;
            }

            if (! array_key_exists($name, $current) && ($attribute['type'] ?? null) === null) {
                $warnings[] = sprintf(
                    'The attribute "%s" of %s is ignored: the block has no such attribute, and a new one needs a "type", since WordPress validates every attribute against it.',
                    $name,
                    $patch->origin,
                );
                unset($value[$name]);

                continue;
            }

            $nullTypes = [];
            $value[$name] = self::withoutNullTypes($attribute, $current[$name] ?? null, (string) $name, $nullTypes);

            foreach ($nullTypes as $path => $keepsType) {
                $warnings[] = $keepsType
                    ? sprintf(
                        'The "type": null of "%s" in %s is ignored, and the schema keeps its type: WordPress validates an attribute, and the schemas inside it (items, properties), against their type. Remove the attribute itself with "%s": null.',
                        $path,
                        $patch->origin,
                        $name,
                    )
                    : sprintf(
                        'The "type": null of "%s" in %s is removed, and that schema has no type to keep: WordPress reports it each time it validates the attribute. Give it a type.',
                        $path,
                        $patch->origin,
                    );
            }
        }

        return $value;
    }

    /**
     * A schema without the `"type": null` it and the schemas inside it hold, and the dotted path of each one removed,
     * with whether the schema it merges into keeps a type. The items of `anyOf` and `oneOf` replace the list as a whole
     * (rule 2): they keep none.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  mixed  $current  the schema of the block at the same place, if any
     * @param  array<string, bool>  $found
     * @return array<array-key, mixed>
     */
    private static function withoutNullTypes(array $schema, mixed $current, string $path, array &$found): array
    {
        $current = self::isMap($current) ? $current : [];

        if (array_key_exists('type', $schema) && $schema['type'] === null) {
            unset($schema['type']);
            $found[$path] = ($current['type'] ?? null) !== null;
        }

        foreach (self::NESTED_SCHEMAS as $keyword => $shape) {
            $nested = $schema[$keyword] ?? null;

            if (! is_array($nested)) {
                continue;
            }

            if ($shape === 'schema') {
                if (! array_is_list($nested)) {
                    $schema[$keyword] = self::withoutNullTypes($nested, $current[$keyword] ?? null, $path.'.'.$keyword, $found);
                }

                continue;
            }

            // A list of schemas replaces the one of the block: nothing to keep from it.
            $currentItems = array_is_list($nested) || ! is_array($current[$keyword] ?? null) ? [] : $current[$keyword];

            foreach ($nested as $key => $item) {
                if (self::isMap($item)) {
                    $nested[$key] = self::withoutNullTypes($item, $currentItems[$key] ?? null, $path.'.'.$keyword.'.'.$key, $found);
                }
            }

            $schema[$keyword] = $nested;
        }

        return $schema;
    }

    /**
     * The items of a `variations` or `styles` patch WordPress can use, or null when the patch is not a list at all.
     *
     * @param  list<string>  $warnings
     * @return list<array<array-key, mixed>>|null
     */
    private function namedItems(string $key, mixed $value, MetadataPatch $patch, array &$warnings): ?array
    {
        if (! self::isList($value)) {
            $warnings[] = sprintf(
                'The key "%s" of %s is ignored: an override gives it as a list of objects, each with a "name".',
                $key,
                $patch->origin,
            );

            return null;
        }

        $items = [];

        foreach ($value as $position => $item) {
            if (! is_array($item) || ! is_string($item['name'] ?? null) || $item['name'] === '') {
                $warnings[] = sprintf(
                    'Item %d of "%s" in %s is ignored: it has no "name", so it cannot be merged with, nor remove, an item of the block.',
                    $position,
                    $key,
                    $patch->origin,
                );

                continue;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Rules 1, 2 and 4: an object over an object merges, anything else replaces, and so does a value.
     *
     * @param  list<int|string>  $path
     */
    private static function mergeValue(mixed $current, mixed $patch, array $path): mixed
    {
        if (! self::isMap($patch) || self::isValue($path)) {
            return $patch;
        }

        // An empty array is `{}` as much as `[]`: over an object it changes nothing, over a list it empties it.
        $result = self::isMap($current) ? $current : [];

        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($result[$key]);

                continue;
            }

            $result[$key] = self::mergeValue($result[$key] ?? null, $value, [...$path, $key]);
        }

        return $result;
    }

    /**
     * Rules 3 and 4: the items of a `variations` or `styles` list, merged by name. Every item has a name.
     *
     * @param  list<mixed>  $current
     * @param  list<array<array-key, mixed>>  $items
     * @return list<mixed>
     */
    private static function mergeNamedList(array $current, array $items, string $key): array
    {
        foreach ($items as $item) {
            $index = is_string($item['name'] ?? null) ? self::indexOf($current, $item['name']) : null;

            if (($item['remove'] ?? false) === true) {
                if ($index !== null) {
                    unset($current[$index]);
                }

                continue;
            }

            unset($item['remove']);

            if ($index === null) {
                $current[] = self::mergeValue(null, $item, [$key, '*']);
            } else {
                $current[$index] = self::mergeValue($current[$index], $item, [$key, '*']);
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
     * @param  list<int|string>  $path
     */
    private static function isValue(array $path): bool
    {
        foreach (self::VALUES as $value) {
            if (count($value) !== count($path)) {
                continue;
            }

            foreach ($value as $position => $key) {
                $segment = $path[$position] ?? null;

                if ($segment === null || ($key !== '*' && $key !== (string) $segment)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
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
