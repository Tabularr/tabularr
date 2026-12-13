<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every shipped runtime tells OPcache to keep no docblocks, and nothing that ships reads one.
 *
 * `opcache.save_comments = 0` makes the web server's shared OPcache segment about 8 MB smaller,
 * measured on a lab guest with a production-sized library. With it, `getDocComment()` returns
 * false for every class OPcache compiled, so code that reads a docblock at run time would
 * silently get nothing in production while it works in development, where the CLI runs without
 * OPcache. The last two tests fail as soon as the app or a package the packages install calls
 * `getDocComment()`, so the line is reconsidered before such code ships.
 */
final class ShippedIniKeepsNoDocCommentsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The settings a shipped php.ini makes, with the renderer's placeholder lines left out.
     *
     * @return array<mixed>
     */
    private static function settings(string $relative): array
    {
        $path = self::root() . '/' . $relative;
        self::assertFileExists($path, $relative . ' has moved, so this test checks nothing.');
        $source = preg_replace('/^\{\{[A-Z_]+\}\}$/m', '', (string) file_get_contents($path)) ?? '';
        $settings = parse_ini_string($source, false, INI_SCANNER_TYPED);
        self::assertIsArray($settings, $relative . ' does not parse as a php.ini.');

        return $settings;
    }

    public function testEveryShippedIniTurnsDocCommentsOff(): void
    {
        foreach (['deploy/php.posix.ini', 'deploy/php.windows.ini'] as $ini) {
            $settings = self::settings($ini);
            self::assertArrayHasKey('opcache.save_comments', $settings, $ini . ' leaves opcache.save_comments at its default, which keeps every docblock.');
            self::assertSame(0, $settings['opcache.save_comments'], $ini . ' must set opcache.save_comments to 0.');
        }
    }

    public function testTheAppReadsNoDocblock(): void
    {
        $readers = [];
        foreach (['src', 'web', 'bin'] as $folder) {
            $readers = [...$readers, ...self::docblockReaders(self::root() . '/' . $folder)];
        }

        self::assertSame([], $readers, 'These files read a docblock, which OPcache drops in production because of opcache.save_comments = 0.');
    }

    /**
     * The packages composer.lock installs without its development packages, which are what
     * the packages ship.
     */
    public function testNoShippedPackageReadsADocblock(): void
    {
        $lock = json_decode((string) file_get_contents(self::root() . '/composer.lock'), true);
        self::assertIsArray($lock);
        self::assertIsArray($lock['packages'] ?? null);

        $readers = [];
        $checked = 0;
        foreach ($lock['packages'] as $package) {
            self::assertIsArray($package);
            self::assertIsString($package['name'] ?? null);
            $folder = self::root() . '/vendor/' . $package['name'];
            self::assertDirectoryExists($folder, $package['name'] . ' is not installed, so this test cannot read it.');
            $readers = [...$readers, ...self::docblockReaders($folder)];
            $checked++;
        }

        self::assertGreaterThan(0, $checked, 'composer.lock lists no shipped package, so this test checks nothing.');
        self::assertSame([], $readers, 'These shipped files read a docblock, which OPcache drops in production because of opcache.save_comments = 0.');
    }

    /** @return list<string> the PHP files under the folder that call getDocComment() */
    private static function docblockReaders(string $folder): array
    {
        $readers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), 'getDocComment')) {
                $readers[] = $file->getPathname();
            }
        }

        return $readers;
    }
}
