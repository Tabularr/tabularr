<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\Tasks\Housekeeping\MediaInfoHistoryPruner;
use Tests\Support\LibraryMutationDatabaseTest;

/** The sweep deletes snapshots past the retention in batches, and every snapshot at 0 days. */
final class MediaInfoHistoryPrunerTest extends LibraryMutationDatabaseTest
{
    public function testSnapshotsOlderThanTheRetentionAreDeletedAndNewerOnesKept(): void
    {
        $this->seedSnapshot(1, $this->daysAgo(120));
        $this->seedSnapshot(2, $this->daysAgo(91));
        $this->seedSnapshot(3, $this->daysAgo(89));
        $this->seedSnapshot(4, DbClock::now());

        $pruned = $this->pruner(90)->run();

        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(2, $pruned->getValue());
        self::assertSame([3, 4], $this->remaining());
    }

    public function testZeroDaysDeletesEverySnapshot(): void
    {
        $this->seedSnapshot(1, $this->daysAgo(10));
        $this->seedSnapshot(2, DbClock::now());

        self::assertSame(2, $this->pruner(0)->run()->getValue());
        self::assertSame([], $this->remaining());
    }

    public function testMoreThanOneBatchIsDeletedInOneRun(): void
    {
        $count = SettingsRegistry::MEDIAINFO_HISTORY_PRUNE_BATCH * 2 + 3;
        $this->exec(sprintf(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < %d)
             INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json)
             SELECT i, '%s', '{\"general\":{}}' FROM n",
            $count,
            $this->daysAgo(400),
        ));

        self::assertSame($count, $this->pruner(90)->run()->getValue());
        self::assertSame([], $this->remaining());
    }

    private function pruner(int $days): MediaInfoHistoryPruner
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', $days]]);
        $repository = new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger);

        return new MediaInfoHistoryPruner(new MediaInfoHistory($repository, $config), $repository, $this->logger);
    }

    private function seedSnapshot(int $id, string $capturedAt): void
    {
        $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '$capturedAt', '{\"general\":{}}')");
    }

    private function daysAgo(int $days): string
    {
        return (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))->modify('-' . $days . ' days')->format(DbClock::FORMAT);
    }

    /** @return list<int> */
    private function remaining(): array
    {
        return array_map(
            static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null),
            $this->rows('SELECT media_file_id FROM media_file_snapshots ORDER BY media_file_id'),
        );
    }
}
