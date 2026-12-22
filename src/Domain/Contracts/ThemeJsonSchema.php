<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: the theme.json schema of the running WordPress, which leaves out without a word what it does not accept (an
 * unknown key, a string where it expects an object). Used in debug mode only, to tell the author of a block.
 */
interface ThemeJsonSchema
{
    /**
     * The places of the settings and styles of a block that WordPress leaves out of its theme.json data, as dotted
     * paths from the block (`settings.color`, `styles.elements.nope`), in the order of the file.
     *
     * @param  positive-int  $version  the theme.json schema the settings and styles follow
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $styles
     * @return list<string>
     */
    public function leftOut(string $block, int $version, array $settings, array $styles): array;
}
