<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Pollora\HexaBlock\Core\Domain\Contracts\DebugWarnings;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RenderCallback;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

require_once __DIR__.'/EditorDoubles.php';

beforeEach(function (): void {
    WP_Block_Type_Registry::get_instance()->reset();
    WP_Block_Type_Registry::get_instance()->register('core/query', providesContext: ['queryId' => 'queryId', 'query' => 'query']);
    WP_Block_Type_Registry::get_instance()->register('acme/toned', providesContext: ['acme/tone' => 'tone']);
});

/** The render callback of a block the engine renders. */
function engineCallback(): RenderCallback
{
    return new RenderCallback(blockRenderer(), editorBlock('card'));
}

function rendererRequest(string $block, array $params = []): WP_REST_Request
{
    return new WP_REST_Request('POST', RestBlockPreview::RENDERER_ROUTE.$block, $params);
}

it('previews the block the block renderer route names, while it runs, and only then', function (): void {
    $preview = new RestBlockPreview;
    $response = new stdClass;

    expect($preview->isPreviewing('acme/card'))->toBeFalse()
        ->and($preview->start($response, null, rendererRequest('acme/card')))->toBe($response)
        ->and($preview->isPreviewing('acme/card'))->toBeTrue()
        ->and($preview->isPreviewing('acme/other'))->toBeFalse()
        ->and($preview->end($response))->toBe($response)
        ->and($preview->isPreviewing('acme/card'))->toBeFalse();
});

it('previews nothing for any other REST route, or without a request', function (mixed $request): void {
    $preview = new RestBlockPreview;
    $preview->start(null, null, $request);

    expect($preview->isPreviewing('acme/card'))->toBeFalse();
})->with([
    'posts route' => fn (): WP_REST_Request => new WP_REST_Request('GET', '/wp/v2/posts'),
    'block types route' => fn (): WP_REST_Request => new WP_REST_Request('GET', '/wp/v2/block-types/acme/card'),
    'not a request' => null,
]);

it('keeps the preview around a REST request dispatched while the block renders', function (): void {
    $preview = new RestBlockPreview;

    $preview->start(null, null, rendererRequest('acme/posts'));
    $preview->start(null, null, new WP_REST_Request('GET', '/wp/v2/posts'));
    $preview->end(null);

    expect($preview->isPreviewing('acme/posts'))->toBeTrue();

    $preview->end(null);

    expect($preview->isPreviewing('acme/posts'))->toBeFalse();
});

it('ignores an end without a start', function (): void {
    $preview = new RestBlockPreview;
    $preview->end(null);
    $preview->start(null, null, rendererRequest('acme/card'));

    expect($preview->isPreviewing('acme/card'))->toBeTrue();
});

it('hooks on the REST server and on the block context once', function (): void {
    $preview = new RestBlockPreview;

    Filters\expectAdded('rest_request_before_callbacks')->once()->with([$preview, 'start'], 10, 3);
    Filters\expectAdded('rest_request_after_callbacks')->once()->with([$preview, 'end'], 10, 1);
    Filters\expectAdded('render_block_context')->once()->with([$preview, 'context'], 10, 3);

    expect($preview->listen())->toBe($preview);

    $preview->listen();
});

it('answers a failed preview with a REST error, and leaves other responses alone', function (): void {
    $preview = new RestBlockPreview;
    $response = ['rendered' => ''];

    $preview->start($response, null, rendererRequest('acme/card'));
    $preview->fail('The block "acme/card" could not be rendered.');
    $error = $preview->end($response);

    expect($error)->toBeInstanceOf(WP_Error::class)
        ->and($error->get_error_code())->toBe(RestBlockPreview::ERROR_CODE)
        ->and($error->get_error_message())->toBe('The block "acme/card" could not be rendered.')
        ->and($error->get_error_data())->toBe(['status' => 500]);

    $preview->start($response, null, rendererRequest('acme/card'));

    expect($preview->end($response))->toBe($response);
});

