<?php

declare(strict_types=1);

use Brain\Monkey;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| No framework to boot. In the unit suite, WordPress functions are stubbed
| with Brain Monkey and Mockery's expectations count as assertions. The
| integration suite (tests/Integration) runs against a real WordPress and
| does not load this file (see phpunit.integration.xml).
|
*/

pest()->beforeEach(function (): void {
    Monkey\setUp();
})->afterEach(function (): void {
    if ($container = Mockery::getContainer()) {
        $this->addToAssertionCount($container->mockery_getExpectationCount());
    }

    Monkey\tearDown();
})->in('Unit');
