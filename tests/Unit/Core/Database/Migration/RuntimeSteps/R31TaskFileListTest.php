<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R31TaskFileList;
use App\Core\Database\Migration\RuntimeSteps\R37JobFileTrackReverts;
use App\Core\Database\Migration\RuntimeSteps\R38TrashRecordsToMain;
use App\Core\Database\Migration\RuntimeSteps\R60TableFamilies;
use App\Core\Database\Migration\RuntimeSteps\R61PurgeRunFileIndexes;
use App\Core\Database\Migration\RuntimeSteps\R115ReportUnitRows;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobFileState;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Runtime v30 task files move to the narrow list without losing what a reader needs. */
final class R31TaskFileListTest extends TestCase
{
    use AssertsResults;

    private const string ASS = '{"v":1,"summary":"No ASS subtitle track","details":[]}';
    private const string PROCESSED = '{"v":1,"summary":"Already processed by this task","details":[]}';
    private const string DETAILED = '{"v":1,"summary":"2 subtitles need no fix","details":[{"kind":"tags","label":"No fix needed","tone":"kept","items":[{"text":"English"}]}]}';
    private const string CHANGED = '{"v":1,"summary":"Converted 1 ASS subtitle to SRT","details":[]}';

    public function testEveryKindOfRowKeepsWhatItsReadersNeed(): void
    {
        $db = $this->v30();
        self::assertTrue($db->exec("INSERT INTO jobs (id, status) VALUES (1, 'completed'), (2, 'canceled'), (3, 'running')"));
        self::assertTrue($db->exec("INSERT INTO runtime.job_files
            (id, job_id, media_file_id, file_path, new_media_file_id, status, matched, effect, report_json, trash_files_json, data_json, raw_output, sort_name) VALUES
            (1,  1, 101, NULL, 201,  'evaluated', 0,    'changed',  '" . self::CHANGED . "',   NULL, NULL, 'converted', 'b'),
            (2,  1, 102, NULL, NULL, 'failed',    NULL, NULL,       '{\"v\":1,\"summary\":\"Could not read the subtitle tracks\",\"details\":[]}', NULL, NULL, 'mkvmerge said no', 'a'),
            (3,  1, 103, NULL, NULL, 'evaluated', 0,    NULL,       '" . self::ASS . "',       NULL, NULL, NULL, 'c'),
            (4,  1, 104, NULL, NULL, 'evaluated', 0,    NULL,       '" . self::ASS . "',       NULL, NULL, NULL, 'd'),
            (5,  1, 105, NULL, NULL, 'skipped',   NULL, NULL,       '" . self::PROCESSED . "', NULL, NULL, NULL, 'e'),
            (6,  1, 106, NULL, NULL, 'evaluated', 0,    NULL,       '" . self::ASS . "',       NULL, NULL, 'the per-file log', 'f'),
            (7,  1, 107, NULL, NULL, 'evaluated', 0,    NULL,       '" . self::ASS . "',       '[{\"filename\":\"old.mkv\"}]', NULL, NULL, 'g'),
            (8,  1, 108, NULL, NULL, 'evaluated', 1,    NULL,       NULL,                     NULL, '{\"bitrate\":2}', NULL, 'h'),
            (9,  1, 0,   '/tv/new.mkv', NULL, 'skipped', NULL, NULL, '" . self::PROCESSED . "', NULL, NULL, NULL, 'new.mkv'),
            (10, 1, 110, NULL, NULL, 'evaluated', 0,    NULL,       '" . self::DETAILED . "',  NULL, NULL, NULL, 'j'),
            (11, 1, 111, NULL, NULL, 'evaluated', NULL, 'staged',   '" . self::CHANGED . "',   NULL, NULL, NULL, 'k'),
            (12, 1, 112, NULL, NULL, 'skipped',   NULL, 'deferred', '{\"v\":1,\"summary\":\"Deferred: Tdarr has it queued\",\"details\":[]}', NULL, NULL, NULL, 'l'),
            (13, 2, 101, NULL, NULL, 'evaluated', 0,    NULL,       NULL,                     NULL, NULL, NULL, 'm'),
            (14, 2, 102, NULL, NULL, 'queued',    NULL, NULL,       NULL,                     NULL, NULL, NULL, 'n'),
            (15, 2, 0,   '/tv/gone.mkv', NULL, 'processing', NULL, NULL, NULL,                 NULL, NULL, NULL, 'gone.mkv'),
            (16, 3, 101, NULL, NULL, 'queued',    NULL, NULL,       NULL,                     NULL, NULL, NULL, 'o')"));
        self::assertTrue($db->exec("UPDATE runtime.sqlite_sequence SET seq = 99 WHERE name = 'job_files'"));

        self::assertSucceeded((new R31TaskFileList())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class)));

        self::assertSame([
            [1, 1, 101, 2, null, 1], [1, 2, 102, 5, null, 2], [1, 3, 103, 3, 1, null], [1, 4, 104, 3, 1, null],
            [1, 5, 105, 4, 2, null], [1, 6, 106, 3, 1, 6], [1, 7, 107, 3, 1, 7], [1, 8, 108, 2, null, 8],
            [1, 9, 0, 4, 2, 9], [1, 10, 110, 3, null, 10], [1, 11, 111, 6, null, 11], [1, 12, 112, 4, 3, 12],
            [2, 1, 101, 3, null, null], [2, 2, 102, 4, 1, null], [2, 3, 0, 4, 1, 15],
            [3, 1, 101, 0, null, null],
        ], $this->rows($db, 'SELECT job_id, seq, media_file_id, state, reason_id, job_file_id FROM runtime.job_file_list ORDER BY job_id, seq'));
        self::assertSame([
            [1, 1, 'No ASS subtitle track'], [1, 2, 'Already processed by this task'], [1, 3, 'Deferred: Tdarr has it queued'],
            [2, 1, 'Not reached before the run was canceled'],
        ], $this->rows($db, 'SELECT job_id, reason_id, summary FROM runtime.job_file_reasons ORDER BY job_id, reason_id'));

        $kept = $this->rows($db, 'SELECT id, status, report_json, raw_output FROM runtime.job_files ORDER BY id');
        self::assertSame([1, 2, 6, 7, 8, 9, 10, 11, 12, 15], array_column($kept, 0));
        $byId = array_combine(array_column($kept, 0), $kept);
        self::assertSame(self::CHANGED, $byId[1][2], 'A change keeps its report.');
        self::assertSame('mkvmerge said no', $byId[2][3], 'A failure keeps its log.');
        self::assertNull($byId[6][2], 'A no-op kept for its log holds its sentence as a reason.');
        self::assertSame('the per-file log', $byId[6][3]);
        self::assertSame(self::DETAILED, $byId[10][2], 'A report with details is kept whole.');
        self::assertSame('skipped', $byId[15][1], 'A canceled run\'s unreached path row reads skipped.');
        self::assertSame('[{"filename":"old.mkv"}]', $db->querySingle('SELECT trash_files_json FROM runtime.job_files WHERE id = 7'));
        self::assertSame('{"bitrate":2}', $db->querySingle('SELECT data_json FROM runtime.job_files WHERE id = 8'));
        self::assertSame('/tv/new.mkv', $db->querySingle('SELECT file_path FROM runtime.job_files WHERE id = 9'));
        self::assertSame(99, $db->querySingle("SELECT seq FROM runtime.sqlite_sequence WHERE name = 'job_files'"), 'No id is handed out twice.');

        $ddl = new RuntimeDdlOperations();
        self::assertFalse($ddl->columnExists($db, 'job_files', 'outcome'));
        self::assertFalse($ddl->columnExists($db, 'job_files', 'sort_name'));
        self::assertSucceeded((new R31TaskFileList())->apply($db, $ddl, self::createStub(LoggerInterface::class)));
        self::assertSame(16, $db->querySingle('SELECT COUNT(*) FROM runtime.job_file_list'), 'Applying it again changes nothing.');

        // Later steps add a column to the same table and then move both records out, and the
        // fresh schema has neither.
        self::assertSucceeded((new R37JobFileTrackReverts())->apply($db, $ddl, self::createStub(LoggerInterface::class)));
        self::assertTrue($db->exec(CurrentSchema::taskTrashCopiesDdl()));
        self::assertTrue($db->exec(CurrentSchema::taskTrackRevertsDdl()));
        self::assertSucceeded((new R38TrashRecordsToMain())->apply($db, $ddl, self::createStub(LoggerInterface::class)));
        self::assertSucceeded((new R60TableFamilies())->apply($db, $ddl, self::createStub(LoggerInterface::class)));
        self::assertSame(16, $db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files'), 'The rename keeps every row.');
        self::assertSucceeded((new R61PurgeRunFileIndexes())->apply($db, $ddl, self::createStub(LoggerInterface::class)));
        // The unit column and index of each listed file, which the fresh schema holds too.
        self::assertSucceeded((new R115ReportUnitRows())->apply($db, $ddl, self::createStub(LoggerInterface::class)));

        $fresh = new SqliteConnection(':memory:');
        $fresh->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($fresh);
        self::assertSame($this->ddl($fresh), $this->ddl($db));
        $fresh->close();
        $db->close();
    }

    /**
     * Every combination of the v30 columns takes the state its generated `outcome` named, and
     * a row still in flight stays queued or processing on a run that is still going.
     */
    public function testLegacyRowsTakeTheStateTheirOutcomeColumnNamed(): void
    {
        $db = $this->v30();
        self::assertTrue($db->exec("INSERT INTO jobs (id, status) VALUES (1, 'running')"));
        $insert = $db->prepare('INSERT INTO runtime.job_files (job_id, media_file_id, status, effect, matched, new_media_file_id)
            VALUES (1, :id, :status, :effect, :matched, :new_id)');
        self::assertNotFalse($insert);
        $id = 0;
        foreach (['failed', 'errored', 'skipped', 'queued', 'processing', 'running', 'starting', 'changed', 'found', 'matched', 'evaluated', 'completed', 'success', 'unknown', ''] as $status) {
            foreach ([$status, strtoupper($status), '  ' . ucfirst($status) . '  '] as $word) {
                foreach ([null, 'changed', 'would_change', 'staged', 'deferred', 'rejected'] as $effect) {
                    foreach ([null, 0, 1] as $matched) {
                        foreach ([null, 0, 42] as $newId) {
                            $insert->bindValue(':id', ++$id, SQLITE3_INTEGER);
                            $insert->bindValue(':status', $word, SQLITE3_TEXT);
                            $insert->bindValue(':effect', $effect, $effect === null ? SQLITE3_NULL : SQLITE3_TEXT);
                            $insert->bindValue(':matched', $matched, $matched === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                            $insert->bindValue(':new_id', $newId, $newId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                            $written = $insert->execute();
                            self::assertNotFalse($written);
                            $written->finalize();
                            $insert->reset();
                        }
                    }
                }
            }
        }
        $insert->close();
        $expected = [];
        $inPhp = [];
        foreach ($this->rows($db, 'SELECT media_file_id, outcome, status, effect, matched, new_media_file_id FROM runtime.job_files ORDER BY id') as [$mediaFileId, $outcome, $status, $effect, $matched, $newId]) {
            $expected[RowCast::int($mediaFileId)] = match ($outcome) {
                'failed' => 5, 'skipped' => 4, 'staged' => 6, 'changed' => 2, 'unchanged' => 3,
                default => strtolower(trim(RowCast::string($status))) === 'queued' ? 0 : 1,
            };
            $inPhp[RowCast::int($mediaFileId)] = JobFileState::fromResult(
                RowCast::string($status),
                JobFileEffect::tryFrom(RowCast::string($effect)),
                $matched === null ? null : RowCast::int($matched) === 1,
                $newId === null ? null : RowCast::int($newId),
            )->value;
        }
        self::assertSame($expected, $inPhp, 'JobFileState::fromResult() states the rule the outcome column stated.');

        self::assertSucceeded((new R31TaskFileList())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class)));

        $actual = [];
        foreach ($this->rows($db, 'SELECT media_file_id, state FROM runtime.job_file_list') as [$mediaFileId, $state]) {
            $actual[RowCast::int($mediaFileId)] = $state;
        }
        ksort($actual);
        self::assertCount(2430, $actual);
        self::assertSame($expected, $actual);
        $db->close();
    }

    public function testAFailedStepLeavesTheV30RowsAsTheyWere(): void
    {
        $db = $this->v30();
        self::assertTrue($db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, sort_name) VALUES (1, 101, 'evaluated', 'a')"));
        $db->setAuthorizer(static fn(int $action): int => $action === \SQLite3::CREATE_INDEX ? \SQLite3::DENY : \SQLite3::OK);

        $result = (new R31TaskFileList())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));

        $db->setAuthorizer(null);
        self::assertTrue($result->isFailure());
        self::assertTrue((new RuntimeDdlOperations())->columnExists($db, 'job_files', 'sort_name'));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM runtime.job_files'));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name IN ('job_file_list', 'job_file_reasons')"));
        $db->close();
    }

