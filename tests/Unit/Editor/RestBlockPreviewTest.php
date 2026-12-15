<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Pollora\HexaBlock\Core\Infrastructure\Editor\RestBlockPreview;

it('is active while the block renderer route runs, and only then', function (): void {
    $preview = new RestBlockPreview;
    $response = new stdClass;

    expect($preview->isActive())->toBeFalse()
        ->and($preview->start($response, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/card')))->toBe($response)
        ->and($preview->isActive())->toBeTrue()
        ->and($preview->end($response))->toBe($response)
        ->and($preview->isActive())->toBeFalse();
});

it('stays inactive for any other REST route, or without a request', function (mixed $request): void {
    $preview = new RestBlockPreview;
    $preview->start(null, null, $request);

    expect($preview->isActive())->toBeFalse();
})->with([
    'posts route' => fn (): WP_REST_Request => new WP_REST_Request('GET', '/wp/v2/posts'),
    'block types route' => fn (): WP_REST_Request => new WP_REST_Request('GET', '/wp/v2/block-types/acme/card'),
    'not a request' => null,
]);

it('stays active around a REST request dispatched while the block renders', function (): void {
    $preview = new RestBlockPreview;

    $preview->start(null, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/posts'));
    $preview->start(null, null, new WP_REST_Request('GET', '/wp/v2/posts'));
    $preview->end(null);

    expect($preview->isActive())->toBeTrue();

    $preview->end(null);

    expect($preview->isActive())->toBeFalse();
});

it('ignores an end without a start', function (): void {
    $preview = new RestBlockPreview;
    $preview->end(null);
    $preview->start(null, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/card'));

    expect($preview->isActive())->toBeTrue();
});

it('hooks on the REST server once', function (): void {
    $preview = new RestBlockPreview;

    Filters\expectAdded('rest_request_before_callbacks')->once()->with([$preview, 'start'], 10, 3);
    Filters\expectAdded('rest_request_after_callbacks')->once()->with([$preview, 'end'], 10, 1);

    expect($preview->listen())->toBe($preview);

    $preview->listen();
});

it('answers a failed preview with a REST error, and leaves other responses alone', function (): void {
    $preview = new RestBlockPreview;
    $response = ['rendered' => ''];

    $preview->start($response, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/card'));
    $preview->fail('The block "acme/card" could not be rendered.');
    $error = $preview->end($response);

    expect($error)->toBeInstanceOf(WP_Error::class)
        ->and($error->get_error_code())->toBe(RestBlockPreview::ERROR_CODE)
        ->and($error->get_error_message())->toBe('The block "acme/card" could not be rendered.')
        ->and($error->get_error_data())->toBe(['status' => 500]);

    $preview->start($response, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/card'));

    expect($preview->end($response))->toBe($response);
});

it('fails the block renderer request, not a REST request dispatched inside it', function (): void {
    $preview = new RestBlockPreview;
    $posts = ['posts'];

    $preview->start(null, null, new WP_REST_Request('POST', '/wp/v2/block-renderer/acme/posts'));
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
