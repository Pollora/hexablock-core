<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;
use Pollora\HexaBlock\Core\Infrastructure\Editor\EditorRuntime;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

it('registers the runtime as a handle without a URL, printed inline', function (): void {
    $registered = [];
    $inline = [];

    Functions\when('wp_script_is')->justReturn(false);
    Functions\when('wp_register_script')->alias(function (string $handle, $src, array $deps, $version, $inFooter) use (&$registered): bool {
        $registered[$handle] = ['src' => $src, 'deps' => $deps, 'inFooter' => $inFooter];

        return true;
    });
    Functions\when('wp_add_inline_script')->alias(function (string $handle, string $script, string $position = 'after') use (&$inline): bool {
        $inline[$handle][$position] = $script;

        return true;
    });

    (new EditorRuntime)->register();

    // Nothing under vendor/ has a public URL: the script travels inline.
    expect($registered[EditorRuntime::HANDLE]['src'])->toBeFalse()
        ->and($registered[EditorRuntime::HANDLE]['deps'])->toContain('wp-block-editor', 'wp-api-fetch', 'wp-compose', 'wp-data', 'wp-element')
        ->and($registered[EditorRuntime::HANDLE]['inFooter'])->toBeTrue()
        ->and($inline[EditorRuntime::HANDLE]['after'])->toContain('root.hexablock.blocks = {', 'edit: edit,', 'save: save,')
        ->and($inline[EditorRuntime::HANDLE]['before'])->toBe('window.hexablock = window.hexablock || {}; window.hexablock.debug = false;');
});

it('reads the marker attribute, the token and the context parameter the server writes and reads', function (): void {
    $script = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/block-editor.js');

    expect($script)->toContain("SLOT_ATTRIBUTE = '".InnerBlocksTag::SLOT_ATTRIBUTE."'")
        ->toContain("CONTEXT_PARAMETER = '".RestBlockPreview::CONTEXT_PARAMETER."'")
        ->toContain("TOKEN_ATTRIBUTE = '".InnerBlocksTag::TOKEN_ATTRIBUTE."'")
        ->toContain('TOKEN_COMMENT = /^'.InnerBlocksTag::TOKEN_COMMENT.'([a-f0-9]{32})$/');
});

it('registers it once', function (): void {
    Functions\when('wp_script_is')->justReturn(true);
    Functions\expect('wp_register_script')->never();

    (new EditorRuntime)->register();
});

it('registers nothing when the script is missing', function (): void {
    Functions\when('wp_script_is')->justReturn(false);
    Functions\expect('wp_register_script')->never();

    (new EditorRuntime('/nonexistent/block-editor.js'))->register();
});

it('registers on init when init has not run yet', function (): void {
    Functions\when('did_action')->justReturn(0);
    Functions\expect('wp_register_script')->never();
    $runtime = new EditorRuntime;
    Actions\expectAdded('init')->once()->with([$runtime, 'register']);

    expect($runtime->listen())->toBe($runtime);
});

it('registers right away when init has run', function (): void {
    Functions\when('did_action')->justReturn(1);
    Functions\when('wp_script_is')->justReturn(false);
    Functions\when('wp_add_inline_script')->justReturn(true);
    Functions\expect('wp_register_script')->once()->andReturn(true);
    Actions\expectAdded('init')->never();

    (new EditorRuntime)->listen();
});

it('tells the runtime about debug mode, before its script', function (): void {
    $before = null;

    Functions\when('wp_script_is')->justReturn(false);
    Functions\when('wp_register_script')->justReturn(true);
    Functions\when('wp_add_inline_script')->alias(function (string $handle, string $script, string $position = 'after') use (&$before): bool {
        if ($position === 'before') {
            $before = $script;
        }

        return true;
    });

    (new EditorRuntime(isDebug: true))->register();

    expect($before)->toBe('window.hexablock = window.hexablock || {}; window.hexablock.debug = true;');
});
