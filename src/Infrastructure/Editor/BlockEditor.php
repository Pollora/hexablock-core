<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Infrastructure\View\ViewRendererRegistryFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ErrorLogReporter;

/**
 * Entry point of server-rendered blocks in the editor, with nothing to configure:
 *
 *     $editor = (new BlockEditor)->listen();
 *
 *     register_block_type(__DIR__.'/blocks/card', [
 *         'render_callback' => $editor->renderCallback(__DIR__.'/blocks/card/render.php'),
 *     ]);
 *
 * and, in the block's editor script (which depends on the `hexablock-block-editor` handle):
 *
 *     registerBlockType(metadata.name, { edit: hexablock.blocks.edit(metadata), save: hexablock.blocks.save });
 *
 * Views render through the given {@see ViewRenderer}; by default plain PHP, so another engine (Blade...) is the
 * registry of {@see ViewRendererRegistryFactory} with that engine registered. Errors of views go to the given
 * {@see ErrorReporter}, by default the PHP error log. Debug mode follows `WP_DEBUG` unless it is given.
 */
final readonly class BlockEditor
{
    private RestBlockPreview $preview;

    private BlockRenderer $renderer;

    private EditorRuntime $runtime;

    public function __construct(
        ?ViewRenderer $renderer = null,
        ?ErrorReporter $errors = null,
        ?bool $isDebug = null,
        ?EditorRuntime $runtime = null,
    ) {
        // Truthy, as WordPress reads it (1, '1' and true all turn it on).
        $isDebug ??= defined('WP_DEBUG') && (bool) constant('WP_DEBUG');

        $this->preview = new RestBlockPreview;
        $this->renderer = new BlockRenderer(
            $renderer ?? ViewRendererRegistryFactory::create(),
            $this->preview,
            $errors ?? new ErrorLogReporter,
            $isDebug,
        );
        $this->runtime = $runtime ?? new EditorRuntime(isDebug: $isDebug);
    }

    /**
     * Hooks the preview on the REST server and registers the editor runtime.
     */
    public function listen(): self
    {
        $this->preview->listen();
        $this->runtime->listen();

        return $this;
    }

    public function renderer(): BlockRenderer
    {
        return $this->renderer;
    }

    /**
     * The `render_callback` of a block whose view is the file at `$path`.
     */
    public function renderCallback(string $path): RenderCallback
    {
        return new RenderCallback($this->renderer, $path);
    }
}
