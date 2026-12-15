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

Nothing to boot and no container: the package is plain PHP classes behind Composer's autoloader, and it talks to WordPress through its hooks only. `Blocks::extend()` hooks itself on first use; `Blocks::boot()` is only for a framework that brings its own override directories (see [Merging block metadata](#merging-block-metadata)).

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
| `metadata` | `block.json` (partial, merged: see [Merging block metadata](#merging-block-metadata)) | `pollora/hexablock/metadata` |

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

## Merging block metadata

A project changes the attributes, defaults, `supports`, variations and styles of a block without copying its `block.json`: with a partial `block.json` in the override chain (`{theme}/hexablock/card/block.json`, or `{directory}/card/block.json`), or by code:

```php
use Pollora\HexaBlock\Core\Blocks;

Blocks::extend('hexablock/card')
    ->defaults(['color' => 'red'])                                  // attribute defaults, by name
    ->supports(['align' => ['wide']])
    ->attributes(['badge' => ['type' => 'string', 'default' => '']])  // a new attribute, or a change to one
    ->variations([['name' => 'wide', 'title' => 'Wide']])
    ->styles([['name' => 'plain', 'label' => 'Plain']])
    ->removeVariation('compact')
    ->removeStyle('outline');
```

Call `Blocks::extend()` before the block is registered (before `init`). The merge runs once, in PHP, when WordPress reads the `block.json` of a block (the `block_type_metadata` filter), so everything built from that metadata sees the same definition: the registered block type, the attribute validation of `/wp/v2/block-renderer`, the REST API and the block definitions the editor receives from the server. An editor script that registers the block with `registerBlockType( metadata, { edit } )` keeps the server definition; one that passes `attributes`, `supports`, `styles` or `variations` in its second argument overrides it in the editor, so a HexaBlock block keeps them in `block.json` only.

`Blocks::extend()` hooks the merge on first use, with the default resolver. To merge the partial files of a resolver with directories of its own, hand it over: `Blocks::boot(MetadataOverridesFactory::create($resolver))`. The `Blocks::extend()` calls made before are kept.

### The rules

The examples start from this block:

```json
{
    "name": "hexablock/card",
    "keywords": ["carte", "card"],
    "attributes": { "color": { "type": "string", "default": "bleu" } },
    "supports": { "align": ["wide", "full"] },
    "variations": [{ "name": "horizontal", "title": "Horizontal" }, { "name": "compact", "title": "Compact" }]
}
```

1. **Objects merge key by key, deeply.** `{"attributes": {"color": {"default": "rouge"}}}` gives `"color": {"type": "string", "default": "rouge"}`: only the default changes. In PHP: `->defaults(['color' => 'rouge'])`.
2. **A list is replaced as a whole.** `{"keywords": ["fiche"]}` gives `["fiche"]`, not `["carte", "card", "fiche"]`; `{"supports": {"align": ["wide"]}}` gives `["wide"]`, which takes `full` out. What a list holds reads in the override.
3. **`variations` and `styles` merge by `name`.** `{"variations": [{"name": "compact", "isDefault": true}, {"name": "wide", "title": "Wide"}]}` gives `horizontal` unchanged, `compact` with `isDefault: true` added (rule 1), and `wide` at the end. The other items need not be repeated.
4. **`null` removes a key.** `{"attributes": {"color": null}}` removes the attribute; `{"attributes": {"color": {"default": null}}}` removes its default. A variation or a style is removed by name: `{"variations": [{"name": "compact", "remove": true}]}` gives `[{"name": "horizontal", ...}]`; in PHP, `->removeVariation('compact')` and `->removeStyle('x')`.
5. **Every override is merged, the least specific first.** The `block.json` of the block, then the registered directories (lowest priority first), the parent theme, the active theme, and the calls of `Blocks::extend()` last, in order. A parent theme that sets `"color": {"default": "rouge"}` and a child theme that sets `"keywords": ["fiche"]` both apply; when both set the same key, the child theme wins.
6. **`name` and `apiVersion` never change.** An override that holds them is ignored for those keys, with a warning in debug mode (`WP_DEBUG`): another name or API version would break the content already saved. A partial file that is not a JSON object is skipped with a warning too.

Each method of `Blocks::extend()` is a patch with the same rules: `defaults(['color' => 'rouge'])` is `{"attributes": {"color": {"default": "rouge"}}}`, `supports([...])` is `{"supports": {...}}`, and so on. A default given for an attribute the block does not have adds that attribute, with no type. The merge reads every partial `block.json` of the chain: the `pollora/hexablock/metadata` filter changes what `$resolver->resolve($block, OverrideLayer::Metadata)` returns, not the merge.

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
