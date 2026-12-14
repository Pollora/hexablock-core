<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\View;

use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewNotFoundException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewRenderingException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Throwable;

/**
 * Adapter: the default engine, a plain PHP file included with output buffering.
 *
 * The view runs in a static closure: it sees the variables of the context, `$__path` (its own file, as in Blade) and
 * nothing else of the renderer (no `$this`, no other local variable), and the variables it sets do not outlive it. If it throws, every buffer it opened is discarded, so
 * a failed view prints nothing and leaves the page's buffering as it was.
 */
final class PhpViewRenderer implements ViewRenderer
{
    public function render(string $path, ViewContext $context): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw ViewNotFoundException::at($path);
        }

        $level = ob_get_level();
        ob_start();

        try {
            self::include($path, $context->variables());
        } catch (Throwable $throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw ViewRenderingException::in($path, $throwable);
        }

        // A view that opened a buffer and did not close it keeps its output.
        while (ob_get_level() > $level + 1) {
            ob_end_flush();
        }

        // A view that closed more buffers than it opened lost its output: never take the caller's buffer instead.
        return ob_get_level() > $level ? (string) ob_get_clean() : '';
    }

    /**
     * Runs the view with the given variables as its scope. The locals of the closure are unset before the include,
     * except `$__path`; ViewContext refuses context keys that start with "__", so none of them can clash.
     *
     * @param  array<string, mixed>  $variables
     */
    private static function include(string $path, array $variables): void
    {
        (static function (string $__path, array $__variables): void {
            foreach ($__variables as $__name => $__value) {
                ${$__name} = $__value;
            }

            unset($__variables, $__name, $__value);

            include $__path;
        })($path, $variables);
    }
}
