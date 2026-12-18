<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\HexaBlock;

/**
 * The release tags reachable from HEAD, newest first.
 *
 * In CI the repository is checked out shallow and without its tags: this then returns nothing, and the two tests that
 * compare VERSION with the tags check nothing. They guard a developer's clone only (a tag 0.3.0 with a constant still
 * at 0.2.0 fails there). The guard of a release itself would be a job run on the push of a tag.
 *
 * @return list<string>
 */
function release_tags(string $options = ''): array
{
    exec('git -C '.escapeshellarg(dirname(__DIR__, 2))." tag --merged HEAD {$options} 2>/dev/null", $tags);

    $versions = array_map(static fn (string $tag): string => ltrim(trim($tag), 'v'), $tags);
    $versions = array_values(array_filter($versions, static fn (string $tag): bool => preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)(?:\.?\d+)*)?\z/', $tag) === 1));
    usort($versions, static fn (string $a, string $b): int => version_compare($b, $a));

    return $versions;
}

it('states its version in the form the election accepts', function (): void {
    expect(HexaBlock::VERSION)->toMatch('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-(?:alpha|beta|rc)(?:\.?\d+)*)?\z/');
});

it('is never older than the latest release tag, in a clone that has the tags (local check only)', function (): void {
    expect(version_compare(HexaBlock::VERSION, release_tags()[0] ?? '0.0.0', '>='))->toBeTrue();
});

it('says the version of the release when HEAD is tagged, in a clone that has the tags (local check only)', function (): void {
    $tag = release_tags('--points-at HEAD')[0] ?? HexaBlock::VERSION;

    expect(HexaBlock::VERSION)->toBe($tag);
});

it('enlists this copy with its version, its directory, the project block directories and a boot Closure', function (): void {
    $entry = HexaBlock::candidate('/theme/blocks', '/theme/more-blocks');

    expect($entry['version'])->toBe(HexaBlock::VERSION)
        ->and($entry['path'])->toBe(dirname(__DIR__, 2))
        ->and($entry['block_directories'])->toBe(['/theme/blocks', '/theme/more-blocks'])
        ->and($entry['boot'])->toBeInstanceOf(Closure::class);
});

it('starts nothing when Composer loads the package', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    // a PHP process with recording WordPress hook functions loads every class of src/ and calls nothing else
    $script = <<<'PHP'
        <?php
        $calls = [];
        function add_action(...$arguments) { $GLOBALS['calls'][] = 'add_action'; }
        function add_filter(...$arguments) { $GLOBALS['calls'][] = 'add_filter'; }
        function do_action(...$arguments) { $GLOBALS['calls'][] = 'do_action'; }
        function apply_filters(...$arguments) { $GLOBALS['calls'][] = 'apply_filters'; }
        function register_block_type(...$arguments) { $GLOBALS['calls'][] = 'register_block_type'; }
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Pollora\\HexaBlock\\Core\\';
            if (str_starts_with($class, $prefix)) {
                require $_SERVER['argv'][1].'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            }
        });
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($_SERVER['argv'][1], FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $class = 'Pollora\\HexaBlock\\Core\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($_SERVER['argv'][1]) + 1, -4));
            class_exists($class) || interface_exists($class) || enum_exists($class);
        }
        echo json_encode($GLOBALS['calls']);
        PHP;
    $file = tempnam(sys_get_temp_dir(), 'hexablock-autoload');
    file_put_contents($file, $script);
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' '.escapeshellarg(dirname(__DIR__, 2).'/src').' 2>&1', $output, $status);
    unlink($file);

    expect($composer['autoload'])->toBe(['psr-4' => ['Pollora\\HexaBlock\\Core\\' => 'src/']])
        ->and($status)->toBe(0)
        ->and(implode("\n", $output))->toBe('[]');
});
