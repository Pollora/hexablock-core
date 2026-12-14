<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\View;

use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;

/**
 * The registry a site starts with: plain PHP for `.php` views, and nothing else to install or configure. Integrations
 * register their engine on it, such as a Blade adapter for `blade.php`.
 */
final class ViewRendererRegistryFactory
{
    public static function create(): ViewRendererRegistry
    {
        return new ViewRendererRegistry(['php' => new PhpViewRenderer]);
    }
}
