<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Assets;

use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;

/**
 * A field of `block.json` whose file a project can override, and the layer of the override chain it comes from. These
 * are the fields WordPress turns into the handles it loads, in the iframed editor as on the site.
 */
enum BlockAssetField: string
{
    /** `style.css`: on the site and in the editor. */
    case Style = 'style';

    /** `editor.css`: in the editor only. */
    case EditorStyle = 'editorStyle';

    /** `view.js`: a script module, on the site. */
    case ViewScriptModule = 'viewScriptModule';

    public function layer(): OverrideLayer
    {
        return match ($this) {
            self::Style => OverrideLayer::Style,
            self::EditorStyle => OverrideLayer::EditorStyle,
            self::ViewScriptModule => OverrideLayer::Script,
        };
    }

    /**
     * The name of the file of the block this field stands for, in the directory of its `block.json`.
     */
    public function fileName(): string
    {
        return match ($this) {
            self::Style => 'style.css',
            self::EditorStyle => 'editor.css',
            self::ViewScriptModule => 'view.js',
        };
    }

    /**
     * The value of the field once the file of the block that the override stands for gives way to the handle of the
     * override. That file is the first `file:` entry whose name is the file of this field, in the folder of the
     * `block.json` or below it (`file:./style.css`, `file:style.css`, `file:./build/view.js`): it is replaced where it
     * stands, and the entries naming the same path again are dropped. Every other entry stays as it is, the handles the
     * field names (`wp-components`) as the other files of the block (`file:./extra.css`, `file:./style-index.css`). A
     * field that names no such file (left out, named handles only, or files of other names) gets the handle at the end:
     * the override is then loaded with what the field names. A field that already names the handle is left as it is,
     * so the change can be made twice (two sets of hooks) without loading the override twice.
     *
     * @return string|list<mixed>
     */
    public function replaceEntry(mixed $value, string $handle): string|array
    {
        if (in_array($value, [null, '', []], true)) {
            return $handle;
        }

        if ($value === $handle || (is_array($value) && in_array($handle, $value, true))) {
            return is_array($value) ? array_values($value) : $value;
        }

        $file = $this->fileIn($value);

        if (is_string($value)) {
            return $file !== null ? $handle : [$value, $handle];
        }

        $entries = [];
        $replaced = false;

        foreach (is_array($value) ? array_values($value) : [$value] as $entry) {
            if ($file === null || self::path($entry) !== $file) {
                $entries[] = $entry;
            } elseif (! $replaced) {
                $entries[] = $handle;
                $replaced = true;
            }
        }

        if (! $replaced) {
            $entries[] = $handle;
        }

        return $entries;
    }

    /**
     * The file of this field the value names (a string, or a list of entries), as a path from the folder of the
     * `block.json` (`view.js`, `build/view.js`), or null when it names none.
     */
    public function fileIn(mixed $value): ?string
    {
        foreach (is_array($value) ? $value : [$value] as $entry) {
            $path = self::path($entry);

            if ($path !== null && basename($path) === $this->fileName()) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The path a `file:` entry names, read as WordPress reads it: relative to the folder of the `block.json`. Null for
     * an entry that is not a `file:` path, or that leaves that folder.
     */
    private static function path(mixed $entry): ?string
    {
        if (! is_string($entry) || ! str_starts_with($entry, 'file:')) {
            return null;
        }

        $segments = [];

        foreach (explode('/', str_replace('\\', '/', substr($entry, strlen('file:')))) as $segment) {
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return $segments === [] ? null : implode('/', $segments);
    }
}
