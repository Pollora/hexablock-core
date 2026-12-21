<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Domain\Contracts\DebugWarnings;
use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use Pollora\HexaBlock\Core\Domain\Editor\InnerBlocksTag;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressDebugWarnings;
use WeakMap;
use WP_Block_Type_Registry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Adapter: the preview is the request to the core block renderer REST route (`/wp/v2/block-renderer/<name>`), and the
 * block it previews is the one the route names.
 *
 * The block editor previews a dynamic block through that route, which calls the block's render callback. The preview
 * lasts from `rest_request_before_callbacks` to `rest_request_after_callbacks` of that route. WordPress fires both
 * filters for every request it dispatches, so they are tracked as a stack: a REST request made while a block renders
 * (rest_do_request() for a list of posts, say) neither starts nor ends the preview around it.
 *
 * The route renders the block with the post given as `post_id` (its permission checked by WordPress), so a block in a
 * query loop gets the `postId` and `postType` of its post. The rest of the block's context in the editor (`queryId`,
 * `query`, a parent block's values...) comes as {@see self::CONTEXT_PARAMETER}, and is handed to the previewed block
 * through `render_block_context`, for the keys its block type uses that some registered block provides only, and only
 * when the engine renders it (its render callback is a {@see RenderCallback}): that context comes from the client and
 * is not to be trusted.
 *
 * A failed preview answers with an error instead of the HTML: the editor runtime shows its message on the block, as it
 * does for any request that fails.
 *
 * The editor finds the inner blocks of a preview through the comment that opens it ({@see InnerBlocksTag::mark()}). A
 * `render_block` filter (or `render_block_<name>`) that adds anything before the block's HTML hides that comment, and
 * the inner blocks are not shown: the preview of a block the engine renders says so, in debug mode only.
 */
final class RestBlockPreview implements EditorPreview
{
    /** REST route prefix of the core block renderer. */
    public const string RENDERER_ROUTE = '/wp/v2/block-renderer/';

    /** Code of the REST error a failed preview answers with. */
    public const string ERROR_CODE = 'hexablock_render_failed';

    /** Parameter of the block renderer request that holds the block's context in the editor. */
    public const string CONTEXT_PARAMETER = 'hexablock_context';

    /** Context keys that come from `post_id` only, which WordPress checks the permission of. */
    private const array POST_CONTEXT = ['postId', 'postType'];

    /** @var list<array{block: ?string, failure: ?string, context: array<string, mixed>}> one entry per REST request being dispatched */
    private array $requests = [];

    private bool $isListening = false;

    /**
     * The responses already warned about: each listening adapter (one per BlockEditor) sees every response.
     *
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $warned = null;

    public function __construct(
        private readonly DebugWarnings $warnings = new WordPressDebugWarnings,
    ) {}

    /**
     * Hooks the adapter on the REST server, once.
     */
    public function listen(): self
    {
        if (! $this->isListening) {
            add_filter('rest_request_before_callbacks', [$this, 'start'], 10, 3);
            add_filter('rest_request_after_callbacks', [$this, 'end'], 10, 1);
            add_filter('render_block_context', [$this, 'context'], 10, 3);
            $this->isListening = true;
        }

        return $this;
    }

    /**
     * Hooked on `rest_request_before_callbacks`: a REST request starts.
     *
     * @return mixed the response, untouched
     */
    public function start(mixed $response, mixed $handler = null, mixed $request = null): mixed
    {
        $block = null;
        $context = [];

        if ($request instanceof WP_REST_Request && str_starts_with($request->get_route(), self::RENDERER_ROUTE)) {
            $block = substr($request->get_route(), strlen(self::RENDERER_ROUTE));
            $context = self::contextOf($request->get_param(self::CONTEXT_PARAMETER));
        }

        $this->requests[] = ['block' => $block, 'failure' => null, 'context' => $context];

        return $response;
    }

    /**
     * Hooked on `rest_request_after_callbacks`: the innermost REST request ends, with an error if its preview failed.
     *
     * @return mixed the response, or the error of a failed preview
     */
    public function end(mixed $response): mixed
    {
        $request = array_pop($this->requests);

        if ($request === null) {
            return $response;
        }

        if ($request['failure'] !== null) {
            return new WP_Error(self::ERROR_CODE, $request['failure'], ['status' => 500]);
        }

        if ($request['block'] !== null) {
            $this->warnIfMarkerHidden($request['block'], $response);
        }

        return $response;
    }

