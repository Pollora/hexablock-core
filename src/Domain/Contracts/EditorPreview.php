<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: which block the block editor's preview being served renders, if any.
 *
 * Only that block renders as a preview: its view gets `$isPreview` set to true, and its `<InnerBlocks />` tag gives way
 * to the marker the editor runtime turns into editable inner blocks. A preview that failed is told to the editor through
 * {@see fail()}.
 */
interface EditorPreview
{
    /**
     * Whether the request being served is the editor's preview of the block named `$blockName`.
     */
    public function isPreviewing(string $blockName): bool;

    /**
     * Marks the preview being rendered as failed: the editor shows `$message` on the block instead of its HTML.
     */
    public function fail(string $message): void;
}
