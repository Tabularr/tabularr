<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Docs\DocsTree;

/**
 * Current files name the PHP source folder `src/`, and only history keeps the old `App/`.
 *
 * Dated records keep the paths they were written with: the records under `docs/` and the
 * vendor patches, whose bytes `patches.lock.json` checksums. {@see HISTORY}
 * lists the files outside `docs/`. Any other tracked file that names `App/` as a path points
 * at a folder that does not exist.
 */
final class SourceFolderPathsTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * `App/` written as a path, or a backslash path below `App` that ends in a file name.
     *
     * A name such as `WebApp/` does not match, and neither does a class name, which carries no
     * file extension.
     */
    private const string OLD_PATH = '~(?<![A-Za-z0-9_.\-])App(?:[/]|\\\\(?:[A-Za-z0-9_.\-]+\\\\)*[A-Za-z0-9_.\-]+\.(?:php|template|json)\b)~';

    /** This file spells the old path in order to ban it. */
    private const string SELF = 'tests/Unit/Meta/SourceFolderPathsTest.php';

    /** The tree tracks about 7,600 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    /**
     * Files outside `docs/` that keep `App/` because they record the tree as it was.
     *
     * A topic doc never joins them, because a path in it is an instruction a reader follows.
     */
    private const array HISTORY = [
        'tools/patches/infection-windows-filter-limit.patch',
    ];

    public function testCurrentFilesNameTheSourceFolderSrc(): void
    {
        $tracked = $this->trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        $history = array_fill_keys(self::HISTORY, true);
        $docs = new DocsTree(self::REPO_ROOT);
        $offenders = [];
        foreach ($tracked as $file) {
            if (isset($history[$file]) || $file === self::SELF || $docs->isRecord($file)) {
                continue;
            }
            $line = $this->firstOldPathLine($file);
            if ($line !== null) {
                $offenders[] = $file . ':' . $line;
            }
        }

        self::assertSame([], $offenders, "These files name the old App/ folder. The PHP source lives in src/:\n" . implode("\n", $offenders));
    }

    public function testEveryHistoryEntryStillNamesTheOldFolder(): void
    {
        $stale = [];
        foreach (self::HISTORY as $file) {
            if ($this->firstOldPathLine($file) === null) {
                $stale[] = $file;
            }
        }

        self::assertSame([], $stale, "These HISTORY entries no longer name App/, so remove them:\n" . implode("\n", $stale));
    }

    public function testNoOldSourceFolderIsLeftOnDisk(): void
    {
        $old = self::REPO_ROOT . '/App';
        $left = [];
        if (is_dir($old)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                \assert($file instanceof SplFileInfo);
                $left[] = $file->getPathname();
            }
        }

        self::assertDirectoryExists(self::REPO_ROOT . '/src');
        self::assertSame([], $left, "A checkout still holds files under App/, which nothing loads any more:\n" . implode("\n", $left));
    }

    /** The first line of `$file` that names `App/` as a path, or null when none does or the file is binary. */
    private function firstOldPathLine(string $file): ?int
    {
        $contents = @file_get_contents(self::REPO_ROOT . '/' . $file);
        if ($contents === false || str_contains($contents, "\0") || preg_match(self::OLD_PATH, $contents) !== 1) {
            return null;
        }
        foreach (explode("\n", $contents) as $index => $line) {
            if (preg_match(self::OLD_PATH, $line) === 1) {
                return $index + 1;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function trackedFiles(): array
    {
        $command = 'git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ls-files 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);

        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here (deployed copy without .git?): ' . implode(' ', $output));
        }

        return $output;
    }
}
