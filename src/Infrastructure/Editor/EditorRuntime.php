<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

/**
 * The editor script of server-rendered blocks: resources/js/block-editor.js, which defines `window.hexablock.blocks`.
 *
 * It is registered as a script handle without a URL, and printed as that handle's inline script: nothing under vendor/
 * has a public URL, and the script needs no build. A block's editor script lists {@see self::HANDLE} in its
 * dependencies, and calls `hexablock.blocks.edit(metadata)` and `hexablock.blocks.save`.
 */
final readonly class EditorRuntime
{
    /** The script handle an editor script depends on. */
    public const string HANDLE = 'hexablock-block-editor';

    /** WordPress scripts the runtime uses. */
    private const array DEPENDENCIES = ['wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-compose', 'wp-data', 'wp-element'];

    /**
     * @param  bool  $isDebug  in debug mode, the runtime warns in the editor about views it cannot edit as they are
     */
    public function __construct(
        private string $scriptPath = __DIR__.'/../../../resources/js/block-editor.js',
        private bool $isDebug = false,
    ) {}

    /**
     * Registers the handle on `init`, or right away when `init` has run.
     */
    public function listen(): self
    {
        if (did_action('init') > 0) {
            $this->register();
        } else {
            add_action('init', [$this, 'register']);
        }

        return $this;
    }

    /**
     * Registers the handle and its inline script, unless the handle is already registered.
     */
    public function register(): void
    {
        if (wp_script_is(self::HANDLE, 'registered')) {
            return;
        }

        $script = is_file($this->scriptPath) && is_readable($this->scriptPath) ? file_get_contents($this->scriptPath) : false;

        if ($script === false) {
            return;
        }

        wp_register_script(self::HANDLE, false, self::DEPENDENCIES, null, true);
        wp_add_inline_script(self::HANDLE, sprintf('window.hexablock = window.hexablock || {}; window.hexablock.debug = %s;', $this->isDebug ? 'true' : 'false'), 'before');
        wp_add_inline_script(self::HANDLE, $script);
    }
}
