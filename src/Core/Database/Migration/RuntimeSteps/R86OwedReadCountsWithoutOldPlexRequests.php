<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Counts the writes to `runtime.mediamanager_owed_reads`, which the Unplaced Albums warning reads,
 * so a worker keeps that warning's count across a commit to any other table, as
 * {@see TableChangeCounts} describes, and drops `runtime.plex_provider_requests` with its indexes.
 *
 * R67 made `plex_provider_requests` until the table was renamed `mediaserver_provider_requests` in
 * place, so a runtime.db that ran R67 before the rename, such as one of 0.1.0.19278~beta, kept the
 * old table beside the new one. Nothing has read or written the old name since the rename, and its
 * rows are requests Plex made of the metadata provider, which Recent Requests keeps for seven days
 * and which no person made, so the table goes with them.
 */
final class R86OwedReadCountsWithoutOldPlexRequests implements RuntimeMigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so
     * a table added to that list later is counted by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool}>
     */
    private const array TABLES = [
        // Each read sets read_at and next_read_at, which nothing counted reads.
        'mediamanager_owed_reads' => ['columns' => ['title_path', 'reads'], 'inserts' => true, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 86;
    }

    public function describe(): string
    {
        return 'Counting the writes to the title reads owed to a media manager, and dropping the old Plex request table';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        // Dropping the table drops its three indexes with it.
        $statements = ['DROP TABLE IF EXISTS "runtime"."plex_provider_requests"', ...TableChangeCounts::statements(self::TABLES, 'runtime')];
        foreach ($statements as $sql) {
            /* sql-identifier: a literal and the DDL TableChangeCounts::statements() builds from its own constants */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not count the writes to runtime.mediamanager_owed_reads: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediamanager_owed_reads is counted.', LogLevel::Debug)->withCategory($category);
    }
}
