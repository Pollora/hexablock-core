<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Editor;

use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;
use Pollora\HexaBlock\Core\Domain\Editor\RenderFailure;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableInnerBlocksTagException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewNotFoundException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Throwable;

/**
 * Renders the view of a server-rendered block, the same way in the editor and on the page, whatever its engine.
 *
 * The view is the file the {@see OverrideResolver} finds for the block on every render (a theme's override first), so a
 * theme that overrides the view changes the page and the editor's preview alike.
 *
 * Only the block the editor's preview asked for renders as a preview ({@see EditorPreview}): its view gets
 * `$isPreview`, and its `<InnerBlocks />` tag gives way to the marker of the editable inner blocks. Every block rendered
 * inside its view (`do_blocks()`, `the_content`) renders as on the page, with its inner blocks in place of its tag.
 *
 * A view that throws never takes the page down: the error goes to the {@see ErrorReporter}, and the block renders as
 * nothing on the page, as a visible warning in debug mode, and as an error message on the block in the editor. Only
 * debug mode shows what the error was.
 */
final class BlockRenderer
{
    /** Class of the warning that stands for a failed block on the page, in debug mode. */
    public const string WARNING_CLASS = 'hexablock-render-error';

    /** How many blocks this renderer is rendering, one inside the other: only the outermost can be the preview. */
    private int $depth = 0;

    public function __construct(
        private readonly ViewRenderer $renderer,
        private readonly OverrideResolver $resolver,
        private readonly EditorPreview $preview,
        private readonly ErrorReporter $errors,
        private readonly bool $isDebug = false,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  ?object  $instance  the `WP_Block` being rendered, when there is one
     * @param  array<string, mixed>  $context  block-specific variables, keyed by variable name
     */
    public function render(OverridableBlock $block, array $attributes = [], string $content = '', ?object $instance = null, array $context = []): string
    {
        $name = self::blockName($instance) ?? $block->name;
        $isPreview = $this->depth === 0 && $this->preview->isPreviewing($name);
        $path = null;

        $this->depth++;

        try {
            $path = $this->resolver->resolve($block, OverrideLayer::View)->path ?? throw ViewNotFoundException::forBlock($block->name);
            $html = $this->renderer->render($path, new ViewContext($attributes, $content, $instance, $isPreview, $context));
        } catch (Throwable $throwable) {
            return $this->fail(new RenderFailure($path, $throwable, $name), $isPreview);
        } finally {
            $this->depth--;
        }

        try {
            return $isPreview ? InnerBlocksTag::mark($html) : InnerBlocksTag::replace($html, $content);
        } catch (UnreadableInnerBlocksTagException $unreadableInnerBlocksTagException) {
            // A limit of PCRE: the view's HTML as it is, rather than nothing, and the error for the developer.
            $this->errors->report($unreadableInnerBlocksTagException, (new RenderFailure($path, $unreadableInnerBlocksTagException, $name))->context());

            return $html;
        }
    }

    private function fail(RenderFailure $failure, bool $isPreview): string
    {
        $this->errors->report($failure->error, $failure->context());

        $message = $this->isDebug ? $failure->detail() : $failure->message();

        if ($isPreview) {
            $this->preview->fail($message);

            return '';
        }

        return $this->isDebug
            ? sprintf('<div class="%s" role="alert">%s</div>', self::WARNING_CLASS, htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE))
            : '';
    }

    /**
     * The name of a `WP_Block`, read as a plain object: the Application layer knows no WordPress class.
     */
    private static function blockName(?object $block): ?string
    {
        $name = $block !== null && property_exists($block, 'name') ? $block->name : null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
