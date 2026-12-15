<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: the directories of the active theme.
 */
interface ThemeDirectories
{
    /** The directory of the active theme, the child theme when there is one. */
    public function stylesheet(): string;

    /** The directory of the parent theme; the active theme's own when it has no parent. */
    public function template(): string;
}
