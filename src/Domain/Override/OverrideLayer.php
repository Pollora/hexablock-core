<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Override;

/**
 * A part of a block that a project can replace on its own: each layer is looked up along the override chain
 * independently, so a theme can replace the view and keep the styles of the block, or the reverse.
 */
enum OverrideLayer: string
{
    case View = 'view';
    case Style = 'style';
    case EditorStyle = 'editor_style';
    case Script = 'script';
    case Metadata = 'metadata';

    /**
     * The file names of this layer in one directory, in the order they are tried. A view is `render.<extension>` for
     * each extension a view engine renders, longest first, so `render.blade.php` is tried before `render.php`.
     *
     * @param  list<string>  $viewExtensions  without the leading dot, longest first
     * @return list<string>
     */
    public function fileNames(array $viewExtensions): array
    {
        return match ($this) {
            self::View => array_map(static fn (string $extension): string => 'render.'.$extension, $viewExtensions),
            self::Style => ['style.css'],
            self::EditorStyle => ['editor.css'],
            self::Script => ['view.js'],
            self::Metadata => ['block.json'],
        };
    }

    /**
     * The filter that lets code replace the file of this layer, after the files of the chain have been looked up.
     */
    public function filter(): string
    {
        return match ($this) {
            self::View => 'pollora/hexablock/view',
            self::Style => 'pollora/hexablock/style',
            self::EditorStyle => 'pollora/hexablock/editor_style',
            self::Script => 'pollora/hexablock/script',
            self::Metadata => 'pollora/hexablock/metadata',
        };
    }
}
