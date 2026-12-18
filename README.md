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

Call `Blocks::extend()` before the block is registered (before `init`): a call made after only warns in debug mode (`WP_DEBUG`), since the block keeps the metadata it was registered with. The merge runs once, in PHP, when WordPress reads the `block.json` of a block (the `block_type_metadata` filter), so everything built from that metadata sees the same definition: the registered block type, the attribute validation of `/wp/v2/block-renderer`, the REST API and the block definitions the editor receives from the server. Two things come after the merge and win over it:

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

Each method of `Blocks::extend()` is a patch with the same rules: `defaults(['color' => 'rouge'])` is `{"attributes": {"color": {"default": "rouge"}}}`, `supports([...])` is `{"supports": {...}}`, and so on. `attributes` and `supports` are objects: an override that gives them in another shape (`"attributes": ["x"]`, `"supports": true`) is ignored, with a warning in debug mode. So is an attribute that is not an object, and a new attribute without a `type`, since WordPress validates every attribute against its type: `defaults(['typo' => 'x'])` on a block without a `typo` attribute is ignored with a warning; add the attribute with `attributes(['typo' => ['type' => 'string', 'default' => 'x']])`. An override in the old typography shape (`"supports": {"fontSize": true}`) is migrated by WordPress to `supports.typography`, with its usual notice. The merge reads every partial `block.json` of the chain: the `pollora/hexablock/metadata` filter changes what `$resolver->resolve($block, OverrideLayer::Metadata)` returns, not the merge.

Limits:

- A relative path in a partial file (`"style": "file:./style.css"`, and the other asset keys) is resolved by WordPress from the directory of the block, not from the directory of the partial. To change a stylesheet or a script, override the file itself.
- PHP reads `{}` and `[]` alike: an empty object in a partial empties a list or a value, and changes nothing in an object.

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

Further `<InnerBlocks />` tags are dropped: Gutenberg keeps one list of inner blocks per block. A tag inside an HTML comment, or inside a `script`, `style`, `textarea` or `title` element, is text and is left alone. The tag may be anywhere in the root, or the root itself. Inline styles, there and on every element of the view, are applied in the editor as the server wrote them: `data:` URLs and `!important` are kept. A `template` element renders empty in the editor: its content shows on the page neither, and only a script, which does not run in the editor, would use it.

**The editor's preview leaves out what could run code in the editor**, where the page keeps the view's HTML as it is: `script`, `base`, `meta`, `object` and `embed` elements; event handlers (`on*`) and `srcdoc`; and in `href`, `src`, `action`, `formaction`, `xlink:href`, `poster` and `data`, a URL whose scheme is not `http`, `https`, `mailto` or `tel`, a relative URL, an anchor or a `data:image/…` (so `javascript:` goes). An SVG animation (`animate`, `set`, `animateMotion`, `animateTransform`, `discard`) that targets `href`, `xlink:href` or an event handler goes too, and its `to`, `from`, `by` and `values` follow the rule of URLs. Nothing of the view is set as HTML in the editor: the text of a `style`, in HTML or in SVG, stays text.

In the preview, the server signs the marker it writes in place of `<InnerBlocks />` with a token drawn for that render, which a comment opening the preview repeats; the editor takes only that marker, once. Any other `<innerblocks` of the preview, even in a comment, an SVG `style` or a malformed tag, is written as text: a view that prints untrusted HTML cannot hand the editor inner blocks of its choosing.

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

The repository follows the [Pollora harness](https://github.com/Pollora/harness), profile `core`: `AGENTS.md` lists the rules it checks. CI runs them in `.github/workflows/harness.yml`, which also runs the integration suite on the latest WordPress, and `.github/workflows/wordpress.yml` runs that suite on every supported WordPress and PHP version.

## License

MIT. See [LICENSE](LICENSE).
