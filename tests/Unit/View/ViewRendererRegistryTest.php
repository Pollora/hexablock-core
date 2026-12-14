<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnsupportedViewEngineException;
use Pollora\HexaBlock\Core\Domain\View\ViewContext;
use Pollora\HexaBlock\Core\Infrastructure\View\ViewRendererRegistryFactory;

function engine_named(string $name): ViewRenderer
{
    return new class($name) implements ViewRenderer
    {
        public function __construct(private readonly string $name) {}

        public function render(string $path, ViewContext $context): string
        {
            return $this->name.':'.basename($path);
        }
    };
}

it('renders plain PHP views out of the box', function (): void {
    $registry = ViewRendererRegistryFactory::create();

    $html = $registry->render(
        dirname(__DIR__, 2).'/Fixtures/views/greeting.php',
        new ViewContext(['name' => 'Ada'], 'inner', context: ['who' => 'visitor']),
    );

    expect(trim($html))->toBe('<p class="is-front">Hello Ada, inner (visitor)</p>')
        ->and($registry->extensions())->toBe(['php']);
});

it('lets an engine the package does not know be registered from outside, such as Blade', function (): void {
    // A stand-in for a Blade adapter shipped by Pollora or Sage/Acorn: the package only sees the ViewRenderer port.
    $blade = new class implements ViewRenderer
    {
        public function render(string $path, ViewContext $context): string
        {
            $title = $context->attributes['title'];

            return str_replace("{{ \$attributes['title'] }}", is_string($title) ? $title : '', (string) file_get_contents($path));
        }
    };

    $registry = ViewRendererRegistryFactory::create()->register('blade.php', $blade);

    expect(trim($registry->render(dirname(__DIR__, 2).'/Fixtures/views/card.blade.php', new ViewContext(['title' => 'Hello']))))
        ->toBe('Hello')
        ->and($registry->extensions())->toBe(['blade.php', 'php']);
});

it('picks the engine by the longest matching extension', function (string $file, string $engine): void {
    $registry = new ViewRendererRegistry([
        'php' => engine_named('php'),
        'blade.php' => engine_named('blade'),
        'twig' => engine_named('twig'),
    ]);

    expect($registry->render('/theme/hexablock/card/'.$file, new ViewContext))->toBe($engine.':'.$file);
})->with([
    ['render.php', 'php'],
    ['render.blade.php', 'blade'],
    ['RENDER.BLADE.PHP', 'blade'],
    ['render.twig', 'twig'],
    ['render.notblade.php', 'php'],
]);

it('matches the file name, not a directory or a bare extension', function (string $path): void {
    $registry = new ViewRendererRegistry(['php' => engine_named('php')]);

    expect($registry->supports($path))->toBeFalse();
})->with([
    '/views.php/render.html',
    '/views/.php',
    '/views/render.phps',
]);

it('accepts an extension with its leading dot, in any case', function (): void {
    $registry = (new ViewRendererRegistry)->register('.Blade.PHP', engine_named('blade'));

    expect($registry->extensions())->toBe(['blade.php']);
});

it('replaces the engine already registered for an extension', function (): void {
    $registry = new ViewRendererRegistry(['php' => engine_named('first')]);
    $registry->register('php', engine_named('second'));

    expect($registry->render('render.php', new ViewContext))->toBe('second:render.php');
});

it('keeps an extension made of digits as a string', function (): void {
    $registry = (new ViewRendererRegistry)->register('2', engine_named('two'));

    expect($registry->extensions())->toBe(['2'])
        ->and($registry->render('render.2', new ViewContext))->toBe('two:render.2');
});

it('says which extensions it knows when no engine renders a view', function (): void {
    expect(fn (): string => ViewRendererRegistryFactory::create()->render('render.twig', new ViewContext))
        ->toThrow(UnsupportedViewEngineException::class, 'Registered extensions: .php');
});

it('refuses a malformed extension', function (string $extension): void {
    expect(fn (): ViewRendererRegistry => (new ViewRendererRegistry)->register($extension, engine_named('x')))
        ->toThrow(UnsupportedViewEngineException::class);
})->with(['', '.', 'blade..php', 'php/', 'blade php']);
