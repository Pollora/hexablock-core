<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\View;

use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnsupportedViewEngineException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

/**
 * Picks the engine of a view by the extension of its file. The longest registered extension wins, so `blade.php` goes
 * to a Blade adapter and `php` to plain PHP. Engines are registered from outside: the package knows none but plain PHP.
 */
final class ViewRendererRegistry implements ViewRenderer
{
    /** @var array<string, ViewRenderer> keyed by suffix, leading dot included, so a key is never numeric */
    private array $renderers = [];

    /**
     * @param  array<string, ViewRenderer>  $renderers  keyed by extension, without the leading dot
     */
    public function __construct(array $renderers = [])
    {
        foreach ($renderers as $extension => $renderer) {
            $this->register($extension, $renderer);
        }
    }

    /**
     * Registers the engine of an extension (`php`, `blade.php`, `twig`), replacing the one already registered for it.
     *
     * @throws UnsupportedViewEngineException when the extension is empty or malformed
     */
    public function register(string $extension, ViewRenderer $renderer): self
    {
        $this->renderers['.'.self::normalize($extension)] = $renderer;

        uksort($this->renderers, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        return $this;
    }

    /**
     * The registered extensions, longest first: the order in which a view file is matched.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        return array_map(static fn (string $suffix): string => substr($suffix, 1), array_keys($this->renderers));
    }

    public function supports(string $path): bool
    {
        return $this->rendererFor($path) instanceof ViewRenderer;
    }

    public function render(string $path, ViewContext $context): string
    {
        $renderer = $this->rendererFor($path) ?? throw UnsupportedViewEngineException::for($path, $this->extensions());

        return $renderer->render($path, $context);
    }

    private function rendererFor(string $path): ?ViewRenderer
    {
        $file = strtolower(basename($path));

        foreach ($this->renderers as $suffix => $renderer) {
            if (str_ends_with($file, $suffix) && strlen($file) > strlen($suffix)) {
                return $renderer;
            }
        }

        return null;
    }

    private static function normalize(string $extension): string
    {
        $extension = strtolower(ltrim(trim($extension), '.'));

        if (preg_match('/^[a-z0-9]+(?:\.[a-z0-9]+)*\z/', $extension) !== 1) {
            throw UnsupportedViewEngineException::invalidExtension($extension);
        }

        return $extension;
    }
}
