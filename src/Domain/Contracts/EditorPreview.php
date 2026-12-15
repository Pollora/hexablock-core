<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: whether blocks are being rendered for the block editor's preview, rather than for the page.
 *
 * In a preview, a view's `<InnerBlocks />` tag stays in its output for the editor runtime to turn into editable inner
 * blocks, and the view gets `$isPreview` set to true. A preview that failed is told to the editor through {@see fail()}.
 */
interface EditorPreview
{
    public function isActive(): bool;

    /**
     * Marks the preview being rendered as failed: the editor shows `$message` on the block instead of its HTML.
     */
    public function fail(string $message): void;
}
