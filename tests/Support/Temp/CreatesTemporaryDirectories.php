<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Attributes\After;

/**
 * Gives a test disposable directories and removes them when it ends.
 *
 * Use this rather than building a path from `sys_get_temp_dir()`. The teardown that pairs with
 * a hand-rolled path is shallow, so a subdirectory the subject created or a `-wal` sidecar
 * SQLite wrote survives it and the directory is left behind on every run.
 *
 * Cleanup runs from an `#[After]` hook, which PHPUnit calls after `tearDown()`. A test that
 * has to close a connection first does that in its own `tearDown()` and this still runs last.
 */
trait CreatesTemporaryDirectories
{
    /** @var list<string> created for the test that is running now */
    private array $temporaryDirectories = [];

    /** Why this test is allowed to end with its directory still on disk, or null. */
    private ?string $temporaryDirectoryExemption = null;

    /**
     * An empty directory that lasts for one test.
     *
     * @param string $prefix names the directory in a leak report, such as `'jfsync'`. It
     *        carries no uniqueness of its own.
     */
    protected function createTemporaryDirectory(string $prefix): string
    {
        return $this->temporaryDirectories[] = TemporaryDirectory::create($prefix);
    }

    /**
     * An empty file that lasts for one test, inside a directory of its own.
     *
     * This replaces `tempnam(sys_get_temp_dir(), ...)`, which leaves the file behind whenever
     * the subject renames it or writes a sidecar beside it. The whole directory is removed
     * here, so neither escapes.
     *
     * @param string $name the file name, extension included, such as `'config.json'`
     */
    protected function createTemporaryFile(string $prefix, string $name): string
    {
        $path = $this->createTemporaryDirectory($prefix) . '/' . $name;
        file_put_contents($path, '');

        return $path;
    }

    /**
     * Lets one test end with its temporary directory still on disk.
     *
     * For the one case the check cannot judge: a file held open by something outside this
     * process, such as a child the test deliberately leaves running. The directory is still
     * removed, by the sweep {@see TemporaryDirectory} runs when the process ends.
     *
     * The reason is required because an exemption is a decision about one test rather than a
     * setting. Call it from the test that needs it, not from `setUp()`.
     */
    protected function temporaryDirectoriesMayOutliveThisTest(string $because): void
    {
        $this->temporaryDirectoryExemption = $because;
    }

    /**
     * Removes what this test created and fails it when anything survives.
     *
     * A survivor is a finding rather than housekeeping. It means a handle is still open, and
     * an open handle is what made the suite leak about a million directories into the
     * machine's shared temporary directory. A test that has declared a reason through
     * {@see temporaryDirectoriesMayOutliveThisTest()} is left alone.
     */
    #[After]
    protected function removeTemporaryDirectories(): void
    {
        $directories = $this->temporaryDirectories;
        $exemption   = $this->temporaryDirectoryExemption;

        $this->temporaryDirectories        = [];
        $this->temporaryDirectoryExemption = null;

        if ($exemption !== null) {
            // No attempt at all. The removal is unsuppressed, so trying what the exemption
            // says cannot work would report a failure nobody can act on. The directories
            // stay registered and the sweep at the end of the process takes them.
            return;
        }

        $this->closeDatabasesThisTestHolds();

        $survivors = [];
        foreach ($directories as $directory) {
            $survivors = array_merge($survivors, TemporaryDirectory::remove($directory));
        }

        if ($survivors !== []) {
            self::fail(LeakedTemporaryDirectoryReport::message($survivors));
        }
    }

    /**
     * Closes the database connections held by the test object's own properties.
     *
     * PHPUnit still holds the test when this runs, so a connection kept in a property is a
     * live reference rather than a cycle, and collecting cycles cannot reach it. On Windows an
     * open handle refuses the unlink, so the directory under it cannot be removed.
     *
     * The test object is finished at this point, which is what makes closing its own
     * properties mechanical rather than a judgment. A connection held inside a service the
     * test built is reached by the cycle collector in {@see TemporaryDirectory::remove()}
     * instead. `get_object_vars()` omits a typed property that was never assigned, so an
     * unreached `setUp()` needs no guard here.
     */
    private function closeDatabasesThisTestHolds(): void
    {
        foreach (get_object_vars($this) as $value) {
            if ($value instanceof SqliteConnection) {
                $value->close();

                continue;
            }

            if ($value instanceof MainDatabase) {
                $value->close();
            }
        }
    }
}
