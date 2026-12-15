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
     * The value of the field once the files of the block give way to the handle of the override: every `file:` entry
     * is replaced, once, by the handle, where the first one stood; the handles the field names (`wp-components`) stay.
     * A field the block left out, or that names no file, gets the handle at the end.
     *
     * @return string|list<string>
     */
    public function replaceFiles(mixed $value, string $handle): string|array
    {
        if (in_array($value, [null, '', []], true)) {
            return $handle;
        }

        if (is_string($value)) {
            return str_starts_with($value, 'file:') ? $handle : [$value, $handle];
        }

        $entries = [];
        $replaced = false;

        foreach (is_array($value) ? $value : [$value] as $entry) {
            if (! is_string($entry) || $entry === '') {
                continue;
            }

            if (! str_starts_with($entry, 'file:')) {
                $entries[] = $entry;

                continue;
            }

            if (! $replaced) {
                $entries[] = $handle;
                $replaced = true;
            }
        }

        if (! $replaced) {
            $entries[] = $handle;
        }

        return $entries;
    }
}
