<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Contracts;

use Throwable;

/**
 * Port: where the engine reports an error it recovered from, such as a block view that threw.
 *
 * The page goes on without the failed part, so this report is the only trace of the error: the WordPress adapter
 * writes it to the PHP error log, and an integration plugs its own logger (Laravel's, in Pollora) instead.
 */
interface ErrorReporter
{
    /**
     * @param  array<string, string>  $context  what was being done, such as the block name and the view path
     */
    public function report(Throwable $error, array $context = []): void;
}
