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
- Registering the hooks twice (a plugin and a theme each register theirs) puts the override in the field once.
- The override is registered under a handle of its own, `hexablock-override/{block}/{field}` (`hexablock-override/hexablock/card/editor-style`), which WordPress never generates: it cannot take the place of a named handle.
- Every block registered from a `block.json` is concerned, except those of WordPress (`core/*`), whose styles may come from one shared stylesheet.
- A plain file is served from the theme, the plugin or the directory that holds it, as WordPress builds their URLs (a moved content directory, such as Bedrock's `web/app`, included), with its modification time as version and its `-rtl.css` sibling on a right-to-left site. Symbolic links are followed as WordPress follows them: a theme in a linked folder, an active plugin linked into the plugins directory (a Composer `path` repository, whose `__DIR__` is outside it), a folder linked into the must-use plugins directory. A file outside the themes, the plugins, the content directory and the WordPress directory has no URL: the block keeps its own file, with a warning in debug mode.
- **A theme whose folder WordPress does not serve** (outside the content directory, the WordPress directory and the plugins directories, which is where `get_theme_root_uri()` can find a URL) gives its plain files no URL either: the block keeps its own file, with a warning in debug mode. This is the case of a **Pollora** project, whose themes sit in `themes/` at the root of the project and serve their files through their Vite build only: list the overrides among the entries of the build and give it to the factory (`ViteBuild::pollora()`, below).
- An overridden `view.js` is registered with the dependencies of the `view.asset.php` next to it, and without one, with those of the `view.asset.php` next to the block's view script it replaces (`build/view.asset.php` for `file:./build/view.js`): an override that imports what the block's script imports (`@wordpress/interactivity`) needs nothing more. An override that imports another module lists it in a `view.asset.php` of its own (`<?php return ['dependencies' => ['@wordpress/interactivity', '@acme/store']];`), whose `version` is used too.
- A block that loads its `view.js` as a classic script (`"viewScript": "file:./view.js"`, or `script`) and has no `viewScriptModule` keeps it: a `view.js` override is a script module, and both would run. The override is not loaded, with a warning in debug mode.
- `pollora/hexablock/asset_url` receives the URL found (or null), the path and the block name, and returns a URL, or null to keep the block's file. A URL it changes serves the same file from elsewhere: the version, the path (inline printing of a small stylesheet) and the `-rtl.css` sibling stay those of the file:

  ```php
  add_filter('pollora/hexablock/asset_url', fn (?string $url, string $path) => str_replace(home_url(), 'https://cdn.example.com', (string) $url), 10, 2);
  ```

A callback of a layer filter (`pollora/hexablock/style`...) or of `pollora/hexablock/asset_url` that returns anything else than a string or null does not stop the site: the block keeps its own file, with a warning in debug mode (`WP_DEBUG`) that names the filter.

Limits: fields given as arguments of `register_block_type()` (`['style' => ...]`) replace those of `block.json` after it is read, so they are not overridden. A block registered a second time in the same request finds the handles WordPress generated the first time (`hexablock-card-style`), which WordPress returns before the override: a warning says so in debug mode.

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