it('fails the block renderer request, not a REST request dispatched inside it', function (): void {
    $preview = new RestBlockPreview;
    $posts = ['posts'];

    $preview->start(null, null, rendererRequest('acme/posts'));
    $preview->start($posts, null, new WP_REST_Request('GET', '/wp/v2/posts'));
    $preview->fail('failed');

    expect($preview->end($posts))->toBe($posts)
        ->and($preview->end(null))->toBeInstanceOf(WP_Error::class);
});

it('ignores a failure outside a preview', function (): void {
    $preview = new RestBlockPreview;
    $preview->fail('failed');
    $preview->start('response', null, new WP_REST_Request('GET', '/wp/v2/posts'));
    $preview->fail('failed');

    expect($preview->end('response'))->toBe('response');
});

it('gives the previewed block the context it has in the editor, for the keys its type uses', function (): void {
    WP_Block_Type_Registry::get_instance()->register('acme/looped', ['postId', 'postType', 'queryId', 'acme/tone'], engineCallback());
    $preview = new RestBlockPreview;
    $preview->start(null, null, rendererRequest('acme/looped', [RestBlockPreview::CONTEXT_PARAMETER => [
        'queryId' => 3,
        'acme/tone' => 'dark',
        'postId' => 999,
        'postType' => 'page',
        'unused' => 'x',
        0 => 'numeric',
    ]]));

    expect($preview->context(['postId' => 12, 'postType' => 'post'], ['blockName' => 'acme/looped'], null))
        ->toBe(['postId' => 12, 'postType' => 'post', 'queryId' => 3, 'acme/tone' => 'dark'])
        // Once: a block of the same name rendered inside the view is not the preview.
        ->and($preview->context(['postId' => 12], ['blockName' => 'acme/looped'], null))->toBe(['postId' => 12]);
});

it('leaves the context of other blocks alone', function (array $parsedBlock, ?object $parent): void {
    WP_Block_Type_Registry::get_instance()->register('acme/looped', ['queryId'], engineCallback());
    $preview = new RestBlockPreview;
    $preview->start(null, null, rendererRequest('acme/looped', [RestBlockPreview::CONTEXT_PARAMETER => ['queryId' => 3]]));

    expect($preview->context(['postId' => 1], $parsedBlock, $parent))->toBe(['postId' => 1]);
})->with([
    'another block' => [['blockName' => 'acme/other'], null],
    'an inner block' => [['blockName' => 'acme/looped'], new stdClass],
]);

it('gives no context outside a preview, or when the editor sent none or an invalid one', function (mixed $request): void {
    WP_Block_Type_Registry::get_instance()->register('acme/looped', ['queryId'], engineCallback());
    $preview = new RestBlockPreview;
    $preview->start(null, null, $request);

    expect($preview->context(['postId' => 1], ['blockName' => 'acme/looped'], null))->toBe(['postId' => 1]);
})->with([
    'another route' => fn (): WP_REST_Request => new WP_REST_Request('GET', '/wp/v2/posts', [RestBlockPreview::CONTEXT_PARAMETER => ['queryId' => 3]]),
    'no context' => fn (): WP_REST_Request => rendererRequest('acme/looped'),
    'a string' => fn (): WP_REST_Request => rendererRequest('acme/looped', [RestBlockPreview::CONTEXT_PARAMETER => 'queryId=3']),
]);

it('gives no context to an unregistered block', function (): void {
    $preview = new RestBlockPreview;
    $preview->start(null, null, rendererRequest('acme/unregistered', [RestBlockPreview::CONTEXT_PARAMETER => ['queryId' => 3]]));

    expect($preview->context([], ['blockName' => 'acme/unregistered'], null))->toBe([]);
});

it('never gives the context the client sent to a block the engine does not render', function (mixed $callback): void {
    WP_Block_Type_Registry::get_instance()->register('core/comment-content', ['commentId'], $callback);
    $preview = new RestBlockPreview;
    $preview->start(null, null, rendererRequest('core/comment-content', [RestBlockPreview::CONTEXT_PARAMETER => ['commentId' => 123]]));

    expect($preview->context(['postId' => 1], ['blockName' => 'core/comment-content'], null))->toBe(['postId' => 1]);
})->with([
    'a core callback' => 'render_block_core_comment_content',
    'a closure' => fn (): Closure => static fn (): string => '',
    'none' => null,
]);

