<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Web\Repositories\FileExtensionCountRepository;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Web/Repositories/FileExtensionCountRepository.php
 *
 * The live files' extensions, lowercase and most used first, stored once for every worker: a
 * second worker reads the stored list without counting, and a write to the files leaves it stale
 * until the process that wrote counts it again.
 */
final class FileExtensionCountRepositoryTest extends LibraryMutationDatabaseTest
{
    use SharedCountsOnTheDatabase;

    private int $file = 0;

    public function testExtensionsCountLiveFilesWithoutCaseMostUsedFirst(): void
    {
        $this->seed([
            ['mkv', null], ['MKV', null], ['srt', null], ['srt', '2026-10-03'], ['srt', '2026-10-03'],
            ['mp3', null], ['mp3', null], ['mp3', null], ['', null],
        ]);

        $extensions = $this->repository($this->sharedCounts($this->main, $this->logger))->extensions();

        self::assertTrue($extensions->isSuccess(), $extensions->getMessage());
        self::assertSame([
            ['extension' => 'mp3', 'files' => 3],
            ['extension' => 'mkv', 'files' => 2],
            ['extension' => 'srt', 'files' => 1],
        ], $extensions->getValue());
    }

    /** Another worker reads the list a worker stored, and runs no statement on the files for it. */
    public function testTheListIsStoredForEveryWorker(): void
    {
        $this->seed([['mkv', null], ['srt', null]]);
        $first = $this->repository($this->sharedCounts($this->main, $this->logger));
        self::assertCount(2, $first->extensions()->getValue());

        $second = $this->repository($this->sharedCounts($this->main, $this->logger));
        [$read, $runs] = $this->db->countingStatements(static fn(): array => $second->extensions()->getValue());

        self::assertCount(2, $read);
        self::assertSame([], array_values(array_filter(array_keys($runs), static fn(string $sql): bool => str_contains($sql, 'FROM media_files'))), 'The stored list is read, not counted.');
    }

    /**
     * A new file leaves the stored list stale. While a task run is running, a page reads the stale
     * list, and the run's worker counts it again as it ends, which the refresher does here.
     */
    public function testAWriteLeavesTheListStaleUntilTheWriterCountsItAgain(): void
    {
        $this->seed([['mkv', null]]);
        $counts = $this->sharedCounts($this->main, $this->logger, true);
        $repository = $this->repository($counts);
        self::assertCount(1, $repository->extensions()->getValue());

        $this->seed([['srt', null]]);
        self::assertCount(1, $repository->extensions()->getValue(), 'A running task run counts it again as it ends.');

        $counts->refreshing($repository->refreshSharedCounts(...));
        self::assertCount(2, $repository->extensions()->getValue());
    }

    public function testAMissingIndexIsAFailureRatherThanAScan(): void
    {
        $this->exec('DROP INDEX idx_media_files_sort_file_extension');

        self::assertTrue($this->repository($this->sharedCounts($this->main, $this->logger))->extensions()->isFailure());
    }

    private function repository(SharedCounts $counts): FileExtensionCountRepository
    {
        return new FileExtensionCountRepository($this->main, $this->logger, new SqliteRunnerFactory(), $counts, new ResultHandler($this->logger));
    }

    /** @param list<array{0: string, 1: string|null}> $rows extension and deleted_at per file */
    private function seed(array $rows): void
    {
        foreach ($rows as [$extension, $deletedAt]) {
            $this->file++;
            $statement = $this->db->prepare('INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                VALUES (:path, :name, :extension, 1, 1, :at, :deleted)');
            self::assertNotFalse($statement);
            $statement->bindValue(':path', '/m/A/' . $this->file . '.' . $extension);
            $statement->bindValue(':name', $this->file . '.' . $extension);
            $statement->bindValue(':extension', $extension);
            $statement->bindValue(':at', '2026-10-03');
            $statement->bindValue(':deleted', $deletedAt);
            self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());
        }
    }
}
