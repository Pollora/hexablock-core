<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Infrastructure\WordPress\ErrorLogReporter;

it('writes one line per error to the PHP error log, with its context', function (): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'hexablock-log');
    $previous = ini_set('error_log', $log);

    try {
        $error = new RuntimeException('The view broke.');
        (new ErrorLogReporter)->report($error, ['block' => 'acme/card', 'view' => '/views/card.php']);

        $written = (string) file_get_contents($log);
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($log);
    }

    expect($written)->toContain(sprintf(
        'HexaBlock: (block: acme/card, view: /views/card.php) RuntimeException: The view broke. in %s:%d',
        __FILE__,
        $error->getLine(),
    ))->and(substr_count(trim($written), "\n"))->toBe(0);
});

it('says where the first cause of a wrapped error was thrown', function (): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'hexablock-log');
    $previous = ini_set('error_log', $log);

    try {
        $cause = new LogicException('Missing title.');
        (new ErrorLogReporter)->report(new RuntimeException('The view failed: Missing title.', 0, $cause));

        $written = (string) file_get_contents($log);
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($log);
    }

    expect($written)->toContain(sprintf('HexaBlock: RuntimeException: The view failed: Missing title. in %s:%d', __FILE__, $cause->getLine()));
});
