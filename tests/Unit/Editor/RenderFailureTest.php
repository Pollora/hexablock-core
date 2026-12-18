<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Editor\RenderFailure;

it('names the block, never the error, in its message', function (): void {
    $failure = new RenderFailure('/views/card.php', new RuntimeException('secret'), 'acme/card');

    expect($failure->message())->toBe('The block "acme/card" could not be rendered.')
        ->not->toContain('secret', 'card.php');
});

it('names the error in its detail', function (): void {
    $failure = new RenderFailure('/views/card.php', new LogicException('Missing title.'), 'acme/card');

    expect($failure->detail())->toBe('The block "acme/card" could not be rendered. LogicException: Missing title.');
});

it('has a message and a context without a block name', function (): void {
    $failure = new RenderFailure('/views/card.php', new RuntimeException('x'));

    expect($failure->message())->toBe('This block could not be rendered.')
        ->and($failure->context())->toBe(['view' => '/views/card.php']);
});
