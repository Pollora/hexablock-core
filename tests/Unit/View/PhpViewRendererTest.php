<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\ViewNotFoundException;
use Pollora\HexaBlock\Core\Domain\Exceptions\ViewRenderingException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\View\PhpViewRenderer;

function view_fixture(string $name): string
{
    return dirname(__DIR__, 2).'/Fixtures/views/'.$name;
}

it('renders a PHP view with the variables of the context and returns its output', function (): void {
    $html = (new PhpViewRenderer)->render(
        view_fixture('greeting.php'),
        new ViewContext(['name' => 'Ada'], 'inner', null, true, ['who' => 'editor']),
    );

    expect(trim($html))->toBe('<p class="is-preview">Hello Ada, inner (editor)</p>');
});

it('prints nothing itself', function (): void {
    ob_start();
    (new PhpViewRenderer)->render(view_fixture('greeting.php'), new ViewContext(['name' => 'Ada'], context: ['who' => 'x']));

    expect(ob_get_clean())->toBe('');
});

it('gives the view the context variables and its path only: no $this, no variable of the renderer or of the caller', function (): void {
    $secret = 'a local of the caller';

    $output = (new PhpViewRenderer)->render(view_fixture('scope.php'), new ViewContext(context: ['posts' => []]));

    expect(json_decode($output, true))->toBe([
        'variables' => ['__path', 'posts', 'attributes', 'content', 'block', 'isPreview'],
        'this' => false,
    ])->and($secret)->toBe('a local of the caller');
});

it('does not let a variable set by the view outlive it', function (): void {
    $renderer = new PhpViewRenderer;

    $renderer->render(view_fixture('scope.php'), new ViewContext);
    $second = json_decode($renderer->render(view_fixture('scope.php'), new ViewContext), true);

    expect($second['variables'])->not->toContain('leaked');
});

it('discards every buffer the view opened when it throws, and says which view failed', function (): void {
    $level = ob_get_level();

    try {
        (new PhpViewRenderer)->render(view_fixture('throws.php'), new ViewContext);
        $this->fail('The view should have thrown.');
    } catch (ViewRenderingException $error) {
        expect($error->getMessage())->toContain('throws.php')->toContain('The view broke.')
            ->and($error->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }

    expect(ob_get_level())->toBe($level);
});

it('prints nothing of a view that throws', function (): void {
    ob_start();

    try {
        (new PhpViewRenderer)->render(view_fixture('throws.php'), new ViewContext);
    } catch (ViewRenderingException) {
    }

    expect(ob_get_clean())->toBe('');
});

it('keeps the output of a buffer the view left open, and restores the buffer level', function (): void {
    $level = ob_get_level();

    $output = (new PhpViewRenderer)->render(view_fixture('unclosed-buffer.php'), new ViewContext);

    expect($output)->toBe('outer inner')->and(ob_get_level())->toBe($level);
});

it('fails clearly when the view does not exist', function (): void {
    expect(fn (): string => (new PhpViewRenderer)->render(view_fixture('missing.php'), new ViewContext))
        ->toThrow(ViewNotFoundException::class, 'missing.php');
});

it('never takes the caller\'s buffer when the view closes more buffers than it opened', function (): void {
    ob_start();
    ob_start();
    echo 'caller output';
    $level = ob_get_level();

    $output = (new PhpViewRenderer)->render(view_fixture('closes-buffer.php'), new ViewContext);

    $levelAfter = ob_get_level();
    $caller = ob_get_clean();
    ob_end_clean();

    expect($output)->toBe('')->and($levelAfter)->toBe($level)->and($caller)->toBe('caller output');
});
