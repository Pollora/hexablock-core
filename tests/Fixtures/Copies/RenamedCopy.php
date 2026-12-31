<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Tests\Fixtures\Copies;

use FilesystemIterator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A copy of hexablock-core as a plugin's build ships it (hexablock#8): the src/ of this repository, copied into a
 * directory of its own, every class moved under a prefixed namespace (as Strauss or PHP-Scoper do) and given another
 * version. Two of them load side by side without a class conflict, so the election can be tested between real copies.
 */
final class RenamedCopy
{
    private const string NAMESPACE = 'Pollora\\HexaBlock\\Core\\';

    /** @var array<string, string> the version built for each prefix in this process */
    private static array $built = [];

    private function __construct(
        public readonly string $prefix,
        public readonly string $version,
        public readonly string $path,
    ) {}

    /**
     * Builds the copy (once per process for a prefix) and autoloads its classes.
     *
     * A prefix names the classes of the copy, and PHP cannot load two classes of one name: asking for another version
     * under a prefix already built in this process fails, instead of handing back the first version.
     */
    public static function make(string $prefix, string $version): self
    {
        if (isset(self::$built[$prefix])) {
            if (self::$built[$prefix] !== $version) {
                throw new LogicException(sprintf('The copy %s is already built with the version %s in this process: use another prefix for the version %s.', $prefix, self::$built[$prefix], $version));
            }

            return new self($prefix, $version, self::directory($prefix));
        }

        $copy = new self($prefix, $version, self::directory($prefix));
        $copy->build();
        self::$built[$prefix] = $version;
        register_shutdown_function(static fn () => exec('rm -rf '.escapeshellarg($copy->path)));

        spl_autoload_register(static function (string $class) use ($copy): void {
            $namespace = $copy->namespace();

            if (str_starts_with($class, $namespace)) {
                $file = $copy->path.'/src/'.str_replace('\\', '/', substr($class, strlen($namespace))).'.php';

                if (is_file($file)) {
                    require $file;
                }
            }
        });

        return $copy;
    }

    private static function directory(string $prefix): string
    {
        return sys_get_temp_dir().'/hexablock-copies/'.getmypid().'/'.$prefix;
    }

    public function namespace(): string
    {
        return $this->prefix.'\\'.self::NAMESPACE;
    }

    /**
     * The fully qualified name of a class of this copy, given its name in the original package (`HexaBlock`).
     */
    public function class(string $class): string
    {
        return $this->namespace().$class;
    }

    /**
     * What the copy's entry point puts on the hook (HexaBlock::candidate()).
     *
     * @return array<string, mixed>
     */
    public function candidate(string ...$blockDirectories): array
    {
        $candidate = [$this->class('HexaBlock'), 'candidate'];
        assert(is_callable($candidate));

        $entry = $candidate(...$blockDirectories);
        assert(is_array($entry));

        /** @var array<string, mixed> $entry */
        return $entry;
    }

    /**
     * Calls the copy's entry point, HexaBlock::register().
     */
    public function register(string ...$blockDirectories): void
    {
        $register = [$this->class('HexaBlock'), 'register'];
        assert(is_callable($register));

        $register(...$blockDirectories);
    }

    private function build(): void
    {
        $source = dirname(__DIR__, 3).'/src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);
            $target = $this->path.'/src/'.substr($file->getPathname(), strlen($source) + 1);
            $code = (string) file_get_contents($file->getPathname());

            // only the namespace and use statements are renamed: src/ imports every class it uses, and names no class
            // by its fully qualified name in code (checked below), so nothing else needs to change
            if (preg_match('/^(?!namespace |use |\s*\*|\s*\/\/).*\\\\?Pollora\\\\HexaBlock\\\\Core\\\\/m', $code, $line) === 1) {
                throw new LogicException(sprintf('%s names a class by its fully qualified name (%s): RenamedCopy does not rename it, import the class instead.', $file->getPathname(), trim($line[0])));
            }

            $code = preg_replace('/^(namespace|use) Pollora\\\\HexaBlock\\\\Core/m', '$1 '.addslashes($this->prefix).'\\\\Pollora\\\\HexaBlock\\\\Core', $code) ?? $code;
            $code = str_replace("const string VERSION = '", "const string VERSION = '{$this->version}'; // was '", $code);

            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }

            file_put_contents($target, $code);
        }
    }
}
