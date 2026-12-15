<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;

/**
 * The `render_callback` of a block whose view is the file at `$path`: WordPress calls it with the block's attributes,
 * its inner content and the `WP_Block`.
 */
final readonly class RenderCallback
{
    public function __construct(
        private BlockRenderer $renderer,
        private string $path,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(array $attributes, string $content = '', ?object $block = null): string
    {
        return $this->renderer->render($this->path, $attributes, $content, $block);
    }
}
