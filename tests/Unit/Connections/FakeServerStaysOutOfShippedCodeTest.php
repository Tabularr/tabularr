<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use PHPUnit\Framework\TestCase;

/**
 * `fakeserver` is the media server type `ConnectionTypeExtensibilityTest` adds from
 * tests/Support. The proof holds only while no shipped file names it, because a shipped
 * reference would be an edit the type needed outside its folder.
 *
 * Unit tests and a PHPStan fixture use the name, so the check covers the shipped trees rather
 * than the repository.
 */
final class FakeServerStaysOutOfShippedCodeTest extends TestCase
{
    private const array SHIPPED_TREES = ['src', 'bin', 'web', 'tools'];

    private const array BINARY_EXTENSIONS = ['gif', 'ico', 'jpg', 'jpeg', 'png', 'ttf', 'wasm', 'webp', 'woff', 'woff2'];

    public function testNoShippedFileNamesTheFakeType(): void
    {
        $root = dirname(__DIR__, 3);
        $read = 0;
        $naming = [];
        foreach (self::SHIPPED_TREES as $tree) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || in_array(strtolower($file->getExtension()), self::BINARY_EXTENSIONS, true)) {
                    continue;
                }
                $contents = file_get_contents($file->getPathname());
                if ($contents === false) {
                    self::fail('Could not read ' . $file->getPathname());
                }
                $read++;
                if (stripos($contents, 'fakeserver') !== false) {
                    $naming[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
                }
            }
        }

        self::assertGreaterThan(1000, $read, 'The walk read almost nothing, so it proves nothing.');
        self::assertSame([], $naming, 'A shipped file names the test-only connection type.');
    }
}
