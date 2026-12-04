<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\ExtensionUse\ExtensionUseScanner;

/**
 * composer.json declares every PHP extension the shipped code uses, and nothing else.
 *
 * The Linux runtime is built with exactly the extensions composer.json names, so a use of an
 * undeclared extension passes on a development PHP and fails on an install. This scans the
 * code each package ships, `src`, `bin`, `web`, `deploy` and the `--no-dev` packages, for the
 * functions, classes, constants and stream wrappers of every extension in the symbol map, and
 * holds the result to composer.json's `require` and `suggest`. A guarded optional use counts,
 * and is declared under `suggest`.
 *
 * The map is tests/Fixtures/ExtensionSymbols/linux-upstream.json, which
 * tools/extension-symbols.php writes from upstream's FrankenPHP and its 81 extensions.
 */
final class DeclaredExtensionsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string SYMBOL_MAP = self::ROOT . '/tests/Fixtures/ExtensionSymbols/linux-upstream.json';

    /** Scanned folders, with a floor of files each must yield so a renamed folder cannot empty the scan. */
    private const array SCANNED = [
        'src' => 900,
        'bin' => 10,
        'web' => 1,
        'deploy' => 10,
    ];

    /**
     * Extensions every PHP 8.5 build carries, which composer.json never names.
     *
     * OPcache is part of every PHP 8.5 build. `frankenphp-cli` is the runtime's own module.
     */
    private const array ALWAYS_ON = [
        'core', 'date', 'frankenphp-cli', 'hash', 'json', 'lexbor', 'pcre', 'random', 'reflection',
        'spl', 'standard', 'uri', 'zend opcache',
    ];

    /**
     * Uses inside a shipped package that the app never reaches, by extension and package.
     *
     * php-di reads APCu only in its definition cache, which ContainerBuilder::enableDefinitionCache()
     * turns on and the app never calls. {@see testTheUnreachedVendorUsesStayUnreached()} holds that.
     */
    private const array UNREACHED_VENDOR_USES = [
        'apcu' => 'php-di/php-di',
    ];

    /** @var array<string, list<string>>|null the scan, shared by the tests of one run */
    private static ?array $uses = null;

    public function testEveryExtensionTheShippedCodeUsesIsDeclared(): void
    {
        $declared = $this->declaredExtensions();
        $undeclared = [];
        foreach ($this->usesByExtension() as $extension => $uses) {
            if (in_array($extension, self::ALWAYS_ON, true) || isset($declared[$extension])) {
                continue;
            }
            $package = self::UNREACHED_VENDOR_USES[$extension] ?? null;
            $outside = array_filter(
                $uses,
                static fn(string $use): bool => $package === null || !str_starts_with($use, "vendor/{$package}/"),
            );
            if ($outside !== []) {
                $undeclared[] = $extension . ': ' . implode(', ', array_slice($outside, 0, 5));
            }
        }

        self::assertSame([], $undeclared, "The shipped code uses an extension composer.json does not declare.\n"
            . "Add it to `require`, or to `suggest` when every use is guarded, so the runtime build carries it.\n"
            . implode("\n", $undeclared));
    }

    public function testEveryDeclaredExtensionIsUsed(): void
    {
        $uses = $this->usesByExtension();
        $unused = [];
        foreach ($this->declaredExtensions() as $extension => $package) {
            if (!isset($uses[$extension])) {
                $unused[] = $package;
            }
        }

        self::assertSame([], $unused, "composer.json declares an extension no shipped code uses.\n"
            . 'The runtime build would carry it for nothing. Remove it, or name the use this scan misses.');
    }

    public function testTheSymbolMapKnowsEveryDeclaredExtension(): void
    {
        $map = $this->symbolMap();
        $unknown = array_values(array_filter(
            array_keys($this->declaredExtensions()),
            static fn(string $extension): bool => !isset($map[$extension]),
        ));

        self::assertSame([], $unknown, 'Regenerate the symbol map with tools/extension-symbols.php on a runtime that loads these.');
    }

    public function testTheUnreachedVendorUsesStayUnreached(): void
    {
        $callers = [];
        foreach (['src', 'bin', 'web'] as $folder) {
            foreach ($this->phpFiles(self::ROOT . '/' . $folder) as $path) {
                if (str_contains((string) file_get_contents($path), 'enableDefinitionCache')) {
                    $callers[] = $path;
                }
            }
        }

        self::assertSame([], $callers, "php-di's definition cache reads APCu, which no runtime carries. "
            . 'Declare ext-apcu before turning it on.');
    }

    /** @return array<string, string> extension name as PHP reports it, lowercased, to its composer.json package */
    private function declaredExtensions(): array
    {
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $declared = [];
        foreach (['require', 'suggest'] as $section) {
            foreach (array_keys((array) ($composer[$section] ?? [])) as $package) {
                if (is_string($package) && str_starts_with($package, 'ext-')) {
                    $declared[str_replace('-', ' ', strtolower(substr($package, 4)))] = $package;
                }
            }
        }
        self::assertGreaterThan(10, count($declared), 'composer.json declares fewer extensions than the code is known to use.');
        return $declared;
    }

    /** @return array<string, list<string>> lowercase extension name to `path: symbol` entries */
    private function usesByExtension(): array
    {
        if (self::$uses !== null) {
            return self::$uses;
        }

        $scanner = new ExtensionUseScanner($this->symbolMap());
        $folders = self::SCANNED;
        foreach ($this->shippedPackages() as $package) {
            $folders['vendor/' . $package] = 1;
        }

        $uses = [];
        foreach ($folders as $folder => $floor) {
            $files = $this->phpFiles(self::ROOT . '/' . $folder);
            self::assertGreaterThanOrEqual($floor, count($files), "{$folder} yielded too few PHP files to trust the scan.");
            foreach ($files as $path) {
                $relative = $folder . '/' . substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', self::ROOT . '/' . $folder)) + 1);
                foreach ($scanner->scan((string) file_get_contents($path)) as $extension => $symbols) {
                    foreach ($symbols as $symbol) {
                        $uses[$extension][] = "{$relative}: {$symbol}";
                    }
                }
            }
        }
        ksort($uses);
        self::$uses = $uses;
        return $uses;
    }

    /** @return list<string> the packages composer.lock installs without --dev */
    private function shippedPackages(): array
    {
        $lock = json_decode((string) file_get_contents(self::ROOT . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        self::assertIsArray($lock['packages'] ?? null);
        $names = [];
        foreach ($lock['packages'] as $package) {
            self::assertIsArray($package);
            self::assertIsString($package['name'] ?? null);
            $names[] = $package['name'];
        }
        self::assertNotSame([], $names);
        return $names;
    }

    /** @return array<string, array{name: string, functions: list<string>, classes: list<string>, constants: list<string>}> */
    private function symbolMap(): array
    {
        $document = json_decode((string) file_get_contents(self::SYMBOL_MAP), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['extensions'] ?? null);
        self::assertGreaterThan(50, count($document['extensions']), 'The symbol map lists too few extensions to stand for a full runtime.');
        $map = [];
        foreach ($document['extensions'] as $key => $extension) {
            self::assertIsString($key);
            self::assertIsArray($extension);
            self::assertIsString($extension['name'] ?? null);
            $map[$key] = [
                'name' => $extension['name'],
                'functions' => self::names($extension, 'functions'),
                'classes' => self::names($extension, 'classes'),
                'constants' => self::names($extension, 'constants'),
            ];
        }
        return $map;
    }

    /**
     * @param array<array-key, mixed> $extension
     * @return list<string>
     */
    private static function names(array $extension, string $kind): array
    {
        self::assertIsArray($extension[$kind] ?? null, "The symbol map has no {$kind} list.");
        $names = [];
        foreach ($extension[$kind] as $name) {
            self::assertIsString($name);
            $names[] = $name;
        }
        return $names;
    }

    /** @return list<string> */
    private function phpFiles(string $folder): array
    {
        if (!is_dir($folder)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }
}
