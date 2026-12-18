<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverridableBlockException;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;

it('drops the hexablock namespace from the override path, and keeps any other', function (string $name, string $path): void {
    expect((new OverridableBlock($name, '/blocks/x'))->overridePath())->toBe($path);
})->with([
    ['hexablock/card', 'card'],
    ['acme/card', 'acme/card'],
    ['hexablock-pro/hero-banner', 'hexablock-pro/hero-banner'],
    'a namespace that starts with a digit, as WordPress allows' => ['10up/card', '10up/card'],
    'a name that starts with a digit' => ['acme/3d-model', 'acme/3d-model'],
]);

it('trims the trailing separator of its directory', function (): void {
    expect((new OverridableBlock('hexablock/card', '/blocks/card/'))->directory)->toBe('/blocks/card');
});

it('refuses a name that is not a block name', function (string $name): void {
    expect(fn (): OverridableBlock => new OverridableBlock($name, '/blocks/x'))->toThrow(InvalidOverridableBlockException::class);
})->with(['card', 'Hexablock/Card', 'hexablock/../card', 'hexablock/card/extra', "hexablock/card\n", '']);

it('refuses an empty directory', function (): void {
    expect(fn (): OverridableBlock => new OverridableBlock('hexablock/card', ' '))->toThrow(InvalidOverridableBlockException::class);
});
