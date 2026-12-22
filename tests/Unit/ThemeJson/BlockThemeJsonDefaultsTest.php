<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Application\ThemeJson\BlockThemeJsonDefaults;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\JsonFiles;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeJsonSchema;
use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableJsonFileException;

/**
 * A filesystem in memory: each path holds its decoded JSON, or an exception to throw. The reads are counted.
 */
final class InMemoryJsonFiles implements Files, JsonFiles
{
    /** @var array<string, int> */
    public array $reads = [];

    /**
     * @param  array<string, mixed>  $files
     */
    public function __construct(public array $files = []) {}

    public function exists(string $path): bool
    {
        return array_key_exists($path, $this->files);
    }

    public function decode(string $path): mixed
    {
        $this->reads[$path] = ($this->reads[$path] ?? 0) + 1;
        $content = $this->files[$path] ?? throw UnreadableJsonFileException::unreadable($path);

        if ($content instanceof Throwable) {
            throw $content;
        }

        return $content;
    }
}

function theme_json_defaults(InMemoryJsonFiles $files): BlockThemeJsonDefaults
{
    return new BlockThemeJsonDefaults($files, $files);
}

it('files the settings and styles of each block under its name', function (): void {
    $files = new InMemoryJsonFiles([
        '/blocks/card/theme.json' => ['version' => 3, 'settings' => ['color' => ['text' => false]], 'styles' => ['spacing' => ['padding' => '1rem']]],
        '/blocks/hero/theme.json' => ['version' => 3, 'styles' => ['color' => ['background' => '#000']]],
    ]);
    $defaults = theme_json_defaults($files);

    $defaults->add('hexablock/card', '/blocks/card/block.json');
    $defaults->add('hexablock/hero', '/blocks/hero/block.json');

    expect($defaults->themeJson())->toBe([[
        'version' => 3,
        'settings' => ['blocks' => ['hexablock/card' => ['color' => ['text' => false]]]],
        'styles' => ['blocks' => [
            'hexablock/card' => ['spacing' => ['padding' => '1rem']],
            'hexablock/hero' => ['color' => ['background' => '#000']],
        ]],
    ]]);
});

it('leaves a block without a theme.json untouched', function (): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles);

    expect($defaults->add('hexablock/card', '/blocks/card/block.json'))->toBeFalse()
        ->and($defaults->blocks())->toBe([])
        ->and($defaults->themeJson())->toBe([]);
});

it('gives one document per schema version, oldest first, since WordPress migrates a document as a whole', function (): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles([
        '/a/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#333']]],
        '/b/theme.json' => ['version' => 2, 'styles' => ['color' => ['text' => '#222']]],
    ]));

    $defaults->add('acme/a', '/a/block.json');
    $defaults->add('acme/b', '/b/block.json');

    expect($defaults->themeJson())->toBe([
        ['version' => 2, 'styles' => ['blocks' => ['acme/b' => ['color' => ['text' => '#222']]]]],
        ['version' => 3, 'styles' => ['blocks' => ['acme/a' => ['color' => ['text' => '#333']]]]],
    ]);
});

it('reads each file once, however often WordPress builds its data again', function (): void {
    $files = new InMemoryJsonFiles([
        '/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#000']]],
        '/late/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#fff']]],
    ]);
    $defaults = theme_json_defaults($files);
    $defaults->add('hexablock/card', '/card/block.json');
    $defaults->themeJson();

    $defaults->add('hexablock/card', '/card/block.json');
    $defaults->add('hexablock/late', '/late/block.json');
    $documents = $defaults->themeJson();

    expect($files->reads)->toBe(['/card/theme.json' => 1, '/late/theme.json' => 1])
        ->and(array_keys($documents[0]['styles']['blocks']))->toBe(['hexablock/card', 'hexablock/late']);
});

it('takes the file of the directory a block registers again from', function (): void {
    $files = new InMemoryJsonFiles([
        '/plugin/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#111']]],
        '/project/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#222']]],
    ]);
    $defaults = theme_json_defaults($files);
    $defaults->add('hexablock/card', '/plugin/card/block.json');
    $defaults->themeJson();

    $defaults->add('hexablock/card', '/project/card/block.json');

    expect($defaults->themeJson()[0]['styles']['blocks']['hexablock/card'])->toBe(['color' => ['text' => '#222']]);
});

it('forgets a block that registers again from a directory without a theme.json', function (): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles([
        '/plugin/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#111']]],
    ]));
    $defaults->add('hexablock/card', '/plugin/card/block.json');

    $defaults->add('hexablock/card', '/project/card/block.json');

    expect($defaults->themeJson())->toBe([]);
});

