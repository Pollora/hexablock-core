<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\WordPressRuntime;
use Pollora\HexaBlock\Core\Domain\WordPressVersion;

/**
 * Adapter: reads the version of the WordPress that is loaded, from `$wp_version` as wp-includes/version.php sets it.
 */
final class GlobalWordPressRuntime implements WordPressRuntime
{
    public function version(): WordPressVersion
    {
        return WordPressVersion::fromString(get_bloginfo('version'));
    }
}
