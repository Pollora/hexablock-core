<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;

/**
 * Adapter: the directories of the active theme, as WordPress gives them.
 */
final class WordPressThemeDirectories implements ThemeDirectories
{
    public function stylesheet(): string
    {
        return get_stylesheet_directory();
    }

    public function template(): string
    {
        return get_template_directory();
    }
}
