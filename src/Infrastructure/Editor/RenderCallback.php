<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;

/**
 * The `render_callback` of a block: WordPress calls it with the block's attributes, its inner content and the
 * `WP_Block`, and it renders the view the block's override chain finds.
 *
 * Passed to `register_block_type()`, it wins over a `render` key of the block's `block.json`: WordPress merges the
 * arguments of the registration over the settings it reads from the metadata. A HexaBlock block declares no `render`.
 */
final readonly class RenderCallback
{
    public function __construct(
        private BlockRenderer $renderer,
        private OverridableBlock $block,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(array $attributes, string $content = '', ?object $block = null): string
    {
        return $this->renderer->render($this->block, $attributes, $content, $block);
    }
}
