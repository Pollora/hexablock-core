<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\WordPress;

use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Application\Assets\BlockAssetOverrides;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetField;
use Pollora\HexaBlock\Core\Domain\Assets\BlockAssetOverride;
use Pollora\HexaBlock\Core\Domain\Contracts\WordPressRuntime;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnavailableAssetBuildException;

/**
 * Adapter: makes WordPress load the overridden files of a block through the handles of its `block.json`.
 *
 * The iframed editor of WordPress (7.0+, when every block has `apiVersion: 3`) loads into its iframe only the assets
 * of the registered block types (`style_handles`, `editor_style_handles`) and those enqueued on `enqueue_block_assets`;
 * the site loads the same handles. So the file is replaced where both read it: when WordPress reads the `block.json`
 * (`block_type_metadata`), before it registers the handles. For each field whose file the chain overrides, the override
 * is registered under a handle of its own (`hexablock-override/hexablock/card/style`), and that handle takes the place of
 * the entry of the block it stands for (`file:./style.css`). WordPress then finds a handle, not a file, and keeps it;
 * the other entries of the field (`wp-components`, `file:./extra.css`) are left to WordPress.
 *
 * The handle is outside the scheme of the handles WordPress generates (`hexablock-card-style`, `-2`...: a block name has
 * no second slash): `register_block_style_handle()` returns a generated handle as soon as it is registered, whatever
 * the entry at that index, so an override registered under one would take the place of a named handle.
 *
 * The filter runs after the metadata merge of a partial `block.json` (priority 10), so a field the merge changed is the
 * one rewritten, and it touches only the three asset fields: another callback of the same filter is not disturbed.
 */
final class BlockAssetHooks
{
    public const int PRIORITY = 20;

    /**
     * The classic scripts the overridden view script of each block needs. Shared by every set of hooks: the last set
     * that registers the module of a block says what it needs.
     *
     * @var array<string, list<non-empty-string>>
     */
    private static array $scripts = [];

    /**
     * The handles of the stylesheets the overridden view script of each block imports, shared as `$scripts`.
     *
     * @var array<string, list<string>>
     */
    private static array $styles = [];

