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
