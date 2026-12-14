<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\GlobalWordPressRuntime;

it('reads the version of the loaded WordPress', function (): void {
    Functions\expect('get_bloginfo')->once()->with('version')->andReturn('7.1-RC2');

    expect((new GlobalWordPressRuntime)->version()->toString())->toBe('7.1.0');
});
