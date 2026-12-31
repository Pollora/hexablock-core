<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

/**
 * Port: a source of URLs that keeps what it read from the site (the directories of WordPress, the active theme) for
 * the request, and reads it again once flushed.
 */
interface FlushableAssetUrls extends AssetUrls
{
    /** Forgets what was read from the site: the next URL reads it again. */
    public function flush(): void;
}
