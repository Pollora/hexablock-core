<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Override;

/**
 * Where a file of a block comes from. The cases of a directory are listed in the order the chain tries them.
 */
enum OverrideSource: string
{
    /** The active theme: `{stylesheet_dir}/hexablock/{block}`. */
    case ChildTheme = 'child-theme';

    /** The parent theme, when the active theme is a child theme: `{template_dir}/hexablock/{block}`. */
    case ParentTheme = 'parent-theme';

    /** A directory registered by a plugin or a project: `{directory}/{block}`. */
    case Directory = 'directory';

    /** The directory of the block itself: the default files. */
    case Block = 'block';

    /** A callback of the layer's filter. */
    case Filter = 'filter';
}
