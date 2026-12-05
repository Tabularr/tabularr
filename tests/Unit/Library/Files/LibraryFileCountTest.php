<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LibraryFileCount;
use App\Library\Files\MediaFileScopeRepository;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Library/Files/LibraryFileCount.php
 *
 * The count of every live file, which the Scanning settings page shows on every load, is stored
 * once for every worker: a second worker reads the stored count without counting, and a new file
 * leaves it stale until the process that wrote counts it again.
 */
final class LibraryFileCountTest extends LibraryMutationDatabaseTest
{
    use SharedCountsOnTheDatabase;

    private int $file = 0;

    public function testTheLiveCountLeavesOutRemovedFiles(): void
    {
        $this->seed(3, null);
        $this->seed(2, '2026-10-03');

        $live = $this->fileCount($this->sharedCounts($this->main, $this->logger))->live();

        self::assertTrue($live->isSuccess(), $live->getMessage());
        self::assertSame(3, $live->getValue());
    }

    /** Another worker reads the count a worker stored, and runs no statement on the files for it. */
    public function testTheLiveCountIsStoredForEveryWorker(): void
    {
        $this->seed(2, null);
        self::assertSame(2, $this->fileCount($this->sharedCounts($this->main, $this->logger))->live()->getValue());

        $second = $this->fileCount($this->sharedCounts($this->main, $this->logger));
        [$read, $runs] = $this->db->countingStatements(static fn(): int => $second->live()->getValue());

        self::assertSame(2, $read);
        self::assertSame([], array_values(array_filter(array_keys($runs), static fn(string $sql): bool => str_contains($sql, 'FROM media_files'))), 'The stored count is read, not counted.');
    }

    /**
     * A new file leaves the stored count stale. While a task run is running, a page reads the stale
     * count, and the run's worker counts it again as it ends, which the refresher does here.
     */
    public function testAWriteLeavesTheLiveCountStaleUntilTheWriterCountsItAgain(): void
    {
        $this->seed(1, null);
        $counts = $this->sharedCounts($this->main, $this->logger, true);
        $count = $this->fileCount($counts);
        self::assertSame(1, $count->live()->getValue());

        $this->seed(1, null);
        self::assertSame(1, $count->live()->getValue(), 'A running task run counts it again as it ends.');

        $counts->refreshing($count->refreshSharedCounts(...));
        self::assertSame(2, $count->live()->getValue());
    }

    private function fileCount(SharedCounts $counts): LibraryFileCount
    {
        return new LibraryFileCount(new MediaFileScopeRepository($this->main, $this->logger, new SqliteRunnerFactory()), $counts, new ResultHandler($this->logger));
    }

    private function seed(int $files, ?string $deletedAt): void
    {
        for ($i = 0; $i < $files; $i++) {
            $this->file++;
            $statement = $this->db->prepare('INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                VALUES (:path, :name, :extension, 1, 1, :at, :deleted)');
            self::assertNotFalse($statement);
            $statement->bindValue(':path', '/m/A/' . $this->file . '.mkv');
            $statement->bindValue(':name', $this->file . '.mkv');
            $statement->bindValue(':extension', 'mkv');
            $statement->bindValue(':at', '2026-10-03');
            $statement->bindValue(':deleted', $deletedAt);
            self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());
        }
    }
}
