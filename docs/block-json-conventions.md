# block.json conventions

How a block declares the way it renders, so that hexablock-core can override it safely. The reasons behind these rules are in [ADR 0001: dynamic, hybrid and static blocks](adr/0001-dynamic-hybrid-and-static-blocks.md); the rule numbers (R1 to R7) refer to it.

## Every block

- `"apiVersion": 3`, so the block works in the iframed editor.
- Every attribute is declared in `block.json`, with its `type` and, when it has one, its `default`. A partial `block.json` of an override merges into it ([#5](https://github.com/Pollora/hexablock-core/issues/5)).

## Dynamic and hybrid blocks (the catalog)

Every block of the catalog is dynamic or hybrid (R1): it ships a view file next to its `block.json`, and its `block.json` has **no** `render` key (R2).

```json
{
    "$schema": "https://schemas.wp.org/trunk/block.json",
    "apiVersion": 3,
    "name": "hexablock/card",
    "attributes": {
        "title": { "type": "string", "default": "" }
    }
}
```

- The default view is `render.php` (or `render.<ext>` of another engine, such as `render.blade.php`) in the block's folder. The engine finds it through the override chain and provides the render callback. A project overrides it by placing its own view in its override directory, never by editing `block.json`. Do not add `"render": "file:./render.php"`: the engine's callback wins when it registers the block, but any other registration would have WordPress include the file itself, bypassing theme overrides and the engine's error handling (R2).
- No attribute has a `source` (`html`, `attribute`, `text`, `query`): PHP reads attributes from the block comment only, so a sourced attribute is empty in the view.
- The view adds the wrapper attributes WordPress computes from `supports` (classes, styles, anchor) with `get_block_wrapper_attributes()`, on a single root element.
- In JavaScript, `save` is `() => null` for a dynamic block (R2), or returns `<InnerBlocks.Content />` alone for a hybrid one (R3). A hybrid view writes `<InnerBlocks />` once where the inner blocks go, and does not print `$content` itself (R3). The tag is documented in the README, [`<InnerBlocks />`](../README.md#innerblocks-):
  - it gives way to a `div` that holds the inner blocks;
  - only the first tag counts, the others are dropped;
  - the options of `useInnerBlocksProps` (`allowedBlocks`, `template`, `templateLock`...) are written as attributes of the tag;
  - the tag may be the view's root element (`<InnerBlocks <?= get_block_wrapper_attributes() ?> />`).

  Since the view does not print `$content`, a hybrid view that leaves the tag out prints no inner blocks on the site: the engine adds them only in place of the tag (R3).

PHP cannot see the JavaScript `save`, so it cannot tell a dynamic block from a hybrid one, and does not need to: both keep only data in `post_content`, and every layer of both can be overridden (R4). For the same reason, a `render` key alone does not prove that a block is dynamic: see the next section.

## Static blocks (third-party and project blocks)

A **static** block's markup is produced by `save` and stored in each post. The engine treats every block outside the catalog as static by default, even when it has a `render` or a render callback: some static blocks, such as `core/image`, keep their saved markup and enrich it in PHP (R7). How a block outside the catalog could declare itself dynamic is an open question of the ADR. The engine applies the safeguards R5 to R7 to static blocks:

- its `save` and its editor components are overridden through the static override API, which generates the deprecations (R5, [#24](https://github.com/Pollora/hexablock-core/issues/24));
- changing a `default`, removing or renaming an attribute in a partial `block.json` is migrated with a deprecation or refused (R6, [#25](https://github.com/Pollora/hexablock-core/issues/25));
- a `render.php` found for it in an override directory is ignored, with a warning in debug mode (R7).

Adding `render` to a static block that already has content hands its markup to a PHP view, which receives the stored markup only as `$content`, while the editor keeps showing `save`: treat it as a change of mode, not as an override.
