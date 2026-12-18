<?php

declare(strict_types=1);

/*
 * The tests of the editor runtime itself (tests/js/block-editor.test.js) run with Node's test runner, which needs no npm
 * package: they run here so that `composer test` and CI run them with the PHP suite.
 */

it('passes the tests of the editor runtime under Node', function (): void {
    $root = dirname(__DIR__, 3);
    $process = @proc_open(['node', '--test', $root.'/tests/js/block-editor.test.js'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root);

    if (! is_resource($process)) {
        throw new RuntimeException('Node.js (the node command) is needed to run the tests of the editor runtime.');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(0, (string) $output)
        ->and($output)->toMatch('/^# fail 0$|^ℹ fail 0$/m');
});
