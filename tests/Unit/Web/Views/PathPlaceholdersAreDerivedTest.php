<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No input placeholder hard-codes an absolute filesystem path.
 *
 * A placeholder showing `/media/Videos` is the app describing the reader's own
 * machine. And on a Windows install, describing it wrongly. The fix is never a
 * better literal (a literal is wrong on whichever platform it was not written for)
 * but a derived one: {@see \App\Web\Presenters\PathExample}, marked "e.g.".
 *
 * A ratchet rather than a list of known offenders. The four fixed here
 * (library root, schedule target, move/copy destination, path-nav favorite) were
 * found by grep, and the next one will be added by someone who has not read this
 * file. So the rule is enforced over the whole view tree and the JS that builds
 * markup, and a new literal fails the build wherever it lands.
 *
 * A placeholder built by PHP (`placeholder="<?= … ?>"`) is not a literal and is not
 * examined; that is the shape this test is steering towards.
 */
final class PathPlaceholdersAreDerivedTest extends TestCase
{
    /**
     * A literal that is an absolute filesystem path: drive-rooted, or `/`-rooted
     * with at least two segments.
     *
     * The two-segment floor is what keeps this from flagging things that merely
     * start with a slash and are not filesystem paths at all. A URL base path
     * ("/sonarr or blank"), a route, a lone leading separator. A real path example
     * has a parent and a child; that is the whole point of showing one.
     */
    private const string ABSOLUTE_PATH = '#^(?:[A-Za-z]:[\\\\/]|/[A-Za-z][\w .-]*/)#';

    /** Both spellings of "this is an example", stripped before the path test. */
    private const string EXAMPLE_PREFIX = '/^(?:e\.?g\.?|i\.?e\.?)[\s:]+/i';

    public function testNoViewPlaceholderHardCodesAFilesystemPath(): void
    {
        $this->assertNoHardCodedPathPlaceholders(
            $this->sourceFiles(dirname(__DIR__, 4) . '/src/Web/Views', 'php'),
            '#placeholder="([^"<]*)"#',
        );
    }

    /**
     * The JS half. A module that builds an input writes the same placeholder, and
     * hard-coding it there is the identical leak one language over. Which is
     * exactly how it happened in settings-path-translation.js.
     */
    public function testNoJsPlaceholderHardCodesAFilesystemPath(): void
    {
        $this->assertNoHardCodedPathPlaceholders(
            $this->sourceFiles(dirname(__DIR__, 4) . '/web/assets/js/app', 'js'),
            '#placeholder(?:="|:\s*")([^"${]*)"#',
        );
    }

    /**
     * @param list<SplFileInfo> $files
     */
    private function assertNoHardCodedPathPlaceholders(array $files, string $pattern): void
    {
        self::assertNotSame([], $files, 'found no source files to scan — the path or extension is wrong');

        $offenders = [];
        foreach ($files as $file) {
            $source = file_get_contents($file->getPathname());
            if ($source === false) {
                continue;
            }
            if (preg_match_all($pattern, $source, $matches) < 1) {
                continue;
            }
            foreach ($matches[1] as $placeholder) {
                $value = preg_replace(self::EXAMPLE_PREFIX, '', trim($placeholder)) ?? '';
                if (preg_match(self::ABSOLUTE_PATH, $value) === 1) {
                    $offenders[] = sprintf('%s: "%s"', $file->getFilename(), $placeholder);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A placeholder hard-codes a filesystem path. It describes the reader's machine, so it "
            . "has to be derived from it — use App\\Web\\Presenters\\PathExample and prefix \"e.g. \".\n"
            . implode("\n", $offenders),
        );
    }

    /** @return list<SplFileInfo> */
    private function sourceFiles(string $directory, string $extension): array
    {
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $files[] = $file;
            }
        }

        return $files;
    }
}
