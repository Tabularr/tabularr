<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Config\Config;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\History\TaskRunHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins task history reads and write failures against migrated databases. */
final class TaskRunHistoryCoverageTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private TaskRunHistory $history;
    /** @var array<string, string|false> */
    private array $previousEnvironment;

    protected function setUp(): void
    {
        $this->previousEnvironment = ['TASK_ID' => getenv('TASK_ID'), 'TASK_JOB_ID' => getenv('TASK_JOB_ID')];
        putenv('TASK_ID=scan');
        putenv('TASK_JOB_ID=1');
        $this->createJobDatabase();
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (10, '/original.mkv', 'original.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (11, '/replacement.mkv', 'replacement.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)");
        $config = self::createStub(Config::class);
        $config->method('getScriptName')->willReturn('scan');
        $factory = new SqliteRunnerFactory();
        $this->history = new TaskRunHistory(
            $this->logger,
            $this->library,
            $factory,
            new MediaFileEventRepository($this->library, $factory, $this->logger),
            self::createStub(ResultHandler::class),
            new JobListedFileRepository($this->library, $factory, $this->logger),
            \Tests\Support\TrashRecordRepositoryFactory::trashCopies($this->library, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)), $this->logger),
            \Tests\Support\TrashRecordRepositoryFactory::trackReverts($this->library, $this->logger),
        );
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
        foreach ($this->previousEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /** Terminal job states retain file history through the original and replacement identities. */
    #[DataProvider('terminalStatuses')]
    public function testTerminalJobHistory(string $status): void
    {
        $stmt = $this->db->prepare('UPDATE jobs SET status = :status WHERE id = 1');
        if ($stmt !== false) {
            $stmt->bindValue(':status', $status, SQLITE3_TEXT);
            $stmt->execute();
        }
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, status, created_at)
            VALUES (10, 2, 10, 'failed', '2099-01-01 00:00:00')");
        $written = $this->history->add($this->file(10), 'evaluated', 11, null, true, false, '{"summary":"Replaced"}');
        $original = $this->history->getHistory($this->file(10));
        $replacement = $this->history->getHistory($this->file(11));
        $row = $original->isSuccess() ? $original->getValue() : [];
        self::assertSame([['success', 11], 2, 1, 11, true, ['success', true], ['success', false], 'failed'], [
            $this->outcome($written), $row['state'] ?? null, $row['job_id'] ?? null,
            $row['job_file_id'] ?? null, $replacement->isSuccess() && $replacement->getValue() === $row,
            $this->outcome($this->history->exists($this->file(11))),
            $this->outcome($this->history->exists($this->file(999))),
            $this->db->querySingle('SELECT status FROM runtime.job_files WHERE id = 10'),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function terminalStatuses(): array
    {
        return array_combine(
            ['completed', 'completed_with_errors', 'failed', 'canceled'],
            [['completed'], ['completed_with_errors'], ['failed'], ['canceled']],
        );
    }

    /** Purging processes batches and removes history through either side of a replacement. */
    public function testPurgeCountsRowsAcrossChunksAndTasks(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
            (501, '/last.mkv', 'last.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
            (900, '/keep.mkv', 'keep.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status)
            VALUES ('scan', 1, 'evaluated'), ('other', 1, 'evaluated'), ('scan', 501, 'failed'), ('scan', 900, 'evaluated')");
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, new_media_file_id)
            VALUES (1, 1, 1, NULL), (2, 2, 900, 501), (3, 1, 900, NULL)");
        $this->listFile(1, 1, 1, 2, 1);
        $this->listFile(1, 2, 900, 2, 3);
        $this->listFile(2, 1, 900, 2, 2);
        self::assertSame([['success', 3], ['success', 3], ['success', 0], ['success', 0], [900, 900], '1:2:3,2:1:'], [
            $this->outcome($this->history->deleteLastRunByMediaFileIds(range(1, 501))),
            $this->outcome($this->history->deleteJobFilesByMediaFileIds(range(1, 501))),
            $this->outcome($this->history->deleteLastRunByMediaFileIds([])),
            $this->outcome($this->history->deleteJobFilesByMediaFileIds([])),
            [$this->db->querySingle('SELECT media_file_id FROM task_processed_files'),
                $this->db->querySingle('SELECT media_file_id FROM runtime.job_files')],
            // A file that produced a purged file keeps its place in the run without the link.
            $this->db->querySingle("SELECT group_concat(job_id || ':' || seq || ':' || COALESCE(job_file_id, ''))
                FROM (SELECT * FROM runtime.job_listed_files ORDER BY job_id, seq) WHERE media_file_id = 900"),
        ]);
    }

    /**
     * A purge finds the run rows of its files on indexes. A scan of either table costs a
     * purge of 500 files about 28 ms on a run history of 700,000 listed files.
     */
    public function testAPurgeSeeksTheRunRowsOfItsFiles(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, new_media_file_id) VALUES (1, 1, 10, 11)");
        $this->listFile(1, 1, 10, 2, 1);
        $this->db->setAuditor(new QueryPlanAuditor($this->logger));
        QueryPlanAuditor::startCollecting();
        $purged = $this->history->deleteJobFilesByMediaFileIds([11]);
        $violations = array_map(static fn(QueryPlanViolation $v): string => $v->rule . ' ' . $v->table . ': ' . $v->detail, QueryPlanAuditor::stopCollecting());

        self::assertSame([['success', 1], [], null], [
            $this->outcome($purged),
            $violations,
            $this->db->querySingle('SELECT job_file_id FROM runtime.job_listed_files WHERE job_id = 1 AND seq = 1'),
        ]);
    }

    /** Optimization keeps deleted library identities and path rows, and removes missing identities. */
    public function testOptimizeRetainsKnownDeletedFiles(): void
    {
        $this->db->exec('UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP WHERE id = 10');
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path)
            VALUES (1, 1, 10, NULL), (2, 1, 99, NULL), (3, 1, 0, '/new.mkv')");
        $this->listFile(1, 1, 10, 2, 1);
        $this->listFile(1, 2, 99, 2, 2);
        $this->listFile(1, 3, 0, 0, 3);
        self::assertSame([['success', null], '0,10', '0,10'], [
            $this->outcome($this->history->optimize()),
            $this->db->querySingle('SELECT group_concat(media_file_id) FROM (SELECT media_file_id FROM runtime.job_files ORDER BY media_file_id)'),
            $this->db->querySingle('SELECT group_concat(media_file_id) FROM (SELECT media_file_id FROM runtime.job_listed_files ORDER BY media_file_id)'),
        ]);
    }

    /** Failed optimization reports a database failure named by its step and keeps the rows it could not remove. */
    public function testOptimizeReportsExecutionFailure(): void
    {
        $this->db->exec('INSERT INTO runtime.job_files (job_id, media_file_id) VALUES (1, 99)');
        $this->db->enableExceptions(false);
        $this->db->exec("CREATE TRIGGER runtime.reject_optimize BEFORE DELETE ON job_files BEGIN SELECT RAISE(ABORT, 'rejected'); END");

        $result = $this->history->optimize();

        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertStringContainsString('optimize detail failed', $result->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files WHERE media_file_id = 99'));
    }

    /** Read failures propagate as database Results rather than empty history or processed sets. */
    #[DataProvider('readFailures')]
    public function testReadFailures(string $operation, string $table): void
    {
        $this->db->enableExceptions(false);
        $this->db->exec('DROP TABLE ' . $table);
        $result = match ($operation) {
            'exists' => $this->history->exists($this->file(10)),
            'getHistory' => $this->history->getHistory($this->file(10)),
            'wasProcessedBefore' => $this->history->wasProcessedBefore(10, 'scan'),
            'fetchProcessedFileIdSet' => $this->history->fetchProcessedFileIdSet('scan'),
            default => $this->history->fetchProcessedFilePathMap('scan'),
        };
        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
    }

    /** @return array<string, array{string, string}> */
    public static function readFailures(): array
    {
        return [
            'exists' => ['exists', 'runtime.job_listed_files'], 'history' => ['getHistory', 'runtime.job_listed_files'],
            'processed' => ['wasProcessedBefore', 'task_processed_files'],
            'set' => ['fetchProcessedFileIdSet', 'task_processed_files'],
            'paths' => ['fetchProcessedFilePathMap', 'task_processed_files'],
        ];
    }

    /** Preparation and execution failures preserve stored rows and identify the failed operation. */
    #[DataProvider('writeFailures')]
    public function testWriteFailures(string $operation, string $phase, string $context): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, status) VALUES (10, 1, 10, 'queued')");
        $this->listFile(1, 1, 10, 0, 10);
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES ('scan', 10, 'evaluated')");
        $this->db->enableExceptions(false);
        $table = $operation === 'lastRun' ? 'task_processed_files' : 'job_listed_files';
        $action = match ($operation) {
            'insert' => 'INSERT', 'add', 'update' => 'UPDATE', default => 'DELETE',
        };
        if ($phase === 'prepare') {
            $actionCode = match ($action) {
                'INSERT' => 18, 'UPDATE' => 23, default => 9,
            };
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === $actionCode && $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $schema = $table === 'job_listed_files' ? 'runtime' : 'main';
            $this->db->exec('CREATE TRIGGER ' . $schema . '.reject_write BEFORE ' . $action . ' ON ' . $table
                . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        $result = match ($operation) {
            'add' => $this->history->add($this->file(10), 'evaluated'),
            'insert' => $this->history->add($this->file(11), 'evaluated'),
            'update' => $this->history->update($this->file(10), ['status' => 'evaluated']),
            'delete' => $this->history->delete($this->file(10)),
            'lastRun' => $this->history->deleteLastRunByMediaFileIds([10]),
            'jobFiles' => $this->history->deleteJobFilesByMediaFileIds([10]),
            default => $this->history->optimize(),
        };
        $this->db->setAuthorizer(null);
        // A rejected list write rolls back the detail row written before it in the same transaction.
        self::assertSame([['failure', 'database_failure'], true, 'queued', 0, 'evaluated'], [
            $this->outcome($result), str_contains($result->getMessage(), $context),
            $this->db->querySingle('SELECT status FROM runtime.job_files WHERE id = 10'),
            $this->listState(10),
            $this->db->querySingle('SELECT status FROM task_processed_files WHERE media_file_id = 10'),
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function writeFailures(): array
    {
        $cases = [];
        foreach (['add' => 'Could not record the file results', 'insert' => 'Could not record the file results',
            'update' => 'update list failed', 'delete' => 'delete list rows failed',
            'lastRun' => 'deleteLastRunByMediaFileIds prepare',
            'jobFiles' => 'deleteJobFilesByMediaFileIds list failed', 'optimize' => 'optimize list failed'] as $operation => $context) {
            $cases[$operation . ' prepare'] = [$operation, 'prepare', $context];
            if ($operation !== 'optimize') {
                $cases[$operation . ' execute'] = [$operation, 'execute', str_replace('prepare', 'execute', $context)];
            }
        }
        return $cases;
    }

    /** Durable processed-file write failures reach callers after the run's list is written. */
    #[DataProvider('durableWriteFailures')]
    public function testDurableWriteFailureIsReported(bool $seeded, string $phase): void
    {
        if ($seeded) {
            $this->listFile(1, 1, 10);
        }
        $this->db->enableExceptions(false);
        if ($phase === 'prepare') {
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === 18 && $name === 'task_processed_files' ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $this->db->exec("CREATE TRIGGER reject_processed BEFORE INSERT ON task_processed_files
                BEGIN SELECT RAISE(ABORT, 'processed write rejected'); END");
        }

        $result = $this->history->add($this->file(10), 'evaluated');
        $this->db->setAuthorizer(null);

        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertSame('TaskRunHistory', $result->getCategory());
        self::assertStringContainsString('task_processed_files upsert ' . $phase . ' failed', $result->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'));
        self::assertSame([3, 1, 0], [
            $this->listState(10), $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files'),
        ]);
    }

    /** @return array<string, array{bool, string}> */
    public static function durableWriteFailures(): array
    {
        return [
            'insert prepare' => [false, 'prepare'],
            'insert execute' => [false, 'execute'],
            'update prepare' => [true, 'prepare'],
            'update execute' => [true, 'execute'],
        ];
    }

    /** Failed batch preparation or transaction control leaves queued files unresolved. */
    #[DataProvider('batchFailures')]
    public function testBatchFailureRollsBack(string $phase): void
    {
        $this->listFile(1, 1, 10);
        $this->db->enableExceptions(false);
        if ($phase === 'prepare') {
            $this->db->exec('DROP TABLE task_processed_files');
        } else {
            $this->db->setAuthorizer(static fn(int $action, ?string $name): int
                => $action === 22 && $name === strtoupper($phase) ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        }
        self::assertSame([['failure', 'database_failure'], 0], [
            $this->outcome($this->history->addResolvedBatch([['mediaFileId' => 10, 'status' => 'evaluated', 'writeHistory' => true]])),
            $this->listState(10),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function batchFailures(): array
    {
        return ['prepare' => ['prepare'], 'begin' => ['begin'], 'commit' => ['commit']];
    }

    /** Immediate writes keep their match, trash, and durable identity fields, and a no-op's sentence becomes its reason. */
    #[DataProvider('immediateFields')]
    public function testImmediateHistoryFields(bool $seeded, ?bool $matched): void
    {
        if ($seeded) {
            $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, status) VALUES (50, 1, 10, 'queued')");
            $this->listFile(1, 1, 10, 0, 50);
        }
        $trash = [['filename' => '/trash/subtitle.srt']];
        $file = self::createStub(TaskRunFile::class);
        $file->method('getMediaFileId')->willReturn(10);
        $file->method('getItemDataValue')->willReturnCallback(static fn(string $key): ?array => $key === '__trash_files' ? $trash : null);
        $result = $this->history->add($file, '  SUCCESS  ', 10, null, false, $matched, '{"summary":"Checked"}');

        self::assertTrue($result->isSuccess());
        self::assertIsInt($result->getValue());
        if ($seeded) {
            self::assertSame(50, $result->getValue());
        }
        // A match is a change and keeps its report. Anything else is a no-op whose sentence is its
        // reason, and a no-op keeps a detail row only when the run seeded one. The trash copy it
        // kept lives in the main database either way.
        $changed = $matched === true;
        $row = $this->db->querySingle('SELECT * FROM runtime.job_files WHERE media_file_id = 10', true);
        if (!$seeded && !$changed) {
            self::assertSame([], $row);
            $row = ['id' => null];
        } else {
            self::assertIsArray($row);
            self::assertSame([1, 'SUCCESS', null, $matched === null ? null : (int) $matched, $changed ? '{"summary":"Checked"}' : null], [
                $row['job_id'], $row['status'], $row['new_media_file_id'], $row['matched'], $row['report_json'],
            ]);
            self::assertSame($row['created_at'], $row['resolved_at']);
            self::assertNotEmpty($row['resolved_at']);
        }
        $listed = $this->db->querySingle(
            'SELECT l.state, r.summary, l.job_file_id FROM runtime.job_listed_files l
             LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             WHERE l.job_id = 1 AND l.media_file_id = 10',
            true,
        );
        self::assertIsArray($listed);
        self::assertSame([$changed ? 2 : 3, $changed ? null : 'Checked', $row['id']], array_values($listed));
        self::assertSame(
            [10, 1, 'scan', '/trash/subtitle.srt'],
            array_values((array) $this->db->querySingle('SELECT media_file_id, job_id, task_key, trash_path FROM task_trash_copies', true)),
        );
        self::assertSame(1, $this->db->querySingle("SELECT job_id FROM task_processed_files WHERE task_key = 'scan' AND media_file_id = 10"));
        $event = $this->db->querySingle('SELECT * FROM media_file_events WHERE media_file_id = 10', true);
        self::assertIsArray($event);
        self::assertSame('SUCCESS', $event['kind']);
        self::assertIsString($event['details_json']);
        self::assertSame(['trash_files' => $trash, 'summary' => 'Checked'], json_decode($event['details_json'], true));
    }

    /** @return array<string, array{bool, bool|null}> */
    public static function immediateFields(): array
    {
        return [
            'insert true' => [false, true], 'insert false' => [false, false], 'insert null' => [false, null],
            'update true' => [true, true], 'update false' => [true, false], 'update null' => [true, null],
        ];
    }

    /**
     * A run's trash copies and its track edit record go to the main database, so a lost
     * runtime.db keeps them. A purge of either file deletes the record, and the copies stay
     * until Empty or retention removes them.
     */
    public function testTheUndoRecordsGoToTheMainDatabaseAndAPurgeKeepsOnlyTheCopies(): void
    {
        $file = self::createStub(TaskRunFile::class);
        $file->method('getMediaFileId')->willReturn(10);
        $file->method('getRealPath')->willReturn('/media/old.mkv');
        $file->method('getItemDataValue')->willReturnCallback(static fn(string $key): ?array => match ($key) {
            '__trash_files' => [['role' => 'extracted_subtitle', 'filename' => '/media/.trash/task/old.en.srt', 'track' => 2]],
            \App\Tasks\TrackEdit\TrackPropertyRevert::ITEM_KEY => ['tracks' => []],
            default => null,
        });

        self::assertTrue($this->history->add($file, 'evaluated', 11, null, true, true, '{"summary":"Edited"}')->isSuccess());

        self::assertSame(
            [10, 1, 'scan', 'extracted_subtitle', '/media/.trash/task/old.en.srt', 2],
            array_values((array) $this->db->querySingle('SELECT media_file_id, job_id, task_key, role, trash_path, track FROM task_trash_copies', true)),
        );
        self::assertSame(
            [10, 11, 1, '{"tracks":[]}'],
            array_values((array) $this->db->querySingle('SELECT media_file_id, output_media_file_id, job_id, revert_json FROM task_track_reverts', true)),
        );

        self::assertTrue($this->history->deleteJobFilesByMediaFileIds([11])->isSuccess());

        self::assertSame([1, 0], [
            $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'),
            $this->db->querySingle('SELECT COUNT(*) FROM task_track_reverts'),
        ]);
    }

    /** Batched writes clear an old effect, keep a produced file, and keep each entry's fields separate. */
    public function testBatchHistoryClearsStaleEffectAndKeepsEntryIdentity(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO runtime.job_files
            (id, job_id, media_file_id, new_media_file_id, effect, matched, report_json, created_at)
            VALUES (50, 1, 10, 11, 'changed', 1, '{}', '2000-01-01 00:00:00')");
        $this->listFile(1, 1, 10, 2, 50);
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status, job_id) VALUES ('scan', 10, 'failed', 2)");
        $written = $this->history->addResolvedBatch([
            ['mediaFileId' => 0, 'status' => 'evaluated', 'writeHistory' => true],
            ['mediaFileId' => 10, 'status' => '  evaluated  ', 'writeHistory' => true, 'matched' => false, 'report' => '{"summary":"Fresh"}'],
            ['mediaFileId' => 1, 'status' => '  ', 'writeHistory' => true, 'matched' => true, 'report' => '{"summary":"One"}'],
            ['mediaFileId' => 11, 'status' => 'evaluated', 'writeHistory' => true],
            ['mediaFileId' => 0, 'status' => 'evaluated', 'writeHistory' => true],
        ]);

        self::assertTrue($written->isSuccess());
        $ids = $written->getValue();
        self::assertFalse($ids[0]);
        self::assertSame(50, $ids[1]);
        self::assertIsInt($ids[2]);
        self::assertGreaterThan(50, $ids[2]);
        self::assertSame(0, $ids[3], 'An unchanged file with no report keeps no job_files row.');
        self::assertFalse($ids[4]);
        // The produced file a run already recorded stays on the row.
        foreach ([10 => ['evaluated', 0, null, 11], 1 => ['completed', 1, '{"summary":"One"}', null]] as $id => [$status, $matched, $report, $produced]) {
            $row = $this->db->querySingle('SELECT * FROM runtime.job_files WHERE media_file_id = ' . $id, true);
            self::assertIsArray($row);
            self::assertSame([$status, $matched, $report, 1, null, $produced], [
                $row['status'], $row['matched'], $row['report_json'], $row['job_id'],
                $row['effect'], $row['new_media_file_id'],
            ]);
            self::assertSame($row['created_at'], $row['resolved_at']);
            self::assertNotSame('2000-01-01 00:00:00', $row['created_at']);
        }
        self::assertSame('1:10:3:Fresh,2:1:2:,3:11:3:', $this->db->querySingle(
            "SELECT group_concat(seq || ':' || media_file_id || ':' || state || ':' || COALESCE(summary, '')) FROM (
                SELECT l.seq, l.media_file_id, l.state, r.summary FROM runtime.job_listed_files l
                LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
                WHERE l.job_id = 1 ORDER BY l.seq)",
        ));
        foreach ([10, 1, 11] as $id) {
            self::assertSame(1, $this->db->querySingle("SELECT job_id FROM task_processed_files WHERE task_key = 'scan' AND media_file_id = " . $id));
        }
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'));
    }

    /** Deleting run history keeps other tasks, processed-file memory, change events and the source's place in its run. */
    public function testDeleteKeepsOtherTasksAndDurableRecords(): void
    {
        self::assertSame('success', $this->history->add($this->file(10), 'changed', 11)->getStatus()->value);
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status) VALUES (2, 10, 'failed')");
        $this->listFile(2, 1, 10, 5, (int) $this->db->lastInsertRowID());
        self::assertSame('success', $this->history->delete($this->file(11))->getStatus()->value);

        self::assertSame(2, $this->db->querySingle('SELECT job_id FROM runtime.job_files'));
        self::assertSame('1:,2:2', $this->db->querySingle(
            "SELECT group_concat(job_id || ':' || COALESCE(job_file_id, '')) FROM (SELECT * FROM runtime.job_listed_files ORDER BY job_id)",
        ));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'));
        self::assertSame(['success', true], $this->outcome($this->history->wasProcessedBefore(10, 'scan')));
    }

    /** Processed sets include id one while path maps omit an empty live path. */
    public function testProcessedIdOneAndEmptyPath(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)");
        $this->db->exec("UPDATE media_files SET file_path = '' WHERE id = 10");
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES ('scan', 1, 'evaluated'), ('scan', 10, 'evaluated')");
        self::assertSame(['success', [1 => true, 10 => true]], $this->outcome($this->history->fetchProcessedFileIdSet('scan')));
        self::assertSame(['success', ['/one.mkv' => 1]], $this->outcome($this->history->fetchProcessedFilePathMap('scan')));
    }

    public function testStatusUpdateKeepsOtherHistoryRows(): void
    {
        $this->listFile(1, 1, 10);
        $this->listFile(1, 2, 11);
        self::assertSame('success', $this->history->update($this->file(10), ['status' => 'evaluated'])->getStatus()->value);
        self::assertSame([3, 0], [$this->listState(10), $this->listState(11)]);
    }

    public function testCurrentTaskKeyReadsTrimmedEnvironmentAtEveryCall(): void
    {
        putenv('TASK_ID=  next-task  ');
        self::assertSame('next-task', $this->history->currentTaskKey());
        putenv('TASK_ID=   ');
        self::assertSame('', $this->history->currentTaskKey());
        putenv('TASK_ID');
        self::assertSame('', $this->history->currentTaskKey());
    }

    /** Creates a file identity without filesystem access. */
    private function file(int $id): TaskRunFile
    {
        $file = self::createStub(TaskRunFile::class);
        $file->method('getMediaFileId')->willReturn($id);
        $file->method('getItemDataValue')->willReturn(null);
        return $file;
    }

    /** Lists a file in a run at a position, with a state and an optional job_files row. */
    private function listFile(int $jobId, int $seq, int $mediaFileId, int $state = 0, ?int $jobFileId = null): void
    {
        $this->db->exec(sprintf(
            'INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id) VALUES (%d, %d, %d, %d, %s)',
            $jobId,
            $seq,
            $mediaFileId,
            $state,
            $jobFileId === null ? 'NULL' : (string) $jobFileId,
        ));
    }

    /** The state run 1 lists a file in, or null when it does not list it. */
    private function listState(int $mediaFileId): mixed
    {
        return $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 1 AND media_file_id = ' . $mediaFileId);
    }
}
