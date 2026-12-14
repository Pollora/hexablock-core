<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Pollora\HexaBlock\Core\Domain\Exceptions\UnsupportedViewEngineException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewNotFoundException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewRenderingException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

/**
 * Port: turns the view file of a block into HTML.
 *
 * An adapter exposes the variables of {@see ViewContext::variables()} to the view, and nothing else: `$attributes`,
 * `$content`, `$block`, `$isPreview`, then one variable per key of the block-specific context. It returns the output
 * instead of printing it, and leaves the output buffers as it found them, even when the view throws.
 *
 * Plain PHP is the default engine; others (Blade, Twig...) are adapters registered from outside the package.
 */
interface ViewRenderer
{
    /**
     * @throws ViewNotFoundException when the file cannot be read
     * @throws UnsupportedViewEngineException when no engine handles this kind of file
     * @throws ViewRenderingException when the view fails; the error of the view is its previous exception
     */
    public function render(string $path, ViewContext $context): string;
}
