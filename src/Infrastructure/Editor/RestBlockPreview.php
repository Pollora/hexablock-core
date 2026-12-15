<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Infrastructure\Editor;

use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use WP_Error;
use WP_REST_Request;

/**
 * Adapter: the preview is the request to the core block renderer REST route (`/wp/v2/block-renderer/<name>`).
 *
 * The block editor previews a dynamic block through that route, which calls the block's render callback. The preview
 * is active from `rest_request_before_callbacks` to `rest_request_after_callbacks` of that route. WordPress fires both
 * filters for every request it dispatches, so they are tracked as a stack: a REST request made while a block renders
 * (rest_do_request() for a list of posts, say) neither starts nor ends the preview around it.
 *
 * A failed preview answers with an error instead of the HTML: the editor runtime shows its message on the block, as it
 * does for any request that fails.
 */
final class RestBlockPreview implements EditorPreview
{
    /** REST route prefix of the core block renderer. */
    public const string RENDERER_ROUTE = '/wp/v2/block-renderer/';

    /** Code of the REST error a failed preview answers with. */
    public const string ERROR_CODE = 'hexablock_render_failed';

    /** @var list<array{isRenderer: bool, failure: ?string}> one entry per REST request being dispatched */
    private array $requests = [];

    private bool $isListening = false;

    /**
     * Hooks the adapter on the REST server, once.
     */
    public function listen(): self
    {
        if (! $this->isListening) {
            add_filter('rest_request_before_callbacks', [$this, 'start'], 10, 3);
            add_filter('rest_request_after_callbacks', [$this, 'end'], 10, 1);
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
        $isRenderer = $request instanceof WP_REST_Request && str_starts_with($request->get_route(), self::RENDERER_ROUTE);
        $this->requests[] = ['isRenderer' => $isRenderer, 'failure' => null];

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

        if ($request === null || $request['failure'] === null) {
            return $response;
        }

        return new WP_Error(self::ERROR_CODE, $request['failure'], ['status' => 500]);
    }

    public function isActive(): bool
    {
        return $this->current() !== null;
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
            if ($this->requests[$index]['isRenderer']) {
                return $index;
            }
        }

        return null;
    }
}
