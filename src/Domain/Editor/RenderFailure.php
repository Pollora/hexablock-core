<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Editor;

use Throwable;

/**
 * A block whose view threw while it rendered.
 *
 * What a visitor or an editor may read of it depends on the site: {@see message()} names no file and no error, and is
 * all that is shown outside debug mode; {@see detail()} is for debug mode and for the log.
 */
final readonly class RenderFailure
{
    /**
     * @param  ?string  $path  the view that failed, or null when the block has no view
     */
    public function __construct(
        public ?string $path,
        public Throwable $error,
        public ?string $blockName = null,
    ) {}

    /**
     * Shown outside debug mode: says what failed, never why.
     */
    public function message(): string
    {
        return $this->blockName !== null
            ? sprintf('The block "%s" could not be rendered.', $this->blockName)
            : 'This block could not be rendered.';
    }

    /**
     * Shown in debug mode: the message, then the class and the message of the error.
     */
    public function detail(): string
    {
        return sprintf('%s %s: %s', $this->message(), $this->error::class, $this->error->getMessage());
    }

    /**
     * @return array<string, string>
     */
    public function context(): array
    {
        return array_filter(['block' => $this->blockName, 'view' => $this->path], static fn (?string $value): bool => $value !== null);
    }
}
