<?php

declare(strict_types=1);

/*
 * Doubles and helpers of the editor tests, required by each test file that uses them (not a test file itself).
 */

use Brain\Monkey\Functions;
use Pollora\HexaBlock\Core\Application\Editor\BlockRenderer;
use Pollora\HexaBlock\Core\Application\Override\InMemoryOverrideCache;
use Pollora\HexaBlock\Core\Application\Override\OverrideResolver;
use Pollora\HexaBlock\Core\Application\View\ViewRendererRegistry;
use Pollora\HexaBlock\Core\Domain\Contracts\EditorPreview;
use Pollora\HexaBlock\Core\Domain\Contracts\ErrorReporter;
use Pollora\HexaBlock\Core\Domain\Contracts\Files;
use Pollora\HexaBlock\Core\Domain\Contracts\ThemeDirectories;
use Pollora\HexaBlock\Core\Domain\Contracts\ViewRenderer;
use Pollora\HexaBlock\Core\Domain\Override\OverridableBlock;
use Pollora\HexaBlock\Core\Infrastructure\Filesystem\LocalFiles;
use Pollora\HexaBlock\Core\Infrastructure\View\PhpViewRenderer;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\WordPressHooks;

/**
 * The editor's preview of one block, by name, or of none.
 */
final class FakeEditorPreview implements EditorPreview
{
    /** @var list<string> */
    public array $failures = [];

    public function __construct(private readonly ?string $previewed = null) {}

    public function isPreviewing(string $blockName): bool
    {
        return $blockName === $this->previewed;
    }

    public function fail(string $message): void
    {
        $this->failures[] = $message;
    }
}

final class RecordingErrorReporter implements ErrorReporter
{
    /** @var list<array{error: Throwable, context: array<string, string>}> */
    public array $reports = [];

    public function report(Throwable $error, array $context = []): void
    {
        $this->reports[] = ['error' => $error, 'context' => $context];
    }
}

function editorFixtures(): string
{
    return dirname(__DIR__, 2).'/Fixtures/editor';
}

function editorBlock(string $name): OverridableBlock
{
    return new OverridableBlock('acme/'.$name, editorFixtures().'/acme-'.$name);
}

function namedBlock(string $name): object
{
    $block = new stdClass;
    $block->name = $name;

    return $block;
}

/**
 * The override chain of a site whose active theme is at `$theme` (none by default), with plain PHP views unless an
 * engine is given.
 */
function editorResolver(string $theme = '', ?ViewRenderer $engine = null, ?Files $files = null): OverrideResolver
{
    $themes = new readonly class($theme) implements ThemeDirectories
    {
        public function __construct(private string $theme) {}

        public function stylesheet(): string
        {
            return $this->theme;
        }

        public function template(): string
        {
            return $this->theme;
        }
    };

    return new OverrideResolver($themes, $files ?? new LocalFiles, new WordPressHooks, new ViewRendererRegistry(['php' => $engine ?? new PhpViewRenderer]), new InMemoryOverrideCache);
}

function blockRenderer(?string $previewed = null, ?ViewRenderer $engine = null, ?ErrorReporter $errors = null, bool $isDebug = false, string $theme = ''): BlockRenderer
{
    $engine ??= new PhpViewRenderer;

    return new BlockRenderer($engine, editorResolver($theme, $engine), new FakeEditorPreview($previewed), $errors ?? new RecordingErrorReporter, $isDebug);
}

/**
 * The WordPress functions the default override chain calls: the themes (none by default) and the object cache.
 */
function stubThemesAndCache(string $theme = ''): void
{
    Functions\when('get_stylesheet_directory')->justReturn($theme);
    Functions\when('get_template_directory')->justReturn($theme);
    Functions\when('wp_cache_get')->justReturn(false);
    Functions\when('wp_cache_set')->justReturn(true);
    Functions\when('wp_cache_get_last_changed')->justReturn('1');
}

/**
 * The local filesystem, which counts the lookups.
 */
final class CountingFiles implements Files
{
    public int $lookups = 0;

    public function exists(string $path): bool
    {
        $this->lookups++;

        return is_file($path);
    }
}

/**
 * A preview without its token (the leading comment and the marker's attribute), which changes on every render.
 */
function withoutToken(string $html): string
{
    return (string) preg_replace(['/^<!--hexablock-slot:[a-f0-9]{32}-->/', '/ data-hexablock-token="[a-f0-9]{32}"/'], '', $html);
}
