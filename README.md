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

No container: the package is plain PHP classes behind Composer's autoloader, and it talks to WordPress through its hooks only. It needs one call to start, `Blocks::boot()` (see [Booting the engine](#booting-the-engine)).

- **Bedrock, or any site whose root `composer.json` loads `vendor/autoload.php`**: `composer require` it at the root, and it is ready in every theme and plugin.
- **A plugin or a classic theme with its own `composer.json`**: require it there and load the autoloader from the main plugin file or from `functions.php`:

  ```php
  require_once __DIR__.'/vendor/autoload.php';
  ```

  Two plugins that each ship their own copy can collide; when several plugins of a site use the package, prefer a root install (Bedrock) or a scoped build (for example with PHP-Scoper).
- **Pollora**: until the framework wires it ([#11](https://github.com/Pollora/hexablock-core/issues/11)), require it in the project and boot it yourself, as below.

## Booting the engine

`Blocks::boot()` is mandatory: it hooks the engine into WordPress. Until it runs, the partial `block.json` files of the override chain are not merged, and nothing says so. Call it once, **before the blocks are registered**, which happens on `init`: at the top level of `functions.php`, of a main plugin file or of a must-use plugin, never from a callback of `init` or later. A second call does nothing, so a theme and a plugin can both make it.

- **A classic theme**, in `functions.php`:

  ```php
  require_once __DIR__.'/vendor/autoload.php';

  use Pollora\HexaBlock\Core\Blocks;

  Blocks::boot();
  ```

- **A plugin**: the same two lines in its main file.
- **Bedrock**: the root autoloader is already loaded; boot from a must-use plugin, which WordPress loads before the plugins and the theme, for example `web/app/mu-plugins/hexablock.php`:

  ```php
  <?php
  Pollora\HexaBlock\Core\Blocks::boot();
  ```

- **Pollora**: call `Blocks::boot()` in the theme's `functions.php`, which WordPress includes before `init`. Do not rely on the `boot()` of a service provider: the framework's changelog says that the providers of a theme or a plugin can boot after `init` has fired, too late for the blocks.

`Blocks::extend()` (see [Merging block metadata](#merging-block-metadata)) boots the engine itself when it has not been booted, so a plugin that only extends blocks by code needs no other call. A framework with override directories of its own hands its resolver over instead: `Blocks::boot(MetadataOverridesFactory::create($resolver))`.

## Registering blocks, with several copies on one site

A plugin or a theme hands its blocks to the engine with one call, from its main plugin file or from `functions.php`:

```php
use Pollora\HexaBlock\Core\HexaBlock;

HexaBlock::register(__DIR__.'/blocks');
```

Each path is absolute, and is one of:

- a block: a directory that holds a `block.json`;
- a folder of blocks: a directory whose sub-directories each hold a `block.json`, one level down only;
- a `block.json` file itself (any file whose name ends in `block.json`, as `register_block_type()` accepts it).

A relative path, a path that does not exist, another file, or a folder with no block is ignored, with a debug message (see below).

Nothing starts when Composer loads the package: the call enlists this copy of hexablock-core. On `after_setup_theme`, after the plugins and the theme have loaded and before `init`, the copies of the site hold an election, and only the most recent one starts: on `init` it registers, with `register_block_type()`, the blocks of every plugin and theme that called `register()`. So a plugin that ships hexablock-core 0.2 and a theme that ships 0.3 both get their blocks, from the 0.3 engine. Among copies of the same version, the first one enlisted (a plugin's) runs.

- **Each block name is registered once.** When two paths hold a block of the same name, the first one wins: in the order the copies enlisted (plugins before the theme), then the order of the paths, then by name within a folder of blocks. The same block reached twice (through a symbolic link, for example) is simply registered once. A block name that another plugin or theme registered first is left to it.
- **Versions**: the version of a copy is `HexaBlock::VERSION`, `major.minor.patch` with an optional `-alpha`, `-beta` or `-rc` suffix (`1.0.0-beta.2`), compared with `version_compare()`. An entry with another form (`1.0`, `v1.0.0`, `1.0.0-1`) is ignored.
- **A copy that fails to start** (its boot throws) does not take the site down: the next copy in the order of the election starts instead.
- **When it runs**: the election runs on `after_setup_theme`, at the priority `PHP_INT_MAX - 1000`, so that a theme can still enlist from an `after_setup_theme` callback. A copy enlisted once that moment has passed, while no election has run (a plugin activated from the Plugins screen, a call from `wp_loaded`), is elected at once, and when `init` has passed too its blocks are registered at once. A copy enlisted after the election is ignored.
- **Debug messages**: only with `WP_DEBUG`, and never printed in the page or the response (a REST response, an activation): they are shown as a notice at the top of the administration, to users who can `manage_options`, and written to the debug log when `WP_DEBUG_LOG` is on. They list the copies found and the one that runs, when there are several; warn when the copies are of incompatible versions (before 1.0.0 a minor version counts: 0.2.x and 0.3.x; from 1.0.0 on, a major version: 1.x and 2.x), the most recent still running; and say what was ignored: an entry, a block directory, a block, a copy enlisted late, a boot that failed. Without `WP_DEBUG`, nothing is shown or logged.

### The contract between copies

Copies share no class once renamed, so they speak through WordPress only. The first copy loaded runs the election, and it may be older than the copy that wins: what it relies on never changes.

- Each copy adds an entry (an array) to the `pollora/hexablock/candidates` filter, and hooks its elector on `after_setup_theme` at the priority `PHP_INT_MAX - 1000`.
- The elector that runs first takes the lock `$GLOBALS['pollora_hexablock_election_v1']`, reads the `version` (a string) and the `boot` (a `Closure`; any other callable is refused) of each entry, and nothing else. It calls the `boot` of the most recent copy with the entries of the filter as they are, every copy's, unknown keys included. The winner reads them again with its own code (`path`, `block_directories`), and registers the blocks.
- **Limit**: the entries are read with `apply_filters()`, as any filter. A third-party callback on this filter that returns something other than an array loses the entries enlisted before it; when the filter returns no array at all, no copy starts (nothing fails, and a debug message says so).
- Once a copy has started, `pollora/hexablock/elected` fires, with its version and its path. It is information only: firing it does not stop an election.

A later version may add keys to the entry; it never changes the meaning of a key, and `version`, `boot`, the hook names, the priority and the lock stay as they are.

**Limit**: the election separates copies whose classes are renamed (prefixed), as the plugin zip of HexaBlock builds them ([hexablock#8](https://github.com/Pollora/hexablock/issues/8)). Two copies that are not renamed, each loaded by its own Composer autoloader, share their class names: PHP loads the classes of the first autoloader that finds them, so the other copy runs code of another version, and no election can separate them. Install the package once at the root of the site (Bedrock), or ship a prefixed build.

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

The theme folder is configurable (`OverrideResolverFactory::create(themeDirectory: 'blocks')`). What the chain finds is cached in the `hexablock` group of the object cache: for the request without a persistent object cache; with one (Redis, Memcached), across requests for an hour, or until `$resolver->flush()`. A flush works on every object cache, even one that cannot flush a single group: each key carries the group's `last_changed` value, which the flush renews. After a deployment that adds or removes override files, flush to see them at once (`ObjectCacheOverrideCache` takes another lifetime, `0` for none). The folders of the active theme are read once per request: after a switch of theme or of site, `$resolver->forgetThemes()` reads them again, and keeps what was found. The asset hooks below call it on `switch_theme` and `switch_blog`: a resolver they share with the views then renders, inside a `switch_to_blog()` loop, the views of the theme of the site switched to, as WordPress renders that site's templates. The filters run on every call. To see which file won each layer, and which ones it hides:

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

Call `Blocks::extend()` before the block is registered (before `init`): a call made after only warns in debug mode (`WP_DEBUG`), since the block keeps the metadata it was registered with. The block must be registered from its `block.json` (`register_block_type()` given its directory): a block registered without one (`register_block_type('acme/card', [...])`, or under another `name` than the one of its file) never goes through the merge, and an extension of it never applies; debug mode says so, whether `Blocks::extend()` is called before or after the registration. The merge runs once, in PHP, when WordPress reads the `block.json` of a block (the `block_type_metadata` filter), so everything built from that metadata sees the same definition: the registered block type, the attribute validation of `/wp/v2/block-renderer`, the REST API and the block definitions the editor receives from the server. Two things come after the merge and win over it:

- the arguments given to `register_block_type()` with the path of the block (`register_block_type($dir, ['title' => ...])`): WordPress merges them over the settings it built from the metadata;
- the editor script. One that registers the block with `registerBlockType( metadata, { edit } )` keeps the server definition; one that passes `attributes`, `supports` or `styles` in its second argument replaces them in the editor. Variations declared in JavaScript (in that second argument, or with `registerBlockVariation()`) are merged by name over the variations of the server: a variation the server removed comes back, and the keys the script gives win. `removeVariation()` and the `variations` of an override therefore act on the variations the server knows (its `block.json`, a variations file, a `variation_callback`), not on those declared in JavaScript, as for `core/group`, `core/embed` or `core/social-link`. A HexaBlock block keeps all of these keys in `block.json`.

When `Blocks::boot()` is given other overrides, the `Blocks::extend()` calls made before are kept, and an object `Blocks::extend()` returned before keeps working.

> **Static blocks and `core/*` blocks.** A default changed on a block that saves its markup in the post (a static block, which includes most `core/*` blocks) changes what its `save` function produces: the posts saved before show "This block contains unexpected or invalid content" in the editor (ADR 0001, R4 and R6). The merge does not guard against it yet ([#25](https://github.com/Pollora/hexablock-core/issues/25)): change the defaults of dynamic and hybrid blocks only, such as the blocks of the HexaBlock catalog.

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

1. **Objects merge key by key, deeply.** `{"attributes": {"color": {"default": "rouge"}}}` gives `"color": {"type": "string", "default": "rouge"}`: only the default changes. In PHP: `->defaults(['color' => 'rouge'])`. This holds inside `supports` too, objects that read like values included: over `"layout": {"default": {"type": "flex", "flexWrap": "nowrap"}}`, an override `{"supports": {"layout": {"default": {"type": "constrained"}}}}` gives `{"type": "constrained", "flexWrap": "nowrap"}`. To drop a key, set it to `null` in the same override: `{"type": "constrained", "flexWrap": null}`. A value stays a value: an attribute `default`, and the attribute values of a variation or of `example`, are replaced as a whole, even when they are objects. A default of `{"color": "bleu", "size": "m"}` overridden with `{"color": "rouge"}` gives `{"color": "rouge"}`, and `{}` empties it.
2. **A list is replaced as a whole.** `{"keywords": ["fiche"]}` gives `["fiche"]`, not `["carte", "card", "fiche"]`; `{"supports": {"align": ["wide"]}}` gives `["wide"]`, which takes `full` out. What a list holds reads in the override.
3. **`variations` and `styles` merge by `name`.** `{"variations": [{"name": "compact", "isDefault": true}, {"name": "wide", "title": "Wide"}]}` gives `horizontal` unchanged, `compact` with `isDefault: true` added (rule 1), and `wide` at the end. The other items need not be repeated. A block with no `variations` key, whose variations WordPress builds in PHP (a `variation_callback`, such as `core/post-terms`, one variation per taxonomy), keeps them: what the overrides add, change or remove is merged into that list. An empty list, `"variations": []`, empties them. An override that gives them as something else than a list (an object, a file name), or an item without a `name`, is ignored with a warning in debug mode.

   When the block gives its variations as a PHP file (`"variations": "file:./variations.php"`), the file stays: WordPress loads it after the merge, and the variations the overrides add, change or remove are merged into the list it returns, by name, through the `get_block_type_variations` filter.
4. **`null` removes a key.** `{"attributes": {"color": null}}` removes the attribute; `{"attributes": {"color": {"default": null}}}` removes its default. A variation or a style is removed by name: `{"variations": [{"name": "compact", "remove": true}]}` gives `[{"name": "horizontal", ...}]`; in PHP, `->removeVariation('compact')` and `->removeStyle('x')`.
5. **Every override is merged, the least specific first.** The `block.json` of the block, then the registered directories (lowest priority first), the parent theme, the active theme, and the calls of `Blocks::extend()` last, in order. A parent theme that sets `"color": {"default": "rouge"}` and a child theme that sets `"keywords": ["fiche"]` both apply; when both set the same key, the child theme wins.
6. **`name`, `apiVersion`, `file` and `render` never change.** An override that gives them another value is ignored for those keys, with a warning in debug mode (`WP_DEBUG`): another name or API version would break the content already saved, WordPress resolves the view, the variations file and the assets from `file`, and a block finds its view through the override chain (override `render.php` itself, see [Overriding the files of a block](#overriding-the-files-of-a-block); ADR 0001, R2). An override that repeats their value, such as a full `block.json` copied into a theme, raises no warning. A partial file that is not a JSON object is skipped with a warning too.

Each method of `Blocks::extend()` is a patch with the same rules: `defaults(['color' => 'rouge'])` is `{"attributes": {"color": {"default": "rouge"}}}`, `supports([...])` is `{"supports": {...}}`, and so on. `attributes` and `supports` are objects: an override that gives them in another shape (`"attributes": ["x"]`, `"supports": true`) is ignored, with a warning in debug mode. So is an attribute that is not an object, and a new attribute without a `type` (or with `"type": null`), since WordPress validates every attribute against its type: `defaults(['typo' => 'x'])` on a block without a `typo` attribute is ignored with a warning; add the attribute with `attributes(['typo' => ['type' => 'string', 'default' => 'x']])`. For the same reason, `"type": null` never takes the type away from an attribute, nor from a schema WordPress validates inside it (`items`, `properties`, `patternProperties`, `additionalProperties`, the items of `anyOf` and `oneOf`): that key is ignored, in every mode, with a warning in debug mode, and the rest of the attribute is merged (`{"color": {"type": null, "default": "rouge"}}` changes the default only). To remove the attribute, set it to `null` itself. `anyOf` and `oneOf` are lists, replaced as a whole: an item given with `"type": null` is kept, without a type. An override in the old typography shape (`"supports": {"fontSize": true}`) is migrated by WordPress to `supports.typography`, with its usual notice. The merge reads every partial `block.json` of the chain: the `pollora/hexablock/metadata` filter changes what `$resolver->resolve($block, OverrideLayer::Metadata)` returns, not the merge.

Limits:

- A relative path in a partial file (`"style": "file:./style.css"`, and the other asset keys) is resolved by WordPress from the directory of the block, not from the directory of the partial. To change a stylesheet or a script, override the file itself.
- PHP reads `{}` and `[]` alike: an empty object in a partial empties a list or a value, and changes nothing in an object.
- Only a `type` set to `null` is refused: a `type` WordPress does not know (`"strng"`, `[]`) is merged as it is. The other keys of an attribute can still be removed with `null`.
- WordPress fires no action when a block is unregistered, and none of its own for a registration it refuses, so the engine follows registrations from their filters. After `unregister_block_type()`, a `Blocks::extend()` of that block, made before it registers again from its `block.json`, applies but still warns: "comes too late" when the block had been registered from its `block.json`, "never applies" when it had been registered without one. A block registered from inside the registration of another one (a callback of `block_type_metadata_settings` that registers a block) can get a wrong "never applies" warning. After a registration from a `block.json` that WordPress refuses, a registration by name of the same block that follows can miss its warning.
- A partial `block.json` in the override chain of a block registered without a `block.json` is not found (WordPress gives the merge no file to look up from), and nothing says so.

## Loading the overridden styles and scripts

An overridden `style.css`, `editor.css` or `view.js` must reach the editor as well as the site. The editor of WordPress 7.0+ renders the blocks in an **iframe** when every block has `apiVersion: 3`, and that iframe loads only what the `block.json` of the registered blocks declares (and theme.json). So the winning file of the chain is put into the field of `block.json` when WordPress reads that `block.json`, before it registers the block:

```php
use Pollora\HexaBlock\Core\Infrastructure\Assets\BlockAssetHooksFactory;

BlockAssetHooksFactory::create($resolver)->register(); // before init
```

Pass the resolver the project already uses: the hooks see every directory added to it, even after they are created (`$resolver->addDirectory()` on another resolver is invisible to them). Without a resolver, they create one of their own.

| File of the chain | Field of `block.json` | Loaded |
| --- | --- | --- |
| `style.css` | `style` | on the site and in the editor |
| `editor.css` | `editorStyle` | in the editor |
| `view.js` | `viewScriptModule` | on the site, as a script module |

- **The override replaces the entry of the block it stands for**, and nothing else: a `style.css` override takes the place of the first `file:` entry of `style` named `style.css`, next to the `block.json` or in a folder below it (`file:./style.css`, `file:style.css`, `file:./build/style.css`), whether the field is a string or a list. The other entries of the field stay where they are: the named handles (`"wp-components"`, a handle a partial `block.json` added) and the other files of the block (`file:./extra.css`). Without an override, nothing changes.
- **A field that names no file of that name gets the override at the end**, loaded with what the field names: a field left out, named handles only, or files named otherwise. That is the case of a block built by `@wordpress/scripts` (`create-block`), whose `block.json` names `file:./style-index.css` and `file:./index.css`: a `style.css` or `editor.css` override is added to the block's styles, it does not replace them. Its `file:./view.js` (or `file:./build/view.js`) is replaced.
- Registering the hooks twice (a plugin and a theme each register theirs) puts the override in the field once. The **last set** to read a block registers the override with the file and the URL its own chain gives: WordPress loads the plugins before the theme, so the theme's set, with its Vite build or its own resolver, wins. The dependencies of an overridden `view.js` still come from the block's own file (the `view.asset.php` next to `file:./build/view.js`), which the first set read before the field named the override only. A later set that cannot serve the file (no URL, a build not built yet) leaves the override of the earlier set in place, with a warning in debug mode that says so.
- The override is registered under a handle of its own, `hexablock-override/{block}/{field}` (`hexablock-override/hexablock/card/editor-style`), which WordPress never generates: it cannot take the place of a named handle.
- Every block registered from a `block.json` is concerned, except those of WordPress (`core/*`), whose styles may come from one shared stylesheet.
- A plain file is served from the theme, the plugin or the directory that holds it, as WordPress builds their URLs (a moved content directory, such as Bedrock's `web/app`, included), with its modification time as version and its `-rtl.css` sibling on a right-to-left site. Symbolic links are followed as WordPress follows them: a theme in a linked folder, an active plugin linked into the plugins directory (a Composer `path` repository, whose `__DIR__` is outside it), a folder linked into the must-use plugins directory. A file outside the themes, the plugins, the content directory and the WordPress directory has no URL: the block keeps its own file, with a warning in debug mode.
- **A theme whose folder WordPress does not serve** (outside the content directory, the WordPress directory and the plugins directories, which is where `get_theme_root_uri()` can find a URL) gives its plain files no URL either: the block keeps its own file, with a warning in debug mode. A theme directory registered with `register_theme_directory()` follows the same rule, as WordPress does: under the WordPress directory (`ABSPATH`), its themes are served from the URL WordPress gives them; elsewhere, WordPress has no URL for them, and a link from the theme folder to a folder WordPress serves is followed to that folder only. This is the case of a **Pollora** project, whose themes sit in `themes/` at the root of the project and serve their files through their Vite build only: list the overrides among the entries of the build and give it to the factory (`ViteBuild::pollora()`, below).
- An overridden `view.js` is registered with the dependencies of the `view.asset.php` next to it, and without one, with those of the `view.asset.php` next to the block's view script it replaces (`build/view.asset.php` for `file:./build/view.js`): an override that imports what the block's script imports (`@wordpress/interactivity`) needs nothing more. An override that imports another module lists it in a `view.asset.php` of its own (`<?php return ['dependencies' => ['@wordpress/interactivity', '@acme/store']];`), whose `version` is used too.
- A block that loads its `view.js` as a classic script (`"viewScript": "file:./view.js"`, or `script`) and has no `viewScriptModule` keeps it: a `view.js` override is a script module, and both would run. The override is not loaded, with a warning in debug mode.
- `pollora/hexablock/asset_url` receives the URL found (or null), the path and the block name, and returns a URL, or null to keep the block's file. A URL it changes serves the same file from elsewhere: the version, the path (inline printing of a small stylesheet) and the `-rtl.css` sibling stay those of the file:

  ```php
  add_filter('pollora/hexablock/asset_url', fn (?string $url, string $path) => str_replace(home_url(), 'https://cdn.example.com', (string) $url), 10, 2);
  ```

A callback of a layer filter (`pollora/hexablock/style`...) or of `pollora/hexablock/asset_url` that returns anything else than a string or null does not stop the site: the block keeps its own file, with a warning in debug mode (`WP_DEBUG`) that names the filter.

- The folders of the active theme, and the URLs of the directories of WordPress, are read once per request, then again after `switch_theme` and `switch_blog`: a block registered after a switch of theme, or of site in a multisite network, gets the files and URLs of the new theme. The hooks flush every source of their `AssetUrlChain` that keeps what it read (`FlushableAssetUrls`, such as `WordPressAssetUrls`), however they were built.

Limits: fields given as arguments of `register_block_type()` (`['style' => ...]`) replace those of `block.json` after it is read, so they are not overridden. A block is registered once per request, whatever the site: a block registered before `switch_to_blog()` keeps the files of the theme active when it was registered. Two copies of the engine whose classes have different names (a scoped or prefixed build) do not share the file of the block the first set read, but share the handles: the second copy's set loses the dependencies of `build/view.asset.php`. The version election keeps a single copy active; a scoped build must not run the asset hooks of two copies at once. A theme directory registered outside the content, WordPress and plugins directories gives its plain files no URL, even when a `theme_root_uri` callback gives it one (Pollora gives one that serves nothing): serve them from a Vite build, or with the `pollora/hexablock/asset_url` filter. A block registered a second time in the same request finds the handles WordPress generated the first time (`hexablock-card-style`), which WordPress returns before the override: a warning says so in debug mode.

### Vite

A file a Vite build serves is read from that build: give the builds to the factory. `ViteBuild` takes the folder WordPress serves and its URL, and the layout of `@pollora/vite-config` in a classic theme, a plugin or a Bedrock site (`layout: 'standalone'`): `build/manifest.json` and the `hot` file at the root. `buildDirectory`, `hotFile` and `manifest` take the values given on the JS side otherwise, and `root` the folder Vite runs from when it is not the public folder.

```php
use Pollora\HexaBlock\Core\Infrastructure\Assets\ViteBuild;

BlockAssetHooksFactory::create($resolver, vite: [
    new ViteBuild(get_stylesheet_directory(), get_stylesheet_directory_uri()),
])->register();
```

In a **Pollora** project, `@pollora/vite-config` (default layout) runs Vite from the theme (`themes/acme`), builds into `public/build/theme/acme` and writes the hot file to `public/acme.hot`. `ViteBuild::pollora()` describes that layout (`type` and `name` as given on the JS side, for a plugin or a module):

```php
BlockAssetHooksFactory::create($resolver, vite: [
    ViteBuild::pollora(base_path('themes/acme'), public_path(), home_url()),
])->register();
```

An override under the folder Vite runs from is looked up by its path from there (`hexablock/card/style.css`), the key of the manifest and the path on the dev server, so list it among the entries of the build:

- while the dev server runs (its `hot` file holds its URL), the file comes from it, without a version;
- otherwise, from the build when the manifest lists it, with the stylesheets a `view.js` and its chunks import (loaded where the block renders);
- a file the manifest does not list is served as a plain file;
- without a running dev server and a readable manifest (not built yet, or a manifest that is not a Vite manifest), the files of the build are not served: the block keeps its own file, with a warning in debug mode.

Limits of a Vite build: a built stylesheet has no path on disk for WordPress, so it is never printed inline and has no `-rtl.css` sibling. A `hot` file left behind by a dev server that stopped without removing it (a crash) still sends the files to that server, where they are not found: delete it. The manifest is read again when it changes, but the handles of a block are registered when the block is: a process that serves many requests (a worker) loads a new build once it registers its blocks again.

A `view.js` built with `@roots/vite-plugin` (which `@pollora/vite-config` adds) turns its `@wordpress/*` imports into globals (`wp.domReady`) and lists their scripts in `editor.deps.json`: those scripts are enqueued where the block renders, with the module. The list is the build's, not the file's, so keep the editor code of a theme in another build than its view scripts if the site must not load the editor's scripts. That plugin also turns `@wordpress/interactivity` into `wp.interactivity`, which WordPress does not define (it ships the Interactivity API as a script module only), and the built file declares no module dependency. A view script that uses the Interactivity API is therefore built without `@roots/vite-plugin`, with `@wordpress/interactivity` marked as external (`build.rollupOptions.external`), and gets that dependency from the block's `view.asset.php`, or from a `view.asset.php` next to the override.

### Adding a stylesheet instead of replacing it

To keep the block's styles and add some, use WordPress's own `wp_enqueue_block_style()`, on every request (in `functions.php` or on `init`): its stylesheet reaches the iframed editor (through `enqueue_block_assets`) and the site (where the block renders).

```php
wp_enqueue_block_style('hexablock/card', [
    'handle' => 'my-theme-card',
    'src' => get_theme_file_uri('assets/card.css'),
    'path' => get_theme_file_path('assets/card.css'),
]);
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

The engine files them under the name of the block (`settings.blocks["hexablock/card"]`, `styles.blocks["hexablock/card"]`) and puts them in the lowest layer of WordPress's theme.json data, the `default` one (filter `wp_theme_json_data_default`). Turn it on once, before the blocks register: before `init`, or from an `init` callback that runs before them:

```php
use Pollora\HexaBlock\Core\Infrastructure\WordPress\ThemeJsonDefaultsHooks;

(new ThemeJsonDefaultsHooks)->register();
```

- **No presets.** The file may not define presets: the paths of `WP_Theme_JSON::PRESETS_METADATA` (`color.palette`, `color.gradients`, `color.duotone`, `typography.fontSizes`, `typography.fontFamilies`, `typography.textShadowPresets`, `spacing.spacingSizes`, `shadow.presets`, `dimensions.aspectRatios`, `dimensions.dimensionSizes`, `border.radiusSizes`, and any type a later WordPress adds), plus `spacing.spacingScale`. They are left out, with a warning when `WP_DEBUG` is on. WordPress treats the presets of the `default` layer as its own, so a theme could not replace them as it replaces styles: for most types, a theme preset with the same slug is dropped while a `default*` setting (such as `defaultPalette`) is on, and the editor lists the default and the theme sets apart. Read the theme's presets with a fallback instead (see below).
- A block without a `theme.json` is left untouched; the blocks of WordPress (`core/*`) are never looked at. Any other block with a `theme.json` next to its `block.json` is read, whether it comes from the catalog or from another plugin.
- A file that cannot be read, is not valid JSON, has no `version` or whose `settings` or `styles` are not objects is left out: the site keeps working, and a warning says why when `WP_DEBUG` is on. Other top-level keys (`customTemplates`, `patterns`...) are ignored, with a warning too.
- Deeper in the file, WordPress itself leaves out what its theme.json schema does not accept, without a word: an unknown key (`"styles": {"color": {"nope": "x"}}`, an unknown element), a string where it expects an object (`"settings": {"color": "red"}`), the settings or styles of other blocks nested in the block's (`"styles": {"blocks": {...}}`). With `WP_DEBUG` on, the engine asks the running WordPress what it keeps of each file, once per request, and a warning lists the places left out, each down to the key WordPress refused (`"settings.color"` for a string, `"styles.color.nope"`, `"styles.elements.link.:nope"`), even when WordPress then removes the group left empty. The rest of the file still applies. A style variation whose style the block does not have when the data is built is not reported: neither in the `styles` of its merged metadata (its `block.json` after the overrides, so a style taken out by `removeStyle()` or by an override is not checked) nor registered with `register_block_style()` (see [Style variations](#style-variations)). Limit: when every variation of the file has a number as name (`"variations": {"1": {...}}`), WordPress reads them as a list and keeps them unchecked, so nothing in them is reported. WordPress also keeps a value of the wrong type as it is (a list where it expects an object, `"padding": ["1rem"]`, `"custom": "yes"`), and the engine does not report it.
- The block is found when WordPress registers it from its `block.json`, under its final name (a `name` given to `register_block_type()` wins over the file's). A registration WordPress refuses (a name already registered) changes nothing, nor does it give its file to a later registration of the same name without a `block.json`. The `theme.json` recorded for a block stays after `unregister_block_type()`: a block registered again by name, without a `block.json`, keeps the defaults of the file it was registered from before. A block registered from inside the registration of another one (a callback of `block_type_metadata_settings`) can lose the file noted for that other one when WordPress refuses it. A block registered from a metadata collection (`wp_register_block_types_from_metadata_collection()`) whose `block.json` is not deployed has no file and is not found. Blocks registered before `register()` are not found either; in debug mode, calling it after `init` warns (a call from an `init` callback does not, since it can still come before the blocks; one that comes after them is not reported).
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

## Server-rendered blocks in the editor

A block whose view renders on the server is edited with that same view: the editor asks the core `block-renderer` REST route for its HTML and makes the inner blocks editable where the view wrote `<InnerBlocks />`. No build step, and any engine works.

```php
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Infrastructure\Editor\BlockEditor;

$editor = (new BlockEditor)->listen(); // or new BlockEditor($registry, $errors, resolver: $resolver)
$card = new OverridableBlock('acme/card', __DIR__.'/blocks/card');

register_block_type($card->directory, [
    'render_callback' => $editor->renderCallback($card),
]);
```

The render callback renders the view the block's override chain finds (see above: the active theme, the parent theme, the registered directories, then the block), on every render, on the page and in the editor's preview: a theme that overrides `render.php` changes both. The chain looks each view up once, then reads its cache. Pass `BlockEditor` the resolver you configured (`addDirectory()`...) with the same registry of engines.

**A HexaBlock block declares no `render` in its `block.json`**: the engine finds its view. If one is declared anyway, the engine's callback wins, since WordPress merges the arguments of `register_block_type()` over what it reads from the metadata.

```php
<!-- blocks/card/render.php -->
<section <?= get_block_wrapper_attributes(['class' => 'card']) ?>>
    <h2><?= esc_html($attributes['title'] ?? '') ?></h2>
    <InnerBlocks class="card__body" allowedBlocks="<?= esc_attr(wp_json_encode(['core/paragraph'])) ?>" />
</section>
```

The block's editor script depends on the `hexablock-block-editor` handle and lets the runtime do the rest:

```js
registerBlockType(metadata.name, {
    edit: window.hexablock.blocks.edit(metadata),
    save: window.hexablock.blocks.save,
});
```

### The view's root

**A view has a single root element, which carries `get_block_wrapper_attributes()`.** On the page, that root is the block's element. In the editor, the runtime merges the props of `useBlockProps()` onto the same root instead of wrapping the view: classes once each, the view's inline style then the editor's (a value the editor changed wins), and its `ref` (which makes the block selectable). Other attributes the editor sets win over the view's: the root's `id` and `aria-label` become the editor's (`block-<clientId>`, "Block: Card"), which Gutenberg needs to find and announce the block, as for core blocks, whose anchor shows on the page only. Comments, blank text, and `style`, `link`, `meta`, `base`, `object`, `embed`, `noscript`, `template` and `script` elements beside the root do not count as a second root; the editor leaves out those it drops (see below), the others render beside the root.

A view with several roots still works: in the editor, it is wrapped in an element that carries the block props, and its top elements no longer repeat the classes and inline style properties that element carries. With `WP_DEBUG`, the block says so.

### `<InnerBlocks />`

The first `<InnerBlocks />` tag gives way to a `div` that holds the inner blocks: on the page, their HTML; in the editor, the editable blocks. The tag is read by the server only, for both places, so the wrapper is the same:

- every attribute of the tag goes to the `div`: `class`, `style`, `id`, `data-*`, `aria-*`, and anything else, such as all that `get_block_wrapper_attributes()` writes when the tag is the view's root (`<InnerBlocks <?= get_block_wrapper_attributes() ?> />`);
- names are read as HTML reads them: case-insensitive; values double-quoted, single-quoted, unquoted, or absent (`hidden`); entities decoded; a quoted value may hold a `>`; the first of two attributes of the same name wins;
- `className` is another name for `class`; without a class (or with an empty one), the class is `hexablock-inner-blocks`;
- the options of Gutenberg's inner blocks never go to the HTML; the editor hands them to `useInnerBlocksProps`, JSON for arrays and objects, `true`/`false` as booleans: `allowedBlocks` (a list of names, or `true`), `defaultBlock` (an object with a `name`), `directInsert` (a boolean), `layout` (an object), `orientation` (`horizontal` or `vertical`), `prioritizedInserterBlocks` (a list of names), `renderAppender` (`false` only), `template` (a list of `[name, attributes, inner template]`), `templateInsertUpdatesSelection` (a boolean), `templateLock` (`false`, `all`, `insert` or `contentOnly`). A value of another form is left out, with a console warning under `WP_DEBUG`;
- dashed names stay as they are (`x-data`, `x-on:click`, `hx-get`), on the `div` and on every element of the view; React's names are used for the few it writes otherwise (`class`, `for`, SVG's `stroke-width`...);
- dropped on both sides: event handlers (`on*`), the names React reserves (`ref`, `key`, `children`, `dangerouslySetInnerHTML`, `is`), and names that are not valid attribute names (`@click`; write `x-on:click`).

Further `<InnerBlocks />` tags are dropped: Gutenberg keeps one list of inner blocks per block. Only the first tag counts, even one the view did not mean to write: a view that prints HTML it does not escape (a block attribute, a field) before its own tag lets that HTML hold the first tag. Such a tag can set the wrapper's attributes (`class`, `style`...), on the page and in the editor, and the options of the inner blocks (`template`, `allowedBlocks`...), in the editor only: the page never writes them. It runs no script: its event handlers are dropped on both sides; in the editor, its URLs follow the rule of the preview below; on the page, its other attributes stay as written, `href` and `src` included, on the `div` it always becomes, which neither follows nor loads a URL. Only whoever writes that HTML can do it: for a block attribute, a user who may edit the content that holds the block. That content is not always the post it shows in: a block in a synced pattern (`wp_block`), a template or a template part shows wherever they do, so whoever may edit those sets the tag for every page and editor that shows them. Escape what the view prints, and the tag stays yours. A tag inside an HTML comment, or inside a `script`, `style`, `textarea` or `title` element, is text and is left alone. The tag may be anywhere in the root, or the root itself. Inline styles, there and on every element of the view, are applied in the editor as the server wrote them: `data:` URLs and `!important` are kept. A `template` element renders empty in the editor: its content shows on the page neither, and only a script, which does not run in the editor, would use it.

**The editor's preview leaves out what could run code in the editor**, where the page keeps the view's HTML as it is: `script`, `base`, `meta`, `object` and `embed` elements; event handlers (`on*`) and `srcdoc`; and in `href`, `src`, `action`, `formaction`, `xlink:href`, `poster` and `data`, a URL whose scheme is not `http`, `https`, `mailto` or `tel`, a relative URL, an anchor or a `data:` URL of a raster image (`image/png`, `image/jpeg`, `image/gif`, `image/webp` or `image/avif`, in any case). So `javascript:` goes. A `data:image/svg+xml` URL stays only where the browser loads it as an image, which runs none of its scripts: the `src` of an `img`, the `poster` of a `video`, the `href` or `xlink:href` of an SVG `image`. Anywhere else (a link, an `area`, an `iframe`, a form's `action` or `formaction`, a `video`, `audio` or `source` `src`, an SVG `use` or `a`, an animated value) it goes: an SVG is a document, which can run scripts once a frame or an object opens it. Entities are decoded first, as the HTML parser does; then every blank and control character is left out, wherever it stands, before the scheme is read: stricter than a browser, which strips them only around the URL and ignores only tabs and newlines inside it, so `java&#9;script:` goes, and `java script:x` too, though a browser would read it as a relative URL. An SVG animation (`animate`, `set`, `animateMotion`, `animateTransform`, `discard`) that targets `href`, `xlink:href` or an event handler goes too, and its `to`, `from`, `by` and `values` follow the rule of URLs. Nothing of the view is set as HTML in the editor: the text of a `style`, in HTML or in SVG, stays text.

In the preview, the server signs the marker it writes in place of `<InnerBlocks />` with a token drawn for that render, which a comment opening the preview repeats; the editor takes only that marker, once. So nothing may come before that comment: a `render_block` (or `render_block_<name>`) filter that adds content before the block's HTML hides the inner blocks in the editor. With `WP_DEBUG`, the preview of such a block gives a PHP warning that says so (nothing without it); content added after the block's HTML changes nothing. The warning looks at the first characters of the preview, the editor at its first node once parsed: an end tag left over before the block's HTML (`</div>`), which the browser's parser drops, gives the warning while the editor still finds its inner blocks. Any other `<innerblocks` of the preview, even in a comment, an SVG `style` or a malformed tag, is written as text: a view that prints untrusted HTML cannot hand the editor inner blocks of its choosing.

The editor reads the preview as a browser reads a page body, and so rewrites HTML a browser rewrites: an element written directly inside a `table` (the tag among `tr`s) is moved out of it, a `tr` or `td` outside a table loses its tag, and an end tag left out is implied (`<p>` closes before a `div`). Write the tag in a cell (`<td><InnerBlocks /></td>`), and write a view a browser reads as written.

### The preview

Only the block the editor asks for renders as a preview: its view gets `$isPreview = true`. A block rendered inside its view (`do_blocks()`, `the_content`), even one of the same name, renders as on the page, with its inner blocks in place of its tag; if it fails, it renders as it would on the page, without failing the preview.

The preview renders with the block's post: the `postId` of its context (each post of a query loop), else the post being edited; a template of the site editor or a widget area has no such post. WordPress renders the preview with a post only for a user who may edit it: when it refuses the post of the context (an author previewing a query loop that lists another author's post), the editor asks again with the post being edited. The rest of the context the editor gives the block (`queryId`, `query`, a parent block's values) reaches the view in `$block->context`, for the keys its `usesContext` lists that at least one registered block provides (`providesContext`: `core/query` provides `queryId` and `query`), and only for a block the engine renders (its render callback comes from `renderCallback()`): a core or third-party block previewed through the same route gets none of it. A key no block provides, such as `commentId`, which a comment template sets while it renders, never comes from the editor; `postId` and `postType` come from the post of the request only.

**That context comes from the browser: do not trust it.** Any logged-in user who may edit a post can send any value for those keys. A view that loads data from an ID of its context (`commentId`, a parent's post ID...) checks that the current user may read it (`current_user_can('read_post', $id)`, the comment's status...), as WordPress's own blocks should.

**A view that throws never takes the page down.** The error goes to the error reporter (the PHP error log by default; pass your own `ErrorReporter` to `BlockEditor`), and the block renders as nothing on the page. With `WP_DEBUG`, a warning stands in its place (`<div class="hexablock-render-error" role="alert">`). In the editor, the block shows an error message; only `WP_DEBUG` adds what the error was.

**Limits.** For the post of the context that WordPress refuses, the editor shows the block with the post being edited, not with the post the page shows. On the page, WordPress's own post template gives the blocks inside it `postId` and `postType` only: a block that reads `queryId` there gets it in the editor, not on the page.

## Dynamic, hybrid and static blocks

Overrides are made for server-rendered blocks. The blocks of the HexaBlock catalog are **dynamic** (`save` returns `null`) or **hybrid** (`save` returns `<InnerBlocks.Content />` alone and the wrapper is rendered in PHP), so their markup can change at any time without invalidating saved posts. **Static** blocks, whose markup is stored in `post_content`, are supported for third-party and project blocks, behind safeguards: changing what they save goes through deprecations, and a view override does not apply to them.

- [ADR 0001: dynamic, hybrid and static blocks](docs/adr/0001-dynamic-hybrid-and-static-blocks.md): the policy, its rules (R1 to R7) and why.
- [block.json conventions](docs/block-json-conventions.md): how a block declares its mode.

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

The editor runtime (`resources/js/block-editor.js`) has two more suites. Its Node tests (`tests/js`, `node --test tests/js/*.test.js`) run with `composer test:unit`. Its real-browser test (`tests/browser`) loads it in Chromium, on doubles of the `wp.*` globals and without WordPress, and checks what the preview leaves out (`javascript:` URLs, `data:` URLs by element, event handlers, SVG animations, the text of styles); CI runs it in its own job. It runs in Chromium only, on doubles: no real React, no `Edit` component and no `apiFetch` request, and the doubles do not handle `dangerouslySetInnerHTML`, which the runtime never uses:

```bash
npm ci
npx playwright install chromium
npm run test:browser
```

The repository follows the [Pollora harness](https://github.com/Pollora/harness), profile `core`: `AGENTS.md` lists the rules it checks. CI runs them in `.github/workflows/harness.yml`, which also runs the integration suite on the latest WordPress, and `.github/workflows/wordpress.yml` runs that suite on every supported WordPress and PHP version. CI runs the integration suite with `WP_DEBUG` on only: a change to a warning is also run locally without `WP_DEBUG`, where its tests expect no warning.

## License

MIT. See [LICENSE](LICENSE).