    /** Opens the frozen v30 job-file schema on an attached database beside a main `jobs` table. */
    private function v30(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL)');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $sql = file_get_contents(dirname(__DIR__, 5) . '/Fixtures/Schema/runtime-v30-job-files.sql');
        self::assertIsString($sql);
        self::assertTrue($db->exec($sql));
        $db->exec('PRAGMA runtime.user_version = 30');
        return $db;
    }

    /** @return list<list<int|string|null>> */
    private function rows(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result, $db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
        }
        $result->finalize();
        return $rows;
    }

    /** @return array<string, string> The task file tables and their indexes, with whitespace and quotes folded. */
    private function ddl(SqliteConnection $db): array
    {
        $rows = $db->query("SELECT name, sql FROM runtime.sqlite_master
            WHERE tbl_name IN ('job_files', 'job_listed_files', 'job_file_reasons') AND sql IS NOT NULL ORDER BY name");
        self::assertNotFalse($rows);
        $ddl = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ddl[RowCast::string($row['name'])] = preg_replace('/\s+/', '', str_replace(['"', 'IFNOTEXISTS', 'runtime.'], '', RowCast::string($row['sql']))) ?? '';
        }
        $rows->finalize();
        self::assertCount(15, $ddl);
        return $ddl;
    }
}
