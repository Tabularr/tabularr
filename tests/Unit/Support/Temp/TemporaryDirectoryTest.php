<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Temp;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\LeakedTemporaryDirectoryReport;
use Tests\Support\Temp\TemporaryDirectory;

/**
 * Proves the removal that the 494 hand-rolled teardowns got wrong.
 *
 * Each case below is a shape one of them missed. A subdirectory, a file whose name the
 * teardown never knew, and a sidecar written beside the file it did know.
 */
final class TemporaryDirectoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testCreateReturnsAnEmptyDirectoryThatExists(): void
    {
        $directory = $this->createTemporaryDirectory('unit');

        self::assertDirectoryExists($directory);
        self::assertSame([], array_diff(scandir($directory) ?: [], ['.', '..']));
    }

    public function testEachCallGetsItsOwnDirectory(): void
    {
        self::assertNotSame(
            $this->createTemporaryDirectory('unit'),
            $this->createTemporaryDirectory('unit'),
        );
    }

    /**
     * A name that is taken gets the next suffix instead of a warning. Windows reuses process ids, so a
     * new test process can draw the name of a parent that a killed process left behind, and the
     * warning from that `mkdir` failed whichever test of the process asked for a directory first.
     */
    public function testATakenNameTakesTheNextSuffixWithoutAWarning(): void
    {
        $stem = $this->createTemporaryDirectory('unit-fresh') . '/parent-';
        mkdir($stem . 'aaaa');
        file_put_contents($stem . 'aaaa/left-behind.txt', 'x');
        $suffixes = ['aaaa', 'bbbb'];

        $directory = TemporaryDirectory::createFresh($stem, static function () use (&$suffixes): string {
            return (string) array_shift($suffixes);
        });

        self::assertSame($stem . 'bbbb', $directory);
        self::assertDirectoryExists($directory);
        self::assertFileExists($stem . 'aaaa/left-behind.txt', 'The directory that was there is left alone.');
    }

    /** Paths are compared against paths the app produced, and the app normalizes every one. */
    public function testThePathUsesForwardSlashes(): void
    {
        self::assertStringNotContainsString(chr(92), $this->createTemporaryDirectory('unit'));
    }

    /**
     * Shape 2 of the leak: `EmbedSubtitlesTest` unlinked every `scandir()` entry, but the task
     * had created `proc/` and `trash/`, and `unlink` cannot remove a directory.
     */
    public function testRemoveTakesSubdirectoriesWithIt(): void
    {
        $directory = TemporaryDirectory::create('unit-nested');
        mkdir($directory . '/proc/deeper', 0777, true);
        mkdir($directory . '/trash', 0777, true);
        file_put_contents($directory . '/proc/deeper/held.txt', 'x');

        self::assertSame([], TemporaryDirectory::remove($directory));
        self::assertDirectoryDoesNotExist($directory);
    }

    /**
     * Shape 1 of the leak: `AuditingSqlite3Test` unlinked `tasks.db` while the directory held
     * `runtime.db`, so the name it knew was never the name on disk.
     */
    public function testRemoveTakesFilesNobodyNamed(): void
    {
        $directory = TemporaryDirectory::create('unit-unnamed');
        foreach (['runtime.db', 'runtime.db-wal', 'runtime.db-shm', '.hidden'] as $name) {
            file_put_contents($directory . '/' . $name, 'x');
        }

        self::assertSame([], TemporaryDirectory::remove($directory));
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testRemovingWhatIsAlreadyGoneIsNotAFinding(): void
    {
        $directory = TemporaryDirectory::create('unit-twice');
        TemporaryDirectory::remove($directory);

        self::assertSame([], TemporaryDirectory::remove($directory));
    }

    public function testRemoveForgetsTheDirectoryItTookAway(): void
    {
        $directory = TemporaryDirectory::create('unit-outstanding');
        self::assertContains($directory, TemporaryDirectory::outstanding());

        TemporaryDirectory::remove($directory);

        self::assertNotContains($directory, TemporaryDirectory::outstanding());
    }

    /**
     * The diagnosis half of {@see TemporaryDirectory::remove()}, on a tree that is still there.
     *
     * A stuck handle cannot be staged portably, because Windows refuses to unlink an open file
     * and Linux does not, so the listing is proved on its own rather than through a leak this
     * machine happens to be able to produce.
     */
    public function testSurvivorsListsEveryPathDeepestFirst(): void
    {
        $directory = TemporaryDirectory::create('unit-survivors');
        mkdir($directory . '/inner', 0777, true);
        file_put_contents($directory . '/inner/file.db', 'x');

        $survivors = TemporaryDirectory::survivorsOf($directory);

        self::assertSame([
            $directory . '/inner/file.db',
            $directory . '/inner',
            $directory,
        ], $survivors);

        TemporaryDirectory::remove($directory);
    }

    public function testTheReportNamesEverySurvivorAndTheUsualCause(): void
    {
        $message = LeakedTemporaryDirectoryReport::message(['/tmp/a/library.db', '/tmp/a']);

        self::assertStringContainsString('/tmp/a/library.db', $message);
        self::assertStringContainsString('/tmp/a', $message);
        self::assertStringContainsString('2 path(s)', $message);
        self::assertStringContainsString('close', $message);
    }
}
