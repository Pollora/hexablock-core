<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\View\ViewRendererRegistryFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ErrorLogReporter;

/**
 * Entry point of server-rendered blocks in the editor, with nothing to configure:
 *
 *     $editor = (new BlockEditor)->listen();
 *     $card = new OverridableBlock('acme/card', __DIR__.'/blocks/card');
 *
 *     register_block_type($card->directory, ['render_callback' => $editor->renderCallback($card)]);
 *
 * and, in the block's editor script (which depends on the `hexablock-block-editor` handle):
 *
 *     registerBlockType(metadata.name, { edit: hexablock.blocks.edit(metadata), save: hexablock.blocks.save });
 *
 * The view of a block is the file its override chain finds ({@see OverrideResolver}, the themes first), on every
 * render, on the page and in the editor. Views render through the given registry of engines; by default plain PHP, so
 * another engine (Blade...) is the registry of {@see ViewRendererRegistryFactory} with that engine registered. Pass the
 * same registry to the resolver you give, if any: its engines name the view files it looks for. Errors of views go to
 * the given {@see ErrorReporter}, by default the PHP error log. Debug mode follows `WP_DEBUG` unless it is given.
 */
final readonly class BlockEditor
{
    private RestBlockPreview $preview;

    private BlockRenderer $renderer;

    private EditorRuntime $runtime;

    public function __construct(
        ?ViewRendererRegistry $renderer = null,
        ?ErrorReporter $errors = null,
        ?bool $isDebug = null,
        ?EditorRuntime $runtime = null,
        ?OverrideResolver $resolver = null,
    ) {
        // Truthy, as WordPress reads it (1, '1' and true all turn it on).
        $isDebug ??= defined('WP_DEBUG') && (bool) constant('WP_DEBUG');
        $renderer ??= ViewRendererRegistryFactory::create();

        $this->preview = new RestBlockPreview;
        $this->renderer = new BlockRenderer(
            $renderer,
            $resolver ?? OverrideResolverFactory::create($renderer),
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
     * The `render_callback` of a block: it renders the view the block's override chain finds, on every render.
     */
    public function renderCallback(OverridableBlock $block): RenderCallback
    {
        return new RenderCallback($this->renderer, $block);
    }
}
