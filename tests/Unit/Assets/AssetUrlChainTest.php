<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Assets\AssetUrlChain;
use Pollora\HexaBlock\Core\Domain\Assets\AssetUrl;
use Pollora\HexaBlock\Core\Domain\Contracts\AssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\FlushableAssetUrls;
use Pollora\HexaBlock\Core\Domain\Contracts\Hooks;
use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidOverrideFilterResultException;

/**
 * A source that serves the given paths only.
 *
 * @param  array<string, AssetUrl>  $urls
 */
function asset_source(array $urls): AssetUrls
{
    return new readonly class($urls) implements AssetUrls
    {
        /** @param array<string, AssetUrl> $urls */
        public function __construct(private array $urls) {}

        public function url(string $path): ?AssetUrl
        {
            return $this->urls[$path] ?? null;
        }
    };
}

/**
 * @param  list<AssetUrls>  $sources
 */
function asset_url_chain(array $sources, ?Closure $filter = null, ?array &$arguments = null): AssetUrlChain
{
    $hooks = new class($filter, $arguments) implements Hooks
    {
        /** @param list<mixed>|null $arguments */
        public function __construct(private ?Closure $filter, public ?array &$arguments) {}

        public function filter(string $name, mixed $value, mixed ...$arguments): mixed
        {
            $this->arguments = [$name, $value, ...$arguments];

            return $this->filter instanceof Closure ? ($this->filter)($value) : $value;
        }
    };

    return new AssetUrlChain($sources, $hooks);
}

it('takes the URL of the first source that serves the file', function (): void {
    $vite = new AssetUrl('http://localhost:5173/card/style.css', scripts: ['wp-dom-ready']);
    $chain = asset_url_chain([
        asset_source(['/theme/card/style.css' => $vite]),
        asset_source(['/theme/card/style.css' => new AssetUrl('https://example.test/card/style.css')]),
    ], arguments: $arguments);

    expect($chain->url('/theme/card/style.css', 'hexablock/card'))->toBe($vite)
        ->and($arguments)->toBe(['pollora/hexablock/asset_url', 'http://localhost:5173/card/style.css', '/theme/card/style.css', 'hexablock/card']);
});

it('falls back to the next source', function (): void {
    $plain = new AssetUrl('https://example.test/card/style.css', '123', '/theme/card/style.css');

    expect(asset_url_chain([asset_source([]), asset_source(['/theme/card/style.css' => $plain])])->url('/theme/card/style.css', 'hexablock/card'))->toBe($plain);
});

it('has no URL for a file no source serves', function (): void {
    expect(asset_url_chain([asset_source([])])->url('/elsewhere/style.css', 'hexablock/card'))->toBeNull();
});

it('lets a callback of the filter move the URL, and keeps the version, path, scripts and stylesheets of the file', function (): void {
    $found = new AssetUrl('https://example.test/view.js', '1', '/theme/card/view.js', ['wp-i18n'], ['https://example.test/view.css']);
    $chain = asset_url_chain([asset_source(['/theme/card/view.js' => $found])], fn (?string $url): string => 'https://cdn.test/view.js');

    expect($chain->url('/theme/card/view.js', 'hexablock/card'))->toEqual(new AssetUrl('https://cdn.test/view.js', '1', '/theme/card/view.js', ['wp-i18n'], ['https://example.test/view.css']));
});

it('lets a callback of the filter give a URL no source found', function (): void {
    expect(asset_url_chain([], fn (?string $url): string => 'https://cdn.test/a.css')->url('/a.css', 'hexablock/card'))->toEqual(new AssetUrl('https://cdn.test/a.css'));
});

it('lets a callback of the filter keep the file of the block', function (mixed $result): void {
    expect(asset_url_chain([asset_source(['/a.css' => new AssetUrl('https://example.test/a.css')])], fn (): mixed => $result)->url('/a.css', 'hexablock/card'))->toBeNull();
})->with([[null], [false], ['']]);

it('rejects a callback of the filter that returns something else than a URL', function (): void {
    asset_url_chain([], fn (): array => [])->url('/a.css', 'hexablock/card');
})->throws(InvalidOverrideFilterResultException::class, 'A callback of "pollora/hexablock/asset_url" returned array for the block "hexablock/card"');

it('flushes the sources that keep what they read from the site, and only those', function (): void {
    $flushable = new class implements FlushableAssetUrls
    {
        public int $flushes = 0;

        public function url(string $path): ?AssetUrl
        {
            return null;
        }

        public function flush(): void
        {
            $this->flushes++;
        }
    };

    asset_url_chain([asset_source([]), $flushable])->flush();

    expect($flushable->flushes)->toBe(1);
});