it('takes from the client only the context keys a registered block provides', function (): void {
    $registry = WP_Block_Type_Registry::get_instance();
    $registry->register('acme/looped', ['queryId', 'commentId', 'acme/tone', 'acme/size'], engineCallback());
    $registry->register('core/query', providesContext: ['queryId' => 'queryId', 'query' => 'query']);
    $registry->register('acme/toned', providesContext: ['acme/tone' => 'tone']);
    $preview = new RestBlockPreview;
    $preview->start(null, null, rendererRequest('acme/looped', [RestBlockPreview::CONTEXT_PARAMETER => [
        'queryId' => 3,
        'commentId' => 9,
        'acme/tone' => 'dark',
        'acme/size' => 'big',
    ]]));

    expect($preview->context([], ['blockName' => 'acme/looped'], null))->toBe(['queryId' => 3, 'acme/tone' => 'dark']);
});

/** Debug warnings that keep their messages. */
function recordingWarnings(): DebugWarnings
{
    return new class implements DebugWarnings
    {
        /** @var list<string> */
        public array $messages = [];

        public function warn(string $message): void
        {
            $this->messages[] = $message;
        }
    };
}

/**
 * The warnings of the end of a preview of `$block` that answered `$response`.
 *
 * @return list<string>
 */
function previewWarnings(string $block, mixed $response, bool $fails = false): array
{
    $warnings = recordingWarnings();
    $preview = new RestBlockPreview($warnings);
    $preview->start($response, null, rendererRequest($block));

    if ($fails) {
        $preview->fail('failed');
    }

    $preview->end($response);

    return $warnings->messages;
}

it('warns when something stands before the comment that opens the preview of a block the engine renders', function (string $before): void {
    WP_Block_Type_Registry::get_instance()->register('acme/card', renderCallback: engineCallback());

    expect(previewWarnings('acme/card', ['rendered' => $before.'<!--hexablock-slot:'.str_repeat('ab', 16).'--><section></section>']))
        ->toHaveCount(1)
        ->and(previewWarnings('acme/card', ['rendered' => $before.'<!--hexablock-slot:'.str_repeat('ab', 16).'-->'])[0])
        ->toStartWith('HexaBlock: something was added before the HTML of the block "acme/card" in its editor preview');
})->with([
    'an element' => '<div>Ad</div>',
    'a blank' => "\n",
    'a comment' => '<!-- ad -->',
    // A limit: the browser's parser drops this end tag and the editor still finds the inner blocks, but it warns.
    'an end tag left over' => '</div>',
]);

it('does not warn for a preview that opens with its comment, holds none, failed, or is not a block the engine renders', function (string $block, mixed $response, bool $fails): void {
    WP_Block_Type_Registry::get_instance()->register('acme/card', renderCallback: engineCallback());
    WP_Block_Type_Registry::get_instance()->register('core/html', renderCallback: static fn (): string => '');

    expect(previewWarnings($block, $response, $fails))->toBe([]);
})->with([
    'the comment first, content after' => ['acme/card', ['rendered' => '<!--hexablock-slot:'.str_repeat('ab', 16).'--><section></section><div>Ad</div>'], false],
    'no comment' => ['acme/card', ['rendered' => '<div>Ad</div><section></section>'], false],
    'a comment without a token' => ['acme/card', ['rendered' => '<div>Ad</div><!--hexablock-slot:--><section></section>'], false],
    'a failed preview' => ['acme/card', ['rendered' => '<div>Ad</div><!--hexablock-slot:'.str_repeat('ab', 16).'-->'], true],
    'no rendered HTML' => ['acme/card', ['code' => 'x'], false],
    'not an array' => ['acme/card', 'response', false],
    'a block of another callback' => ['core/html', ['rendered' => '<div>Ad</div><!--hexablock-slot:'.str_repeat('ab', 16).'-->'], false],
    'an unregistered block' => ['acme/unregistered', ['rendered' => '<div>Ad</div><!--hexablock-slot:'.str_repeat('ab', 16).'-->'], false],
]);
