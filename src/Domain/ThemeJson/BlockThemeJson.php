<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\ThemeJson;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidBlockThemeJsonException;

/**
 * The default settings and styles of one block, as its own `theme.json` declares them: the `settings` and `styles`
 * keys of that block only, without its name. The engine files them under the name of the block, where a theme's
 * `theme.json` sets the same keys (`settings.blocks["hexablock/card"]`, `styles.blocks["hexablock/card"]`).
 */
final readonly class BlockThemeJson
{
    /** The keys a block's theme.json may hold besides `settings` and `styles`. */
    private const array KNOWN_KEYS = ['$schema', 'version', 'settings', 'styles'];

    /**
     * @param  positive-int  $version  the theme.json schema the file follows
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $styles
     * @param  list<string>  $ignoredKeys  the top-level keys of the file that are left out, such as `customTemplates`
     */
    private function __construct(
        public string $block,
        public int $version,
        public array $settings,
        public array $styles,
        public array $ignoredKeys,
    ) {}

    /**
     * @param  mixed  $data  the decoded file, JSON objects as associative arrays
     *
     * @throws InvalidBlockThemeJsonException when the name is not a block name, the data is not an object, the version
     *                                        is missing or the settings or styles are not objects
     */
    public static function fromArray(string $block, mixed $data): self
    {
        if (preg_match('~^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*\z~', $block) !== 1) {
            throw InvalidBlockThemeJsonException::blockName($block);
        }

        if (! self::isObject($data)) {
            throw InvalidBlockThemeJsonException::notAnObject($block);
        }

        // WordPress drops a theme.json without a version (WP_Theme_JSON_Schema::migrate()): required here as well.
        $version = $data['version'] ?? null;

        if (! is_int($version) || $version < 1) {
            throw InvalidBlockThemeJsonException::version($block);
        }

        return new self(
            $block,
            $version,
            self::section($block, $data, 'settings'),
            self::section($block, $data, 'styles'),
            array_values(array_map(strval(...), array_diff(array_keys($data), self::KNOWN_KEYS))),
        );
    }

    public function isEmpty(): bool
    {
        return $this->settings === [] && $this->styles === [];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private static function section(string $block, array $data, string $key): array
    {
        $section = $data[$key] ?? [];

        if (! self::isObject($section)) {
            throw InvalidBlockThemeJsonException::section($block, $key);
        }

        /** @var array<string, mixed> $section */
        return $section;
    }

    /**
     * @phpstan-assert-if-true array<mixed> $value
     */
    private static function isObject(mixed $value): bool
    {
        // `{}` decodes to an empty array, as `[]` does: both are accepted as an empty object.
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
