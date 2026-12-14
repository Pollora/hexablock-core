<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidViewVariableException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;

it('exposes the documented variables and the block-specific context', function (): void {
    $block = new stdClass;

    $variables = (new ViewContext(['title' => 'Hi'], '<p>inner</p>', $block, true, ['posts' => [1, 2]]))->variables();

    expect($variables)->toBe([
        'posts' => [1, 2],
        'attributes' => ['title' => 'Hi'],
        'content' => '<p>inner</p>',
        'block' => $block,
        'isPreview' => true,
    ]);
});

it('defaults to an empty front-end context', function (): void {
    expect((new ViewContext)->variables())->toBe([
        'attributes' => [],
        'content' => '',
        'block' => null,
        'isPreview' => false,
    ]);
});

it('refuses a context key that cannot be a view variable', function (string $key, string $message): void {
    expect(fn (): ViewContext => new ViewContext(context: [$key => 'value']))
        ->toThrow(InvalidViewVariableException::class, $message);
})->with([
    'a reserved name' => ['attributes', 'every view receives'],
    'isPreview' => ['isPreview', 'every view receives'],
    '$this' => ['this', 'every view receives'],
    'an engine-internal name' => ['__path', 'keep for themselves'],
    'a dashed name' => ['menu-items', 'PHP variable name'],
    'a name starting with a digit' => ['1st', 'PHP variable name'],
    'a trailing newline' => ["posts\n", 'PHP variable name'],
]);

it('refuses a list as block context', function (): void {
    expect(fn (): ViewContext => new ViewContext(context: ['a', 'b']))
        ->toThrow(InvalidViewVariableException::class, '"0" cannot be a view variable');
});
