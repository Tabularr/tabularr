<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\AppVersion;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The website's address is written once, in {@see AppVersion::WEBSITE}.
 *
 * The app's PHP, its JavaScript and the desktop shell read the constant. A second copy of the
 * address is a link that stays behind when the website moves.
 */
final class WebsiteAddressHasOneOwnerTest extends TestCase
{
    /** The folders that make up the app, relative to the repository root. */
    private const array SCANNED = ['src', 'bin', 'web/assets/js', 'desktop/src'];

    /** The file extensions read under those folders. */
    private const array EXTENSIONS = ['php', 'js', 'rs'];

    public function testTheAddressIsWrittenOnlyInAppVersion(): void
    {
        $root = dirname(__DIR__, 3);
        $owner = realpath($root . '/src/Core/AppVersion.php');
        $host = (string) parse_url(AppVersion::WEBSITE, PHP_URL_HOST);
        $pattern = '/(?<![\w.-])' . preg_quote($host, '/') . '(?![\w-])/i';

        $copies = [];
        foreach ($this->files($root) as $file) {
            if ($file->getRealPath() === $owner) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match($pattern, $source) === 1) {
                $copies[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertSame([], $copies, 'Read AppVersion::WEBSITE rather than writing the address.');
    }

    public function testTheGuardSeesTheOwnersCopy(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Core/AppVersion.php');

        self::assertStringContainsString("'" . AppVersion::WEBSITE . "'", $source);
        self::assertSame(AppVersion::WEBSITE . '/changelog', AppVersion::CHANGELOG_URL);
    }

    /** @return iterable<SplFileInfo> */
    private function files(string $root): iterable
    {
        foreach (self::SCANNED as $folder) {
            $path = $root . '/' . $folder;
            self::assertDirectoryExists($path);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && in_array($file->getExtension(), self::EXTENSIONS, true)) {
                    yield $file;
                }
            }
        }
    }
}
