<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Contracts\WordPressRuntime;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;

/**
 * Adapter: makes WordPress load the overridden files of a block through the handles of its `block.json`.
 *
 * The iframed editor of WordPress (7.0+, when every block has `apiVersion: 3`) loads into its iframe only the assets
 * of the registered block types (`style_handles`, `editor_style_handles`) and those enqueued on `enqueue_block_assets`;
 * the site loads the same handles. So the file is replaced where both read it: when WordPress reads the `block.json`
 * (`block_type_metadata`), before it registers the handles. For each field whose file the chain overrides, the handle
 * WordPress would have generated (`hexablock-card-style`) is registered with the URL of the override, and the field
 * names that handle instead of the block's `file:` entries. WordPress then finds a handle, not a file, and keeps it.
 *
 * The filter runs after the metadata merge of a partial `block.json` (priority 10), so a field the merge changed is the
 * one rewritten, and it touches only the three asset fields: another callback of the same filter is not disturbed.
 */
final class BlockAssetHooks
{
    public const int PRIORITY = 20;

    /** @var array<string, list<non-empty-string>> the classic scripts the overridden view script of each block needs */
    private array $scripts = [];

    public function __construct(
        public readonly BlockAssetOverrides $overrides,
        private readonly AssetUrlChain $urls,
        private readonly WordPressRuntime $runtime = new GlobalWordPressRuntime,
    ) {}

    /**
     * Hooks into WordPress. Call it before the blocks are registered (before `init`).
     */
    public function register(): void
    {
        add_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
        add_filter('render_block', [$this, 'enqueueScripts'], 10, 2);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
        remove_filter('render_block', [$this, 'enqueueScripts'], 10);
    }

    /**
     * The callback of `block_type_metadata`. It runs while the blocks register: a filter callback that returns
     * something else than a path or a URL is reported in debug mode, and the block keeps its own files, instead of an
     * exception that would stop every page of the site.
     */
    public function filter(mixed $metadata): mixed
    {
        if (! is_array($metadata)) {
            return $metadata;
        }

        try {
            $overrides = $this->overrides->find($metadata);
        } catch (InvalidOverrideFilterResultException $exception) {
            self::warnAboutFilter($exception);

            return $metadata;
        }

        foreach ($overrides as $override) {
            try {
                $asset = $this->urls->url($override->file->path, $override->block);
            } catch (InvalidOverrideFilterResultException $exception) {
                self::warnAboutFilter($exception);

                continue;
            }

            if (! $asset instanceof AssetUrl) {
                wp_trigger_error('', sprintf(
                    'HexaBlock: no URL for %s, which overrides the "%s" of the block "%s"; the block keeps its own file. Move the file under a theme, a plugin or the content directory, or give its URL with the "%s" filter.',
                    $override->file->path,
                    $override->field->value,
                    $override->block,
                    AssetUrlChain::FILTER,
                ), E_USER_WARNING);

                continue;
            }

            $handle = generate_block_asset_handle($override->block, $override->field->value);

            if ($override->field === BlockAssetField::ViewScriptModule) {
                $this->registerModule($handle, $asset, $metadata);
                $this->scripts[$override->block] = $asset->scripts;
            } else {
                $this->registerStyle($handle, $asset);
            }

            $metadata[$override->field->value] = $override->field->replaceFiles($metadata[$override->field->value] ?? null, $handle);
        }

        return $metadata;
    }

    private static function warnAboutFilter(InvalidOverrideFilterResultException $exception): void
    {
        wp_trigger_error('', sprintf('HexaBlock: %s The block keeps its own file.', $exception->getMessage()), E_USER_WARNING);
    }

    /**
     * The callback of `render_block`: a block whose view script was overridden by a Vite build gets, on the page, the
     * classic scripts that build turned its `@wordpress/*` imports into (`wp-dom-ready`). A script module cannot depend
     * on a classic script, so they are enqueued when the block renders, as WordPress enqueues the module itself.
     */
    public function enqueueScripts(mixed $content, mixed $block): mixed
    {
        $name = is_array($block) ? ($block['blockName'] ?? null) : null;

        if (is_string($name)) {
            foreach ($this->scripts[$name] ?? [] as $script) {
                wp_enqueue_script($script);
            }
        }

        return $content;
    }

    /**
     * Registers the stylesheet as WordPress registers the `style.css` of a block: with its path, so a small one may be
     * printed inline, and its `-rtl.css` sibling on a right-to-left site.
     */
    private function registerStyle(string $handle, AssetUrl $asset): void
    {
        if (wp_style_is($handle, 'registered')) {
            wp_deregister_style($handle);
        }

        if (! wp_register_style($handle, $asset->url, [], $asset->version)) {
            return;
        }

        if ($asset->path === null) {
            return;
        }

        wp_style_add_data($handle, 'path', $asset->path);

        $rtl = substr($asset->path, 0, -strlen('.css')).'-rtl.css';

        if (is_rtl() && is_file($rtl)) {
            wp_style_add_data($handle, 'rtl', 'replace');
            wp_style_add_data($handle, 'suffix', '');
            wp_style_add_data($handle, 'path', $rtl);
        }
    }

    /**
     * Registers the script module as WordPress registers the `view.js` of a block: with the dependencies and version
     * of its `view.asset.php` when a build wrote one, and the loading of a block that uses the Interactivity API.
     *
     * @param  array<array-key, mixed>  $metadata
     */
    private function registerModule(string $id, AssetUrl $asset, array $metadata): void
    {
        $dependencies = [];
        $version = $asset->version;
        $assetFile = $asset->path === null ? null : substr($asset->path, 0, -strlen('.js')).'.asset.php';

        if ($assetFile !== null && is_file($assetFile)) {
            $built = require $assetFile;
            $dependencies = is_array($built) && is_array($built['dependencies'] ?? null) ? self::moduleDependencies($built['dependencies']) : [];
            $version = is_array($built) && is_string($built['version'] ?? null) ? $built['version'] : $version;
        }

        $supports = is_array($metadata['supports'] ?? null) ? $metadata['supports'] : [];
        $interactivity = $supports['interactivity'] ?? null;
        $interactive = $interactivity === true || (is_array($interactivity) && ($interactivity['interactive'] ?? false) === true);
        $clientNavigation = $interactivity === true || (is_array($interactivity) && ($interactivity['clientNavigation'] ?? false) === true);

        wp_deregister_script_module($id);
        wp_register_script_module($id, $asset->url, $dependencies, $version ?? false, $interactive ? ['fetchpriority' => 'low', 'in_footer' => true] : []);

        // WordPress 6.9+: earlier, WordPress does not mark the module of a block either.
        if ($interactive && $clientNavigation && $this->runtime->version()->isAtLeast('6.9')) {
            wp_interactivity()->add_client_navigation_support_to_script_module($id);
        }
    }

    /**
     * The dependencies a `view.asset.php` lists, in the forms `wp_register_script_module()` takes: a module ID, or an
     * array with an `id` and an `import` mode.
     *
     * @param  array<array-key, mixed>  $listed
     * @return list<string|array<string, string>>
     */
    private static function moduleDependencies(array $listed): array
    {
        $dependencies = [];

        foreach ($listed as $dependency) {
            if (is_string($dependency) && $dependency !== '') {
                $dependencies[] = $dependency;
            } elseif (is_array($dependency) && is_string($dependency['id'] ?? null)) {
                $dependencies[] = array_filter(
                    ['id' => $dependency['id'], 'import' => is_string($dependency['import'] ?? null) ? $dependency['import'] : null],
                    is_string(...),
                );
            }
        }

        return $dependencies;
    }
}