it('leaves out a file it cannot use, keeps the others, and reports it once', function (mixed $content, string $reason): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles([
        '/broken/theme.json' => $content,
        '/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#000']]],
    ]));
    $defaults->add('hexablock/broken', '/broken/block.json');
    $defaults->add('hexablock/card', '/card/block.json');

    $documents = $defaults->themeJson();
    $warnings = $defaults->pullWarnings();
    $defaults->themeJson();

    expect(array_keys($documents[0]['styles']['blocks']))->toBe(['hexablock/card'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain($reason)->toContain('"hexablock/broken"')->toContain('/broken/theme.json')
        ->and($defaults->pullWarnings())->toBe([]);
})->with([
    'malformed JSON' => [UnreadableJsonFileException::malformed('/broken/theme.json', new JsonException('Syntax error')), 'not valid JSON'],
    'no version' => [['styles' => ['color' => ['text' => '#000']]], '"version"'],
    'styles not an object' => [['version' => 3, 'styles' => 'red'], 'The "styles"'],
]);

it('warns about the keys of a block file that are not settings or styles', function (): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles([
        '/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#000']], 'templateParts' => []],
    ]));
    $defaults->add('hexablock/card', '/card/block.json');

    $documents = $defaults->themeJson();

    expect($documents[0])->not->toHaveKey('templateParts')
        ->and($defaults->pullWarnings())->toBe(['The theme.json of the block "hexablock/card" (/card/theme.json) may only hold "settings" and "styles"; "templateParts" ignored.']);
});

it('leaves the presets of a block out of the defaults and warns once', function (): void {
    $defaults = theme_json_defaults(new InMemoryJsonFiles([
        '/card/theme.json' => [
            'version' => 3,
            'settings' => ['color' => ['palette' => [['slug' => 'accent', 'color' => '#00f', 'name' => 'Accent']]]],
            'styles' => ['color' => ['text' => '#000']],
        ],
    ]));
    $defaults->add('hexablock/card', '/card/block.json');

    expect($defaults->themeJson())->toBe([['version' => 3, 'styles' => ['blocks' => ['hexablock/card' => ['color' => ['text' => '#000']]]]]])
        ->and($defaults->pullWarnings())->toBe(['The theme.json of the block "hexablock/card" (/card/theme.json) may not define presets, which a theme could not replace; "color.palette" ignored. Use a preset of the theme with a fallback instead, such as var(--wp--preset--color--base, #fff).'])
        ->and($defaults->themeJson())->toHaveCount(1)
        ->and($defaults->pullWarnings())->toBe([]);
});

/**
 * Stands for the schema of WordPress: leaves out the paths it is given, and records what it was asked.
 *
 * @param  list<string>  $leftOut
 */
function theme_json_schema(array $leftOut): ThemeJsonSchema
{
    return new class($leftOut) implements ThemeJsonSchema
    {
        /** @var list<array{string, int, array<string, mixed>, array<string, mixed>}> */
        public array $asked = [];

        /**
         * @param  list<string>  $leftOut
         */
        public function __construct(private readonly array $leftOut) {}

        public function leftOut(string $block, int $version, array $settings, array $styles): array
        {
            $this->asked[] = [$block, $version, $settings, $styles];

            return $this->leftOut;
        }
    };
}

it('reports once what the schema of WordPress leaves out of a block file, and still merges the file as it is', function (): void {
    $files = new InMemoryJsonFiles([
        '/card/theme.json' => ['version' => 2, 'settings' => ['color' => 'red'], 'styles' => ['color' => ['text' => '#000', 'nope' => 'x']]],
    ]);
    $schema = theme_json_schema(['settings.color', 'styles.color.nope']);
    $defaults = new BlockThemeJsonDefaults($files, $files, schema: $schema);
    $defaults->add('hexablock/card', '/card/block.json');

    $documents = $defaults->themeJson();
    $defaults->themeJson();

    expect($documents[0]['settings']['blocks']['hexablock/card'])->toBe(['color' => 'red'])
        ->and($documents[0]['styles']['blocks']['hexablock/card'])->toBe(['color' => ['text' => '#000', 'nope' => 'x']])
        ->and($schema->asked)->toBe([['hexablock/card', 2, ['color' => 'red'], ['color' => ['text' => '#000', 'nope' => 'x']]]])
        ->and($defaults->pullWarnings())->toBe(['WordPress leaves out "settings.color", "styles.color.nope" of the theme.json of the block "hexablock/card" (/card/theme.json): its theme.json schema has no such key there, or expects another kind of value (an object where a string is given, a boolean).']);
});

it('asks the schema nothing about a file it left out, and warns about nothing the schema keeps', function (): void {
    $files = new InMemoryJsonFiles([
        '/broken/theme.json' => ['styles' => []],
        '/card/theme.json' => ['version' => 3, 'styles' => ['color' => ['text' => '#000']]],
    ]);
    $schema = theme_json_schema([]);
    $defaults = new BlockThemeJsonDefaults($files, $files, schema: $schema);
    $defaults->add('hexablock/broken', '/broken/block.json');
    $defaults->add('hexablock/card', '/card/block.json');

    $defaults->themeJson();

    expect(array_column($schema->asked, 0))->toBe(['hexablock/card'])
        ->and($defaults->pullWarnings())->toHaveCount(1); // the missing version only
});
