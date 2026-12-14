<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Infrastructure\WordPress\GlobalWordPressRuntime;

it('runs on a supported WordPress', function (): void {
    global $wp_version;

    $version = (new GlobalWordPressRuntime)->version();

    expect($version->isSupported())->toBeTrue()
        ->and($version->isAtLeast((string) $wp_version))->toBeTrue();
});
