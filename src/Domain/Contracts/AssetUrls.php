<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;

/**
 * Port: turns a file on disk into the URL the browser loads it from.
 */
interface AssetUrls
{
    /** The URL of the file, or null when this source cannot serve it. */
    public function url(string $path): ?AssetUrl;
}
