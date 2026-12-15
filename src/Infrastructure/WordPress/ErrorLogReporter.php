<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Throwable;

/**
 * Adapter: writes the error to the PHP error log, which WordPress points at wp-content/debug.log when WP_DEBUG_LOG is
 * on. One line per error, with its context and where its first cause was thrown (inside the view, not where the engine
 * wrapped it); the trace stays out, to keep the log readable.
 */
final class ErrorLogReporter implements ErrorReporter
{
    public function report(Throwable $error, array $context = []): void
    {
        $where = implode(', ', array_map(
            static fn (string $key, string $value): string => sprintf('%s: %s', $key, $value),
            array_keys($context),
            $context,
        ));

        $cause = $error;

        while ($cause->getPrevious() instanceof Throwable) {
            $cause = $cause->getPrevious();
        }

        error_log(sprintf(
            'HexaBlock: %s%s: %s in %s:%d',
            $where !== '' ? "({$where}) " : '',
            $error::class,
            $error->getMessage(),
            $cause->getFile(),
            $cause->getLine(),
        ));
    }
}
