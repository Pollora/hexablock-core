<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Editor;

use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;
use Pollora\HexaBlock\Core\Domain\Editor\RenderFailure;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Throwable;

/**
 * Renders the view of a server-rendered block, the same way in the editor and on the page, whatever its engine.
 *
 * The view gets `$isPreview` from the {@see EditorPreview}. On the page, its `<InnerBlocks />` tag gives way to the
 * inner blocks; in the editor's preview the tag stays, for the editor runtime to make the inner blocks editable there.
 *
 * A view that throws never takes the page down: the error goes to the {@see ErrorReporter}, and the block renders as
 * nothing on the page, as a visible warning in debug mode, and as an error message on the block in the editor. Only
 * debug mode shows what the error was.
 */
final readonly class BlockRenderer
{
    /** Class of the warning that stands for a failed block on the page, in debug mode. */
    public const string WARNING_CLASS = 'hexablock-render-error';

    public function __construct(
        private ViewRenderer $renderer,
        private EditorPreview $preview,
        private ErrorReporter $errors,
        private bool $isDebug = false,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $context  block-specific variables, keyed by variable name
     */
    public function render(string $path, array $attributes = [], string $content = '', ?object $block = null, array $context = []): string
    {
        $isPreview = $this->preview->isActive();

        try {
            $html = $this->renderer->render($path, new ViewContext($attributes, $content, $block, $isPreview, $context));
        } catch (Throwable $throwable) {
            return $this->fail(new RenderFailure($path, $throwable, self::blockName($block)), $isPreview);
        }

        return $isPreview ? $html : InnerBlocksTag::replace($html, $content);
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
