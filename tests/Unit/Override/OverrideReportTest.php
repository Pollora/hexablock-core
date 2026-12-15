<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\Override\InMemoryOverrideCache;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;

it('lists, per block, which file won each layer and which files it hides', function (): void {
    $hooks = (new FakeHooks)->add('pollora/hexablock/script', fn (?string $path, string $block): ?string => $block === 'hexablock/card' ? '/cdn/card.js' : $path);
    $resolver = new OverrideResolver(
        theme_directories('/child', '/parent'),
        new FakeFiles([...CARD_DEFAULTS, '/child/hexablock/card/render.php', '/parent/hexablock/card/render.php']),
        $hooks,
        renderers(),
        new InMemoryOverrideCache,
    );

    $report = $resolver->report(card(), new OverridableBlock('hexablock/empty', '/blocks/empty'));

    expect($report->toArray())->toBe([
        ['block' => 'hexablock/card', 'layer' => 'view', 'file' => '/child/hexablock/card/render.php', 'source' => 'child-theme', 'shadowed' => ['/parent/hexablock/card/render.php', '/plugins/hexablock/blocks/card/render.php']],
        ['block' => 'hexablock/card', 'layer' => 'style', 'file' => '/plugins/hexablock/blocks/card/style.css', 'source' => 'block', 'shadowed' => []],
        ['block' => 'hexablock/card', 'layer' => 'editor_style', 'file' => '/plugins/hexablock/blocks/card/editor.css', 'source' => 'block', 'shadowed' => []],
        ['block' => 'hexablock/card', 'layer' => 'script', 'file' => '/cdn/card.js', 'source' => 'filter', 'shadowed' => ['/plugins/hexablock/blocks/card/view.js']],
        ['block' => 'hexablock/card', 'layer' => 'metadata', 'file' => '/plugins/hexablock/blocks/card/block.json', 'source' => 'block', 'shadowed' => []],
        ['block' => 'hexablock/empty', 'layer' => 'view', 'file' => null, 'source' => null, 'shadowed' => []],
        ['block' => 'hexablock/empty', 'layer' => 'style', 'file' => null, 'source' => null, 'shadowed' => []],
        ['block' => 'hexablock/empty', 'layer' => 'editor_style', 'file' => null, 'source' => null, 'shadowed' => []],
        ['block' => 'hexablock/empty', 'layer' => 'script', 'file' => null, 'source' => null, 'shadowed' => []],
        ['block' => 'hexablock/empty', 'layer' => 'metadata', 'file' => null, 'source' => null, 'shadowed' => []],
    ]);
});

it('prints one aligned line per layer', function (): void {
    $resolver = new OverrideResolver(
        theme_directories('/child', '/parent'),
        new FakeFiles(['/child/hexablock/card/render.php', '/plugins/hexablock/blocks/card/render.php']),
        new FakeHooks,
        renderers(),
    );

    expect(explode("\n", $resolver->report(card())->toText()))->toBe([
        'hexablock/card  view          child-theme  /child/hexablock/card/render.php  (hides 1)',
        'hexablock/card  style         -            (none)',
        'hexablock/card  editor_style  -            (none)',
        'hexablock/card  script        -            (none)',
        'hexablock/card  metadata      -            (none)',
    ]);
});
