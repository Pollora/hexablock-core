<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Infrastructure\Election\AdminDebugMessages;

require_once __DIR__.'/ElectionDoubles.php';

beforeEach(function (): void {
    wire_election_hooks();
    Functions\stubEscapeFunctions();
    $this->log = tempnam(sys_get_temp_dir(), 'hexablock-log');
    $this->previousLog = ini_set('error_log', $this->log);
});

afterEach(function (): void {
    ini_set('error_log', (string) $this->previousLog);
    unlink($this->log);
});

/**
 * What admin_notices prints for a user who can, or cannot, manage_options.
 */
function admin_notices_for(bool $canManageOptions): string
{
    Functions\when('current_user_can')->alias(static fn (string $capability): bool => $capability === 'manage_options' && $canManageOptions);
    ob_start();
    fire_hook('admin_notices');

    return (string) ob_get_clean();
}

it('says nothing, and logs nothing, without WP_DEBUG', function (): void {
    $messages = new AdminDebugMessages(debug: false, log: true);

    $messages->info('Two copies found.');
    $messages->warning('A block is ignored.');

    expect(wp_hook('admin_notices')->callbacks)->toBe([])
        ->and(admin_notices_for(true))->toBe('')
        ->and((string) file_get_contents($this->log))->toBe('');
});

it('prints nothing when a message is raised, only on admin_notices', function (): void {
    $messages = new AdminDebugMessages(debug: true);

    ob_start();
    $messages->info('Two copies found.');
    $messages->warning('A block <b>is</b> ignored.');
    $printed = (string) ob_get_clean();

    expect($printed)->toBe('')
        ->and(wp_hook('admin_notices')->callbacks[10])->toHaveCount(1)
        ->and(admin_notices_for(true))->toBe(
            '<div class="notice notice-info"><p><strong>hexablock-core</strong>: Two copies found.</p></div>'
            .'<div class="notice notice-warning"><p><strong>hexablock-core</strong>: A block &lt;b&gt;is&lt;/b&gt; ignored.</p></div>',
        );
});

it('shows the notice only to users who can manage_options', function (): void {
    (new AdminDebugMessages(debug: true))->warning('A block is ignored.');

    expect(admin_notices_for(false))->toBe('');
});

it('writes each message to the debug log when WP_DEBUG_LOG is on, and only then', function (bool $log, string $expected): void {
    $messages = new AdminDebugMessages(debug: true, log: $log);

    $messages->info('Two copies found.');
    $messages->warning('A block is ignored.');

    expect(preg_replace('/^\[[^\]]+\] /m', '', (string) file_get_contents($this->log)))->toBe($expected);
})->with([
    'WP_DEBUG_LOG on' => [true, "hexablock-core: Two copies found.\nhexablock-core: A block is ignored.\n"],
    'WP_DEBUG_LOG off' => [false, ''],
]);

it('reads WP_DEBUG from the environment: off in the unit suite', function (): void {
    expect(defined('WP_DEBUG'))->toBeFalse();

    AdminDebugMessages::fromEnvironment()->warning('A block is ignored.');

    expect(wp_hook('admin_notices')->callbacks)->toBe([]);
});
