<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Assets;

/**
 * Where the browser loads a file of a block from.
 */
final readonly class AssetUrl
{
    /**
     * @param  string|null  $version  appended to the URL to bust the browser cache; null when the URL already changes
     *                                with the file (a Vite build) or must not change (a dev server)
     * @param  string|null  $path  the file on disk the URL serves, when it serves one as it is: WordPress may then print
     *                             a small stylesheet inline, or use its `-rtl.css` sibling
     * @param  list<non-empty-string>  $scripts  classic scripts the file needs on the page, such as `wp-dom-ready`
     * @param  list<non-empty-string>  $styles  the URLs of the stylesheets a built script imports (the `css` of its entry
     *                                          and of its chunks in a Vite manifest), loaded with it
     */
    public function __construct(
        public string $url,
        public ?string $version = null,
        public ?string $path = null,
        public array $scripts = [],
        public array $styles = [],
    ) {}

    /**
     * The same file, served from another URL (a CDN): its version, path, scripts and stylesheets stay.
     */
    public function movedTo(string $url): self
    {
        return new self($url, $this->version, $this->path, $this->scripts, $this->styles);
    }
}
