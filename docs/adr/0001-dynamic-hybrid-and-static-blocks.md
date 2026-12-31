# ADR 0001: dynamic, hybrid and static blocks

- **Status:** accepted
- **Date:** 2026-12-15
- **Issue:** [#23](https://github.com/Pollora/hexablock-core/issues/23), epic [#16](https://github.com/Pollora/hexablock-core/issues/16)

## Context

A Gutenberg block stores its content in `post_content` in one of three ways:

| Mode | `save` in JavaScript | What `post_content` holds | Who renders the markup on the site |
| --- | --- | --- | --- |
| **Dynamic** | `() => null` | the block comment and its attributes | PHP, on every request |
| **Hybrid** | `() => <InnerBlocks.Content />` | the attributes and the markup of the inner blocks, nothing else | PHP renders the wrapper, each inner block renders itself |
| **Static** | returns the full markup | the attributes and the full markup of the block | nobody: WordPress prints the stored markup |

hexablock-core exists so that a project can replace one part of a block (its view, styles, scripts, attribute defaults or editor controls) and keep receiving updates for the rest. That promise holds for dynamic and hybrid blocks, and breaks for static ones:

1. **Changing the output of a static block invalidates existing content.** When the editor opens a post, it runs the block's `save` with the stored attributes and compares the result with the stored markup. If they differ, the block shows "This block contains unexpected or invalid content." A new view, a changed default (defaults are not serialized, so `save` sees the new one) or a removed attribute all change that result.
2. **PHP cannot override a static block.** Its markup is produced by JavaScript in the editor and frozen in the database. A classic theme or a Pollora project, which overrides a block with a `render.php` or a Blade view, has nothing to override: the override chain of [#4](https://github.com/Pollora/hexablock-core/issues/4) has no view to replace. Changing it means a JavaScript build and a `save` function, which is what the engine is meant to spare projects.
3. **What PHP does to a static block is invisible in the editor.** Rewriting the stored markup on the site (with a `render_block` filter or a render callback) produces a page the editor never shows, which breaks the editor parity of epic [#15](https://github.com/Pollora/hexablock-core/issues/15).

Dynamic and hybrid blocks have none of these problems: `post_content` holds data, not markup, so the markup can change at any time without touching saved content, and it comes from a PHP view that the override chain can replace.

## Decision

The rules below are numbered R1 to R7 so that issues, code and error messages can cite them (for example "ADR 0001, R6").

### Catalog blocks: dynamic or hybrid

- **R1.** Every block of the HexaBlock catalog is **dynamic** or **hybrid**. No catalog block is static.
- **R2.** A **dynamic** block has `save: () => null` and a view file next to its `block.json` (`render.php`, or `render.<ext>` for another engine). Its `block.json` does **not** declare `render`: the engine finds the view through the override chain and registers its own render callback, so that a theme's view override applies and a failing view never takes the page down. With a `render` key, any registration made without the engine's callback (a plain `register_block_type()`, a metadata collection) would have WordPress include the file itself, bypassing the override chain and printing `<InnerBlocks />` as is; without it, such a registration has no render callback, so WordPress (`WP_Block::render()`) prints only the saved inner content (before any `render_block` filter): it renders no wrapper (nothing for a dynamic block, the inner blocks alone for a hybrid one), which is easy to notice. The view produces all of its markup, wrapper included, from `$attributes` and the block context.
- **R3.** A **hybrid** block has a `save` that returns `<InnerBlocks.Content />` and nothing else: no wrapper element, no attribute, no text. Its view renders the wrapper and writes the `<InnerBlocks />` tag once, where the inner blocks go: on the site the engine replaces it with the inner blocks, already rendered; in the editor the editable inner blocks are placed there. The view does not print `$content` itself: in the editor's preview the inner blocks are not rendered yet and `$content` is empty, so the editor could not tell where they go. This `save` is frozen: changing it makes the block static and falls under R5. How the engine reads the tag is in the README, [`<InnerBlocks />`](../../README.md#innerblocks-): the tag gives way to a `div` that holds the inner blocks; only the first tag counts, the others are dropped; the options of `useInnerBlocksProps` (`allowedBlocks`, `template`, `templateLock`...) are written as attributes of the tag; the tag may be the view's root element. Since the view does not print `$content`, a hybrid view that leaves the tag out prints no inner blocks on the site: the engine adds them only in place of the tag.
- **R4.** On a dynamic or hybrid block every layer can be overridden freely, attribute defaults included: no saved content depends on the markup, so no deprecation is needed. The inner blocks of a hybrid block are blocks of their own, each with its own mode.

### Static blocks: a secondary mode with safeguards

Static blocks remain supported, for third-party blocks (core blocks, other plugins) and for blocks a project writes itself. The engine treats every block outside the catalog as static by default, even when it has a server-side render. Having a `render` or a render callback does not make a block dynamic: some static blocks have one to enrich their stored markup (R7). `core/image`, for example, saves its full markup and is also registered with a render callback. Telling such a block apart from a dynamic one in PHP alone is not reliable, so the engine does not try; how a block outside the catalog could opt out of this default is an open question.

- **R5.** The markup of a static block changes only through the static override API ([#24](https://github.com/Pollora/hexablock-core/issues/24)): the editor components are replaced slot by slot, and overriding `save` pushes the previous `save`, with its attributes, into `deprecated`, so that existing content migrates silently when it is opened.
- **R6.** Overriding an attribute default of a static block either generates a deprecation for the previous default or is refused with an explicit error ([#25](https://github.com/Pollora/hexablock-core/issues/25)). Removing or renaming an attribute of a static block follows the same rule.
- **R7.** PHP may enrich the stored markup of a static block (a render callback that receives `$content` and edits it with `WP_HTML_Tag_Processor`) only when the editor shows the same change, for example through the `editor.BlockListBlock` filter for classes and attributes. Without that equivalent, the engine warns in debug mode ([#24](https://github.com/Pollora/hexablock-core/issues/24)). A view override (a `render.php`, or any `render.<ext>`, found for a static block in the override chain) is the extreme case of this enrichment, with no editor equivalent: the site would print the view while the editor keeps showing the markup of `save`. The engine does not use it and warns in debug mode.

## Enforcement

Each rule is checked where the engine can see the mistake. A warning or an error raised by one of these checks names the rule (`ADR 0001, R6`) and links this document.

| Rule | Check | Where |
| --- | --- | --- |
| R1 to R3 | The catalog's CI rejects a block whose `save` returns anything other than `null` or a lone `<InnerBlocks.Content />`, and its content fixtures catch a block that changed mode | [hexablock](https://github.com/Pollora/hexablock): content fixtures ([hexablock#30](https://github.com/Pollora/hexablock/issues/30)); the `save` check: [hexablock#35](https://github.com/Pollora/hexablock/issues/35) |
| R4, R6 | Merging metadata accepts any default on a catalog block; on a static block it hands the change to the guard of R6 | [#5](https://github.com/Pollora/hexablock-core/issues/5), [#25](https://github.com/Pollora/hexablock-core/issues/25) |
| R5, R7 | `overrideSave()` generates the deprecation; PHP enrichment without an editor equivalent warns in debug mode | [#24](https://github.com/Pollora/hexablock-core/issues/24) |
| R7 | The registration ignores a view override for a static block (any block outside the catalog, by default), and warns in debug mode | registration of the blocks ([#5](https://github.com/Pollora/hexablock-core/issues/5), [#8](https://github.com/Pollora/hexablock-core/issues/8)) |

Projects write the JavaScript side of R5 and R7 (a replaced component, an overridden `save`, an `editor.BlockListBlock` filter) with the editor extension API and `@hexablock/sdk` ([#26](https://github.com/Pollora/hexablock-core/issues/26)), which loads their scripts before the blocks are registered.

Every check of R5 to R7 comes with a fixture test: a post saved before the override opens in the editor without an invalid block (acceptance criterion of epic [#16](https://github.com/Pollora/hexablock-core/issues/16)).

The block.json side of these rules is in [block.json conventions](../block-json-conventions.md).

## Consequences

- A project overrides a catalog block with PHP files only (a `render.php`, a Blade view, a `style.css`), in a classic theme, Bedrock or Pollora, and never invalidates a saved post.
- Catalog blocks pay a server render on every request, and the editor shows them through a server render too (epic [#15](https://github.com/Pollora/hexablock-core/issues/15) and the render modes of [#19](https://github.com/Pollora/hexablock-core/issues/19) keep it fast and faithful). Caching the output is the engine's job ([#21](https://github.com/Pollora/hexablock-core/issues/21)).
- A server-rendered block reads its attributes from the block comment only: attributes with a `source` (read from the saved markup) are not available in PHP, so catalog blocks do not use them.
- Content stays readable without the plugin only for its inner blocks: a dynamic block prints nothing when the plugin that registers it is deactivated. This is the usual trade-off of dynamic blocks and is accepted.
- Static blocks cost more to override (a JavaScript build, deprecations), and that cost stays with the projects and third-party blocks that choose them.

## Alternatives considered

- **Static catalog blocks with automatic deprecations everywhere.** Every override would add an entry to `deprecated`, and classic and Pollora projects would still need JavaScript to override a view. Rejected: it makes the most common override (a new view) the most expensive one.
- **Dynamic only, static not supported.** Simpler, but it leaves out core blocks and every third-party block a project wants to adapt. Static support is kept as a secondary mode, behind the safeguards R5 to R7.
- **Rewrite the stored markup of static blocks in PHP on the site.** Cheap, but the editor would show something else than the site (rule R7 allows it only with an editor equivalent).

## Open questions

- **Blocks outside the catalog that are truly dynamic.** By default they are treated as static. Whether a block (a project block, a third-party plugin block) can declare itself dynamic or hybrid, and how, is not decided.
