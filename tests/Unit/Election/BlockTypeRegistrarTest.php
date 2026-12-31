<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Infrastructure\Blocks\BlockTypeRegistrar;

require_once __DIR__.'/ElectionDoubles.php';

/**
 * Writes a block (a directory holding a block.json named $name) under the temporary directory of the test.
 */
function make_block(string $directory, string $name): string
{
    if (! is_dir($directory)) {
        mkdir($directory, 0o777, true);
    }

    file_put_contents($directory.'/block.json', json_encode(['apiVersion' => 3, 'name' => $name]));

    return $directory;
}

beforeEach(function (): void {
    $this->registered = wire_election_hooks();
    $this->messages = recording_messages();
    $this->registrar = new BlockTypeRegistrar($this->messages);
    $this->root = sys_get_temp_dir().'/hexablock-registrar-'.getmypid().'-'.bin2hex(random_bytes(4));
    mkdir($this->root);
});

afterEach(function (): void {
    exec('rm -rf '.escapeshellarg($this->root));
});

it('registers a block given as its directory, a folder of blocks, or its block.json', function (): void {
    make_block("{$this->root}/single", 'acme/single');
    make_block("{$this->root}/folder/b-second", 'acme/second');
    make_block("{$this->root}/folder/a-first", 'acme/first');
    mkdir("{$this->root}/folder/not-a-block");
    make_block("{$this->root}/file", 'acme/file');

    $this->registrar->register(["{$this->root}/single", "{$this->root}/folder/", "{$this->root}/file/block.json"]);

    expect(registered_blocks())->toBe(['acme/single', 'acme/first', 'acme/second', 'acme/file'])
        ->and($this->registered->getArrayCopy())->toBe([
            "{$this->root}/single/block.json",
            "{$this->root}/folder/a-first/block.json",
            "{$this->root}/folder/b-second/block.json",
            "{$this->root}/file/block.json",
        ])
        ->and($this->messages->messages)->toBe([]);
});

it('accepts a file whose name ends in block.json, as register_block_type() does', function (): void {
    mkdir("{$this->root}/named");
    file_put_contents("{$this->root}/named/card.block.json", json_encode(['name' => 'acme/card']));

    $this->registrar->register(["{$this->root}/named/card.block.json"]);

    expect(registered_blocks())->toBe(['acme/card']);
});

it('searches a folder of blocks one level down only', function (): void {
    make_block("{$this->root}/folder/group/deep", 'acme/deep');

    $this->registrar->register(["{$this->root}/folder"]);

    expect(registered_blocks())->toBe([])
        ->and($this->messages->messages[0][1])->toContain('holds no block.json, nor any sub-directory that holds one');
});

it('reads a path whose name holds the characters of a glob pattern', function (string $directory): void {
    make_block("{$this->root}/{$directory}/card", 'acme/card');

    $this->registrar->register(["{$this->root}/{$directory}"]);

    expect(registered_blocks())->toBe(['acme/card']);
})->with(['brackets [1]', 'a star *', 'a question mark ?', 'braces {a,b}']);

it('ignores a path that is relative, missing, or a file other than a block.json, and says so', function (): void {
    make_block("{$this->root}/real", 'acme/real');
    file_put_contents("{$this->root}/notes.txt", 'not a block');

    $this->registrar->register(['blocks', './blocks', "{$this->root}/missing", "{$this->root}/notes.txt", "{$this->root}/real"]);

    expect(registered_blocks())->toBe(['acme/real'])
        ->and(array_column($this->messages->messages, 1))->toBe([
            'The block directory "blocks" given to hexablock-core is not an absolute path: it is ignored. Build it from __DIR__.',
            'The block directory "./blocks" given to hexablock-core is not an absolute path: it is ignored. Build it from __DIR__.',
            "The block directory \"{$this->root}/missing\" given to hexablock-core does not exist: it is ignored.",
            "The path \"{$this->root}/notes.txt\" given to hexablock-core is a file but not a block.json: it is ignored.",
        ]);
});

it('takes a Windows path as absolute', function (): void {
    $this->registrar->register(['C:\\sites\\blocks', 'C:/sites/blocks']);

    expect($this->messages->messages[0][1])->toContain('does not exist')
        ->and($this->messages->messages[1][1])->toContain('does not exist');
});

it('ignores a block.json without a name, or that is not JSON, and says so', function (): void {
    mkdir("{$this->root}/nameless");
    file_put_contents("{$this->root}/nameless/block.json", '{"title": "No name"}');
    mkdir("{$this->root}/broken");
    file_put_contents("{$this->root}/broken/block.json", '{not json');

    $this->registrar->register(["{$this->root}/nameless", "{$this->root}/broken"]);

    expect(registered_blocks())->toBe([])
        ->and($this->messages->messages)->toHaveCount(2)
        ->and($this->messages->messages[0][1])->toBe("The file {$this->root}/nameless/block.json is not a block.json with a \"name\": its block is not registered.");
});

it('registers a block name once: the first path given wins, and the other is reported', function (): void {
    make_block("{$this->root}/plugin/blocks/card", 'acme/card');
    make_block("{$this->root}/theme/blocks/card", 'acme/card');
    make_block("{$this->root}/theme/blocks/banner", 'acme/banner');

    $this->registrar->register(["{$this->root}/plugin/blocks", "{$this->root}/theme/blocks"]);

    expect($this->registered->getArrayCopy())->toBe(["{$this->root}/plugin/blocks/card/block.json", "{$this->root}/theme/blocks/banner/block.json"])
        ->and($this->messages->messages)->toBe([[
            'warning',
            "Two blocks of hexablock-core are named acme/card: {$this->root}/plugin/blocks/card/block.json is registered, {$this->root}/theme/blocks/card/block.json is ignored.",
        ]]);
});

it('registers once, and silently, a block reached twice, through a symbolic link too', function (): void {
    make_block("{$this->root}/plugin/blocks/card", 'acme/card');
    symlink("{$this->root}/plugin", "{$this->root}/linked-plugin");

    $this->registrar->register(["{$this->root}/plugin/blocks", "{$this->root}/linked-plugin/blocks/card", "{$this->root}/plugin/blocks/card/block.json"]);

    expect($this->registered->getArrayCopy())->toBe(["{$this->root}/plugin/blocks/card/block.json"])
        ->and($this->messages->messages)->toBe([]);
});

it('leaves a block name another plugin already registered to it, and says so', function (): void {
    make_block("{$this->root}/card", 'acme/card');
    WP_Block_Type_Registry::get_instance()->registered['acme/card'] = '/another/plugin';

    $this->registrar->register(["{$this->root}/card"]);

    expect($this->registered->getArrayCopy())->toBe([])
        ->and($this->messages->messages[0][1])->toBe("The block acme/card of hexablock-core ({$this->root}/card/block.json) is not registered: another plugin or theme already registered a block of that name.");
});
