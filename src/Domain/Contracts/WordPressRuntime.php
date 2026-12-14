<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Pollora\HexaBlock\Core\Domain\WordPressVersion;

/**
 * Port: what the engine needs to know about the WordPress it runs in.
 */
interface WordPressRuntime
{
    public function version(): WordPressVersion;
}