    /**
     * The file of the block each field named before a set of hooks put the override there (`build/view.js`), by
     * block, field and `block.json`: shared by every set of hooks of this copy of the engine, so that a later set
     * still finds it in a field that names the handle of the override only.
     *
     * @var array<string, string|null>
     */
    private static array $originals = [];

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
        add_filter('render_block', [$this, 'enqueueDependencies'], 10, 2);
        add_action('switch_theme', [$this, 'forgetThemes'], 10, 0);
        add_action('switch_blog', [$this, 'forgetThemes'], 10, 0);
    }

    public function unregister(): void
    {
        remove_filter('block_type_metadata', [$this, 'filter'], self::PRIORITY);
        remove_filter('render_block', [$this, 'enqueueDependencies'], 10);
        remove_action('switch_theme', [$this, 'forgetThemes'], 10);
        remove_action('switch_blog', [$this, 'forgetThemes'], 10);
    }

    /**
     * The callback of `switch_theme` and `switch_blog`: the folders of the active theme, which the override chain and
     * the sources of URLs read once, are read again for the next block registered in the request. The resolver may be
     * shared with the views: a view rendered after a switch to another site (`switch_to_blog()`) is then the one of
     * that site's theme, as WordPress renders the templates of the site switched to.
     */
    public function forgetThemes(): void
    {
        $this->overrides->forgetThemes();
        $this->urls->flush();
    }

    /**
     * The handle an override of the field of the block is registered under.
     */
    public static function handle(string $block, BlockAssetField $field): string
    {
        return 'hexablock-override/'.$block.'/'.match ($field) {
            BlockAssetField::Style => 'style',
            BlockAssetField::EditorStyle => 'editor-style',
            BlockAssetField::ViewScriptModule => 'view-script-module',
        };
    }

    /**
     * The callback of `block_type_metadata`. It runs while the blocks register: a filter callback that returns
     * something else than a path or a URL, or a build that cannot serve the file, is reported in debug mode, and the
     * block keeps its own file, instead of an exception that would stop every page of the site.
     */
    public function filter(mixed $metadata): mixed
    {
        if (! is_array($metadata)) {
            return $metadata;
        }

        $name = $metadata['name'] ?? null;

        // The first set of hooks to read a block in this registration (the field does not name the override yet)
        // forgets what an earlier registration of the block in the request needed: the module registered below says
        // it again, and a block whose view script is not overridden this time needs nothing.
        if (is_string($name) && ! self::holds($metadata[BlockAssetField::ViewScriptModule->value] ?? null, self::handle($name, BlockAssetField::ViewScriptModule))) {
            unset(self::$scripts[$name], self::$styles[$name]);
        }

        try {
            $overrides = $this->overrides->find($metadata);
        } catch (InvalidOverrideFilterResultException $exception) {
            self::warn($exception->getMessage());

            return $metadata;
        }

        foreach ($overrides as $override) {
            $handle = self::handle($override->block, $override->field);
            $value = $metadata[$override->field->value] ?? null;
            $key = $override->block."\0".$override->field->value."\0".(is_string($metadata['file'] ?? null) ? $metadata['file'] : '');

            // Another set of hooks (a plugin and a theme may each register theirs) may have put the override in the
            // field already: the field no longer names the block's own file, so the file the first set read is used,
            // and its view.asset.php still gives the dependencies. The handle is registered again with the URL this
            // set gives: the last set wins, as the theme, loaded after the plugins, registers its hooks last.
            $taken = self::holds($value, $handle);

            if (! $taken) {
                self::$originals[$key] = $override->field->fileIn($value);
            }

            $original = $taken ? (self::$originals[$key] ?? null) : $override->field->fileIn($value);

            if ($override->field === BlockAssetField::ViewScriptModule && self::loadsViewAsClassicScript($metadata, $original)) {
                self::warn(sprintf(
                    '%s overrides the view.js of the block "%s", which loads it as a classic script ("viewScript" or "script"), not as a script module: the override is not loaded, or both would run.',
                    $override->file->path,
                    $override->block,
                ), $taken);

                continue;
            }

            try {
                $asset = $this->urls->url($override->file->path, $override->block);
            } catch (InvalidOverrideFilterResultException|UnavailableAssetBuildException $exception) {
                self::warn($exception->getMessage(), $taken);

                continue;
            }

            if (! $asset instanceof AssetUrl) {
                self::warn(sprintf(
                    'no URL for %s, which overrides the "%s" of the block "%s". Move the file under a theme, a plugin or the content directory (a theme outside it, as in Pollora or in a theme directory registered elsewhere with register_theme_directory(), has no URL WordPress can give: it serves its files through its Vite build), or give its URL with the "%s" filter.',
                    $override->file->path,
                    $override->field->value,
                    $override->block,
                    AssetUrlChain::FILTER,
                ), $taken);

                continue;
            }

            if ($override->field === BlockAssetField::ViewScriptModule) {
                $this->registerModule($handle, $asset, $override, $metadata, $original);
            } else {
                $this->registerStyle($handle, $asset);
            }

            $field = $override->field->value;
            $metadata[$field] = $override->field->replaceEntry($metadata[$field] ?? null, $handle);

            if ($override->field !== BlockAssetField::ViewScriptModule && ! $taken) {
                self::warnAboutTakenHandle($override, $metadata[$field], $handle);
            }
        }

        return $metadata;
    }

    /**
     * The callback of `render_block`: a block whose view script was overridden by a Vite build gets, on the page, the
     * stylesheets that script imports and the classic scripts the build turned its `@wordpress/*` imports into
     * (`wp-dom-ready`). A script module can depend on neither, so they are enqueued when the block renders, as
     * WordPress enqueues the module itself.
     */
    public function enqueueDependencies(mixed $content, mixed $block): mixed
    {
        $name = is_array($block) ? ($block['blockName'] ?? null) : null;

        if (is_string($name)) {
            foreach (self::$scripts[$name] ?? [] as $script) {
                wp_enqueue_script($script);
            }

            foreach (self::$styles[$name] ?? [] as $style) {
                wp_enqueue_style($style);
            }
        }

        return $content;
    }

    /**
     * Whether the block loads its `view.js` as a classic script (`"viewScript": "file:./view.js"`, or `script`) and not
     * as a script module: an override registered as a module would run next to it.
     *
     * @param  array<array-key, mixed>  $metadata
     * @param  string|null  $module  the view script the `viewScriptModule` field of the block names
     */
    private static function loadsViewAsClassicScript(array $metadata, ?string $module): bool
    {
        $field = BlockAssetField::ViewScriptModule;

        return $module === null
            && ($field->fileIn($metadata['viewScript'] ?? null) !== null || $field->fileIn($metadata['script'] ?? null) !== null);
    }

    /**
     * Whether the value of a field names the handle (`"hexablock-override/..."`, or a list that holds it).
     */
    private static function holds(mixed $value, string $handle): bool
    {
        return $value === $handle || (is_array($value) && in_array($handle, $value, true));
    }

    /**
     * @param  bool  $taken  whether an earlier set of hooks already registered the override, which then stays
     */
    private static function warn(string $message, bool $taken = false): void
    {
        wp_trigger_error('', sprintf(
            'HexaBlock: %s %s',
            rtrim($message, '.').'.',
            $taken ? 'The override an earlier set of hooks registered stays.' : 'The block keeps its own file.',
        ), E_USER_WARNING);
    }

    /**
     * `register_block_style_handle()` returns the handle it would generate for an index as soon as that handle is
     * registered, whatever the entry at that index: if another code registered it (or the block was already registered
     * once during the request), WordPress loads it instead of the override.
     *
     * @param  string|list<mixed>  $value
     */
    private static function warnAboutTakenHandle(BlockAssetOverride $override, string|array $value, string $handle): void
    {
        $index = is_string($value) ? 0 : array_search($handle, $value, true);
        $generated = is_int($index) ? generate_block_asset_handle($override->block, $override->field->value, $index) : null;

        if ($generated !== null && wp_style_is($generated, 'registered')) {
            wp_trigger_error('', sprintf(
                'HexaBlock: the style handle "%s" is already registered, so WordPress loads it instead of %s, which overrides the "%s" of the block "%s". Register the block before that handle, or only once.',
                $generated,
                $override->file->path,
                $override->field->value,
                $override->block,
            ), E_USER_WARNING);
        }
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
     * Registers the script module as WordPress registers the `view.js` of a block, with the loading of a block that
     * uses the Interactivity API. Its dependencies (the modules it imports, such as `@wordpress/interactivity`, which
     * WordPress adds to the import map) come from the `view.asset.php` next to the override when there is one, and
     * otherwise from the `view.asset.php` of the block: an override that imports what the block's script imports needs
     * nothing more. The version is that of the override's own `view.asset.php`, or of the file; none for a file whose
     * URL already changes with it (a Vite build) or must not change (a dev server).
     *
     * @param  array<array-key, mixed>  $metadata
     * @param  string|null  $replaced  the view script of the block the override replaces, from the folder of its
     *                                 `block.json` (`view.js`, `build/view.js`): its `.asset.php` sits next to it
     */
    private function registerModule(string $id, AssetUrl $asset, BlockAssetOverride $override, array $metadata, ?string $replaced): void
    {
        $own = self::assetFile($override->file->path);
        $block = is_string($metadata['file'] ?? null) ? self::assetFile(dirname($metadata['file']).'/'.($replaced ?? BlockAssetField::ViewScriptModule->fileName())) : null;
        $version = $asset->version;
        $dependencies = [];

        if ($own !== null) {
            $built = self::readAssetFile($own);
            $dependencies = $built['dependencies'];
            $version = $built['version'] ?? $version;
        } elseif ($block !== null) {
            $dependencies = self::readAssetFile($block)['dependencies'];
        }

        $supports = is_array($metadata['supports'] ?? null) ? $metadata['supports'] : [];
        $interactivity = $supports['interactivity'] ?? null;
        $interactive = $interactivity === true || (is_array($interactivity) && ($interactivity['interactive'] ?? false) === true);
        $clientNavigation = $interactivity === true || (is_array($interactivity) && ($interactivity['clientNavigation'] ?? false) === true);

        wp_deregister_script_module($id);
        // null, not false: false would append the version of WordPress.
        wp_register_script_module($id, $asset->url, $dependencies, $version, $interactive ? ['fetchpriority' => 'low', 'in_footer' => true] : []);

        // WordPress 6.9+: earlier, WordPress does not mark the module of a block either.
        if ($interactive && $clientNavigation && $this->runtime->version()->isAtLeast('6.9')) {
            wp_interactivity()->add_client_navigation_support_to_script_module($id);
        }

        self::$scripts[$override->block] = $asset->scripts;
        self::$styles[$override->block] = [];

        foreach ($asset->styles as $index => $url) {
            $style = $id.'/'.($index + 1);

            if (wp_style_is($style, 'registered')) {
                wp_deregister_style($style);
            }

            if (wp_register_style($style, $url, [], null)) {
                self::$styles[$override->block][] = $style;
            }
        }
    }

    /**
     * The `.asset.php` file a build writes next to a script (`view.js` → `view.asset.php`), when there is one.
     */
    private static function assetFile(string $script): ?string
    {
        if (! str_ends_with($script, '.js')) {
            return null;
        }

        $file = substr($script, 0, -strlen('.js')).'.asset.php';

        return is_file($file) ? $file : null;
    }

    /**
     * The dependencies a `.asset.php` lists, in the forms `wp_register_script_module()` takes (a module ID, or an array
     * with an `id` and an `import` mode), and its version.
     *
     * @return array{dependencies: list<string|array<string, string>>, version: string|null}
     */
    private static function readAssetFile(string $file): array
    {
        $built = require $file;
        $listed = is_array($built) && is_array($built['dependencies'] ?? null) ? $built['dependencies'] : [];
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

        return [
            'dependencies' => $dependencies,
            'version' => is_array($built) && is_string($built['version'] ?? null) ? $built['version'] : null,
        ];
    }
}
