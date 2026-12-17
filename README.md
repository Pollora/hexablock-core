<p align="center">
  <a href="https://packagist.org/packages/pollora/hexablock-core"><img src="https://img.shields.io/packagist/v/pollora/hexablock-core" alt="Latest version"></a>
  <a href="https://github.com/Pollora/hexablock-core/actions/workflows/harness.yml"><img src="https://github.com/Pollora/hexablock-core/actions/workflows/harness.yml/badge.svg" alt="Harness"></a>
  <a href="https://github.com/Pollora/hexablock-core/actions/workflows/wordpress.yml"><img src="https://github.com/Pollora/hexablock-core/actions/workflows/wordpress.yml/badge.svg" alt="WordPress matrix"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Pollora/hexablock-core" alt="License"></a>
</p>

# hexablock-core

The override engine behind [HexaBlock](https://github.com/Pollora/hexablock): it registers server-rendered Gutenberg blocks and lets a project replace only the view, styles, scripts, defaults or editor controls it needs, in the editor and on the site. Runs with or without Laravel.

> Part of [Pollora](https://pollora.dev), the Laravel framework for WordPress. It has no dependency on Laravel or `pollora/framework`: it runs the same in a classic theme, a plugin, a Bedrock site or a Pollora project.

**Status:** under construction. The repository, its quality gates and its test matrix are in place; the registration and override API lands with the sub-issues of [#1](https://github.com/Pollora/hexablock-core/issues/1).

## Requirements

| | Supported | Tested in CI |
| --- | --- | --- |
| PHP | 8.3 and later | 8.3, 8.4, 8.5 |
| WordPress | 6.8 and later | 6.8, 6.9, 7.0, 7.1, 7.2 |

Features of a later WordPress (7.0+) are turned on only when the site runs it.

## Installation

```bash
composer require pollora/hexablock-core
```

## Using it outside Pollora

Nothing to boot and no container: the package is plain PHP classes behind Composer's autoloader, and it talks to WordPress through its hooks only.

- **Bedrock, or any site whose root `composer.json` loads `vendor/autoload.php`**: `composer require` it at the root, and it is ready in every theme and plugin.
- **A plugin or a classic theme with its own `composer.json`**: require it there and load the autoloader from the main plugin file or from `functions.php`:

  ```php
  require_once __DIR__.'/vendor/autoload.php';
  ```

  Two plugins that each ship their own copy can collide; when several plugins of a site use the package, prefer a root install (Bedrock) or a scoped build (for example with PHP-Scoper).
- **Pollora**: the framework wires it for you (see [#11](https://github.com/Pollora/hexablock-core/issues/11)).

## Rendering views

A block view is rendered through the `ViewRenderer` port, and receives the same variables whatever the engine: `$attributes`, `$content`, `$block`, `$isPreview`, plus one variable per key of the block-specific context.

```php
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\View\ViewRendererRegistryFactory;

$renderer = ViewRendererRegistryFactory::create(); // plain PHP for .php views, nothing to install

$html = $renderer->render($path, new ViewContext($attributes, $content, $block, context: ['posts' => $posts]));
```

Plain PHP is the default: the view is included in an isolated scope with output buffering, and a view that throws prints nothing. The engine is chosen by the file extension, the longest one first, so another engine is an adapter registered from outside the package:

```php
$renderer->register('blade.php', new MyBladeRenderer($viewFactory)); // implements ViewRenderer
```

## Overriding the files of a block

Each file of a block is looked up along a chain, and the first directory that holds it wins:

1. the active theme: `{stylesheet_dir}/hexablock/{block}/`;
2. the parent theme: `{template_dir}/hexablock/{block}/`;
3. the directories registered by plugins and projects, `{directory}/{block}/`, highest priority first;
4. the directory of the block itself.

`{block}` is the name of the block without the `hexablock/` namespace (`card` for `hexablock/card`), and keeps any other namespace (`acme/card`). Every layer is resolved on its own, so a theme can replace the view and keep the styles, or the reverse:

| Layer | File | Filter |
| --- | --- | --- |
| `view` | `render.php`, or `render.<ext>` of any registered engine (`render.blade.php` before `render.php`) | `pollora/hexablock/view` |
| `style` | `style.css` | `pollora/hexablock/style` |
| `editor_style` | `editor.css` | `pollora/hexablock/editor_style` |
| `script` | `view.js` | `pollora/hexablock/script` |
| `metadata` | `block.json` (partial) | `pollora/hexablock/metadata` |

```php
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Domain\Override\OverrideLayer;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;

$resolver = OverrideResolverFactory::create($renderer); // the registry above: its engines give the view files
$resolver->addDirectory(__DIR__.'/overrides', priority: 20); // a plugin's overrides

$card = new OverridableBlock('hexablock/card', __DIR__.'/blocks/card');
$view = $resolver->resolve($card, OverrideLayer::View); // ResolvedFile: path, source (child-theme, parent-theme, directory, block, filter), or null
```

A filter receives the winning path (or null), the block name and every file of the chain, and returns a path, or null to use no file:

```php
add_filter('pollora/hexablock/style', fn (?string $path, string $block) => $block === 'hexablock/card' ? null : $path, 10, 2);
```

The theme folder is configurable (`OverrideResolverFactory::create(themeDirectory: 'blocks')`). What the chain finds is cached in the `hexablock` group of the object cache: for the request without a persistent object cache; with one (Redis, Memcached), across requests for an hour, or until `$resolver->flush()`. A flush works on every object cache, even one that cannot flush a single group: each key carries the group's `last_changed` value, which the flush renews. After a deployment that adds or removes override files, flush to see them at once (`ObjectCacheOverrideCache` takes another lifetime, `0` for none). The filters run on every call. To see which file won each layer, and which ones it hides:

```php
echo $resolver->report($card)->toText(); // or ->toArray()
```

## Styling a block from theme.json

theme.json is the lightest way to adapt a block: a theme changes its colors, spacing or typography without writing CSS, and keeps receiving the updates of the block.

### The defaults of a block

A block ships its default settings and styles in a `theme.json` next to its `block.json`. The file holds only the `settings` and `styles` of **this** block, without its name, and a `version`, which WordPress requires:

```json
{
    "$schema": "https://schemas.wp.org/trunk/theme.json",
    "version": 3,
    "settings": {
        "color": { "custom": false }
    },
    "styles": {
        "color": { "background": "var(--wp--preset--color--base, #fff)" },
        "spacing": { "padding": "1rem" }
    }
}
```

The engine files them under the name of the block (`settings.blocks["hexablock/card"]`, `styles.blocks["hexablock/card"]`) and puts them in the lowest layer of WordPress's theme.json data, the `default` one (filter `wp_theme_json_data_default`). Turn it on once, before the blocks register (before `init`):

```php
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;

(new ThemeJsonDefaultsHooks)->register();
```

- **No presets.** The file may not define presets: the paths of `WP_Theme_JSON::PRESETS_METADATA` (`color.palette`, `color.gradients`, `color.duotone`, `typography.fontSizes`, `typography.fontFamilies`, `typography.textShadowPresets`, `spacing.spacingSizes`, `shadow.presets`, `dimensions.aspectRatios`, `dimensions.dimensionSizes`, `border.radiusSizes`, and any type a later WordPress adds), plus `spacing.spacingScale`. They are left out, with a warning when `WP_DEBUG` is on. WordPress treats the presets of the `default` layer as its own, so a theme could not replace them as it replaces styles: for most types, a theme preset with the same slug is dropped while a `default*` setting (such as `defaultPalette`) is on, and the editor lists the default and the theme sets apart. Read the theme's presets with a fallback instead (see below).
- A block without a `theme.json` is left untouched; the blocks of WordPress (`core/*`) are never looked at. Any other block with a `theme.json` next to its `block.json` is read, whether it comes from the catalog or from another plugin.
- A file that cannot be read, is not valid JSON, has no `version` or whose `settings` or `styles` are not objects is left out: the site keeps working, and a warning says why when `WP_DEBUG` is on. Other top-level keys (`customTemplates`, `patterns`...) are ignored, with a warning too.
- The block is found when WordPress registers it from its `block.json`, under its final name (a `name` given to `register_block_type()` wins over the file's). A registration WordPress refuses (a name already registered) changes nothing. A block registered from a metadata collection (`wp_register_block_types_from_metadata_collection()`) whose `block.json` is not deployed has no file and is not found. Blocks registered before `register()` are not found either; in debug mode, calling it after `init` warns.
- WordPress caches its theme.json data for the request, and builds it again when a block registers after it was built, so a block registered late still gets its styles. On WordPress 6.8 to 7.1, settings already read through `wp_get_global_settings()` before that block registered stay cached for the request: register blocks on `init`, as usual, before anything reads the settings. Each file is read once per request.

### How a theme overrides them

WordPress merges the layers in this order, the last one winning: `default` (the blocks' defaults, through the engine) < `blocks` < `theme` (the theme's `theme.json`) < `custom` (the Styles panel of the site editor). The merged values give a single CSS rule per block, so the theme wins without a specificity fight, and what it leaves out keeps the block's default.

- **A block theme or a classic theme with a `theme.json`** sets the same keys under the name of the block:

  ```json
  {
      "version": 3,
      "settings": { "blocks": { "hexablock/card": { "color": { "custom": true } } } },
      "styles": {
          "blocks": {
              "hexablock/card": { "color": { "background": "#dc2626" }, "spacing": { "padding": "3rem" } }
          }
      }
  }
  ```

- **A classic theme without `theme.json`** sets its layer from PHP, with the same keys:

  ```php
  add_filter('wp_theme_json_data_theme', fn (WP_Theme_JSON_Data $data) => $data->update_with([
      'version' => 3,
      'styles' => ['blocks' => ['hexablock/card' => ['color' => ['background' => '#dc2626']]]],
  ]));
  ```

  On the site, this works on every supported WordPress. In the editor, WordPress 6.8 and 6.9 send the styles of the blocks only to themes that have a `theme.json`: there, a classic theme without one sees the defaults and its overrides on the site only. WordPress 7.0 and later send them to every theme.

The site prints these styles with the other global styles; the editor receives them in its settings, in the iframe included. The other settings of the block (such as `color.custom`) are replaced the same way, key by key, by the ones the theme gives that block.

The stylesheet of a block should read its values from presets with a fallback, `var(--wp--preset--color--base, #fff)`, so that it follows a theme with a theme.json and still looks right in a classic theme without one.

### Style variations

A style variation is another way to override a block: a named look (`is-style-outline`) the editor offers as a choice. It is declared by the block (`styles` in `block.json`) or by a theme or plugin (`register_block_style()`), and styled under the variations of the block, in the block's own `theme.json` (`styles.variations.outline`) as in a theme's (`styles.blocks["hexablock/card"].variations.outline`). WordPress keeps a variation in its theme.json data only when the style is registered when that data is built: register styles before anything reads it (on `init`, as usual). WordPress prints the CSS of a variation when a block that uses it renders. A theme can also ship variations for several blocks at once (`styles/*.json` files with `blockTypes`, WordPress 6.6+).

## Architecture

Hexagonal, like the other Pollora core packages:

- `src/Domain`: the model and its ports (`Domain/Contracts`). No WordPress function, no Laravel, no Infrastructure (ARCH-01, ARCH-02).
- `src/Application`: the use cases, which depend on the Domain only (ARCH-03).
- `src/Infrastructure`: the adapters, the only code that calls WordPress.

## Testing

```bash
composer test:unit          # Pest, WordPress stubbed with Brain Monkey
composer test:integration   # Pest against a real WordPress: set WP_PATH to the directory that holds wp-load.php
composer phpstan            # PHPStan, level max
composer lint               # Pint
composer qa                 # every gate of the Pollora harness, as CI runs them
composer qa:fast            # the fast gates, on what changed
```

The repository follows the [Pollora harness](https://github.com/Pollora/harness), profile `core`: `AGENTS.md` lists the rules it checks. CI runs them in `.github/workflows/harness.yml`, which also runs the integration suite on the latest WordPress, and `.github/workflows/wordpress.yml` runs that suite on every supported WordPress and PHP version.

## License

MIT. See [LICENSE](LICENSE).