    /**
     * Warns when the preview of a block the engine renders holds the comment that opens a signed preview elsewhere than
     * at its start: something was written before the block's HTML, after the engine rendered it, and the editor no
     * longer finds the inner blocks. Content added after the block's HTML changes nothing. Once per response, however
     * many editors listen.
     */
    private function warnIfMarkerHidden(string $block, mixed $response): void
    {
        $data = $response instanceof WP_REST_Response ? $response->get_data() : $response;
        $html = is_array($data) ? ($data['rendered'] ?? null) : null;
        $comment = '<!--'.InnerBlocksTag::TOKEN_COMMENT;

        if (! is_string($html) || str_starts_with($html, $comment) || preg_match('/'.preg_quote($comment, '/').'[a-f0-9]{32}-->/', $html) !== 1) {
            return;
        }

        $type = WP_Block_Type_Registry::get_instance()->get_registered($block);

        if ($type === null || ! $type->render_callback instanceof RenderCallback) {
            return;
        }

        self::$warned ??= new WeakMap;

        if (is_object($response)) {
            if (isset(self::$warned[$response])) {
                return;
            }

            self::$warned[$response] = true;
        }

        $this->warnings->warn(sprintf(
            'HexaBlock: something was added before the HTML of the block "%1$s" in its editor preview, by a render_block or '
            .'render_block_%1$s filter: the editor no longer finds its inner blocks, which do not show. Add content after '
            .'the block\'s HTML, or leave the editor preview (the block renderer REST route) alone.',
            $block,
        ));
    }

    /**
     * Hooked on `render_block_context`: gives the previewed block, rendered by the route at the top level, the context
     * it has in the editor, for the keys its block type uses. Applied once: blocks rendered inside its view are not
     * the preview.
     *
     * @param  mixed  $context  the context WordPress gives the block
     * @param  mixed  $parsedBlock  the block, as parse_blocks() returns it
     * @return mixed the context
     */
    public function context(mixed $context, mixed $parsedBlock = null, mixed $parent = null): mixed
    {
        $index = $this->current();

        if ($index === null || $this->requests[$index]['context'] === [] || $parent !== null || ! is_array($context)) {
            return $context;
        }

        $name = $this->requests[$index]['block'];

        if (! is_array($parsedBlock) || ($parsedBlock['blockName'] ?? null) !== $name) {
            return $context;
        }

        $given = $this->requests[$index]['context'];
        $this->requests[$index]['context'] = [];
        $type = WP_Block_Type_Registry::get_instance()->get_registered((string) $name);

        // The context comes from the client: only a block the engine renders gets it, never a core or third-party block
        // that loads data from an ID of its context without checking the user may read it (core/comment-content...).
        if ($type === null || ! $type->render_callback instanceof RenderCallback) {
            return $context;
        }

        $uses = $type->get_uses_context();
        $provided = $this->providedKeys();

        foreach (is_array($uses) ? $uses : [] as $key) {
            if (is_string($key) && array_key_exists($key, $given) && isset($provided[$key]) && ! in_array($key, self::POST_CONTEXT, true)) {
                $context[$key] = $given[$key];
            }
        }

        return $context;
    }

    /**
     * The context keys at least one registered block provides (`providesContext`). Their values come from a block's
     * attributes, which whoever edits the content already chooses; a key no block provides (`commentId`, which a
     * comment template sets while it renders) never comes from the client.
     *
     * @return array<string, true>
     */
    private function providedKeys(): array
    {
        $keys = [];

        foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $type) {
            foreach (is_array($type->provides_context) ? array_keys($type->provides_context) : [] as $key) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
            }
        }

        return $keys;
    }

    public function isPreviewing(string $blockName): bool
    {
        $index = $this->current();

        return $index !== null && $this->requests[$index]['block'] === $blockName;
    }

    public function fail(string $message): void
    {
        $index = $this->current();

        if ($index !== null) {
            $this->requests[$index]['failure'] = $message;
        }
    }

    /**
     * The innermost block renderer request being dispatched.
     */
    private function current(): ?int
    {
        for ($index = count($this->requests) - 1; $index >= 0; $index--) {
            if ($this->requests[$index]['block'] !== null) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function contextOf(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_filter($value, static fn (int|string $key): bool => is_string($key) && $key !== '', ARRAY_FILTER_USE_KEY);
    }
}
