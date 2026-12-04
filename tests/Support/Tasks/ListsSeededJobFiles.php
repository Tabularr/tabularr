<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobFileState;
use PHPUnit\Framework\Assert;

/**
 * Lists a fixture's `job_files` rows in their runs, as R31TaskFileList lists a migrated
 * database: in id order after each run's last listed file, each in the state its status,
 * effect, match and produced file put it in, and linked to its row.
 */
trait ListsSeededJobFiles
{
    private function listSeededJobFiles(SqliteConnection $db): void
    {
        $rows = $db->query('SELECT jf.id, jf.job_id, jf.media_file_id, jf.status, jf.effect, jf.matched, jf.new_media_file_id
            FROM "runtime"."job_files" jf
            WHERE NOT EXISTS (SELECT 1 FROM "runtime"."job_listed_files" l WHERE l.job_id = jf.job_id AND l.job_file_id = jf.id)
            ORDER BY jf.id');
        Assert::assertNotFalse($rows);
        $seeded = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $seeded[] = $row;
        }
        $rows->finalize();

        $insert = $db->prepare('INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, job_file_id)
            VALUES (:job_id, (SELECT COALESCE(MAX(seq), 0) + 1 FROM "runtime"."job_listed_files" WHERE job_id = :job_id), :media_file_id, :state, :id)');
        Assert::assertNotFalse($insert);
        foreach ($seeded as $row) {
            $matched = $row['matched'] === null ? null : RowCast::int($row['matched']) === 1;
            $state = JobFileState::fromResult(
                RowCast::string($row['status'] ?? ''),
                JobFileEffect::tryFrom(RowCast::string($row['effect'] ?? '')),
                $matched,
                $row['new_media_file_id'] === null ? null : RowCast::int($row['new_media_file_id']),
            );
            $insert->reset();
            $insert->bindValue(':job_id', RowCast::int($row['job_id']), SQLITE3_INTEGER);
            $insert->bindValue(':media_file_id', RowCast::int($row['media_file_id']), SQLITE3_INTEGER);
            $insert->bindValue(':state', $state->value, SQLITE3_INTEGER);
            $insert->bindValue(':id', RowCast::int($row['id']), SQLITE3_INTEGER);
            Assert::assertNotFalse($insert->execute());
        }
        $insert->close();
    }
}
