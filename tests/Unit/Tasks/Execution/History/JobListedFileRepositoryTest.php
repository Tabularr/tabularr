<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobFileResult;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The narrow list keeps a run's order, interns its reasons and keeps detail rows only for the
 * files TASK_FILE_REPORTS.md "The run's file list" names.
 */
final class JobListedFileRepositoryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private MainDatabase $main;
    private JobListedFileRepository $list;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('job-file-list');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->main = $main;
        $this->db = $main->getDb();
        self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->db));
        self::assertTrue($this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL)'));
        $this->list = new JobListedFileRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testSeedingListsFilesInTheGivenOrderAndAppendsLaterOnes(): void
    {
        self::assertSame(3, self::assertSucceeded($this->list->seed(7, [
            ['mediaFileId' => 30, 'path' => '/tv/a.mkv'],
            ['mediaFileId' => 0, 'path' => '/tv/b.mkv'],
            ['mediaFileId' => 10, 'path' => '/tv/c.mkv'],
        ])));
        self::assertSame(1, self::assertSucceeded($this->list->seed(7, [
            ['mediaFileId' => 10, 'path' => '/tv/c.mkv'],
            ['mediaFileId' => 0, 'path' => '/tv/b.mkv'],
            ['mediaFileId' => 20, 'path' => '/tv/d.mkv'],
        ])));
        self::assertSame(1, self::assertSucceeded($this->list->seed(8, [['mediaFileId' => 10, 'path' => '/tv/c.mkv']])));

        self::assertSame([[1, 30, null], [2, 0, 1], [3, 10, null], [4, 20, null]], $this->rows(
            'SELECT seq, media_file_id, job_file_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq',
        ));
        self::assertSame([[1, 7, 0, '/tv/b.mkv', 'queued']], $this->rows('SELECT id, job_id, media_file_id, file_path, status FROM runtime.job_files'));
    }

    public function testANoOpWithOneSentenceKeepsAReasonAndNoDetailRow(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => ''], ['mediaFileId' => 12, 'path' => '']]));
        $ass = FileReport::summary('No ASS subtitle track')->toJson();

        $ids = self::assertSucceeded($this->list->resolveAll(7, [
            new JobFileResult(10, 'evaluated', matched: false, reportJson: $ass),
            new JobFileResult(11, 'skipped', reportJson: FileReport::summary(FileReport::REASON_PROCESSED)->toJson()),
            new JobFileResult(12, 'evaluated', matched: false, reportJson: $ass),
        ]));

        self::assertSame([0, 0, 0], $ids);
        self::assertSame([[1, 3, 1], [2, 4, 2], [3, 3, 1]], $this->rows('SELECT seq, state, reason_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame([[1, 'No ASS subtitle track'], [2, 'Already processed by this task']], $this->rows('SELECT reason_id, summary FROM runtime.job_file_reasons WHERE job_id = 7 ORDER BY reason_id'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files'));

        self::assertSame(0, self::assertSucceeded($this->list->resolve(7, new JobFileResult(12, 'skipped', reportJson: $ass))));
        self::assertSame(1, $this->db->querySingle('SELECT reason_id FROM runtime.job_listed_files WHERE job_id = 7 AND seq = 3'), 'A later call finds the stored reason.');
    }

    public function testAResultWithSomethingToSayKeepsADetailRow(): void
    {
        self::assertSucceeded($this->list->seed(7, array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], range(10, 17))));
        $detailed = FileReport::summary('2 subtitles need no fix')->withDetail(\App\Tasks\Batch\Results\FileReportDetail::output('kept'))->toJson();

        $ids = self::assertSucceeded($this->list->resolveAll(7, [
            new JobFileResult(10, 'evaluated', JobFileEffect::Changed, reportJson: FileReport::summary('Converted')->toJson(), newMediaFileId: 99),
            new JobFileResult(11, 'failed', reportJson: FileReport::summary('Could not read the subtitle tracks')->toJson()),
            new JobFileResult(12, 'evaluated', JobFileEffect::Staged),
            new JobFileResult(13, 'evaluated', matched: false, reportJson: $detailed),
            new JobFileResult(14, 'evaluated', matched: false, reportJson: FileReport::summary('No change')->toJson(), keepDetail: true),
            new JobFileResult(15, 'evaluated', matched: false),
            new JobFileResult(16, 'skipped', JobFileEffect::Deferred, reportJson: FileReport::summary('Deferred: Tdarr has it queued')->toJson()),
            new JobFileResult(17, 'skipped', reportJson: FileReport::summary('Rejected in Staged Files')->withCode(FileReport::CODE_REJECTED)->toJson()),
        ]));

        // A no-op with nothing to say, file 15, keeps no detail row.
        self::assertSame([1, 2, 3, 4, 5, 0, 6, 7], array_values($ids));
        self::assertSame(
            [[1, 2, null, 1], [2, 5, null, 2], [3, 6, null, 3], [4, 3, null, 4], [5, 3, 1, 5], [6, 3, null, null], [7, 4, 2, 6], [8, 4, null, 7]],
            $this->rows('SELECT seq, state, reason_id, job_file_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'),
        );
        self::assertSame(99, $this->db->querySingle('SELECT new_media_file_id FROM runtime.job_files WHERE id = 1'));
        self::assertSame($detailed, $this->db->querySingle('SELECT report_json FROM runtime.job_files WHERE id = 4'));
        self::assertNull($this->db->querySingle('SELECT report_json FROM runtime.job_files WHERE id = 5'), 'A sentence is a reason even on a kept row.');
        self::assertSame('deferred', $this->db->querySingle('SELECT effect FROM runtime.job_files WHERE id = 6'));
    }

    /**
     * A row that stands for a whole title keeps its report whole, even when it says only one
     * sentence, because a reason holds the sentence alone and the monitor would name the row
     * after its first file again.
     */
    public function testAReportNamingItsTitleKeepsADetailRow(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => '']]));
        $report = FileReport::summary('The folder already matches Sonarr')->withSubject('Severance (2022)')->toJson();

        self::assertSame(1, self::assertSucceeded($this->list->resolve(7, new JobFileResult(10, 'evaluated', matched: false, reportJson: $report))));
        self::assertSame($report, $this->db->querySingle('SELECT report_json FROM runtime.job_files WHERE id = 1'));
        self::assertNull($this->db->querySingle('SELECT reason_id FROM runtime.job_listed_files WHERE job_id = 7'));
    }

    public function testAnUnlistedFileIsAppendedAndAPathIsFoundByItsDetailRow(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 0, 'path' => '/tv/new.mkv']]));

        self::assertSame(1, self::assertSucceeded($this->list->resolve(7, new JobFileResult(0, 'skipped', reportJson: FileReport::summary('Hidden file')->toJson(), path: '/tv/new.mkv'))));
        self::assertSame(2, self::assertSucceeded($this->list->resolve(7, new JobFileResult(40, 'failed'))));

        self::assertSame([[1, 0, 4, 1, 1], [2, 40, 5, null, 2]], $this->rows('SELECT seq, media_file_id, state, reason_id, job_file_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame([[1, 'skipped', null], [2, 'failed', null]], $this->rows('SELECT id, status, report_json FROM runtime.job_files ORDER BY id'));
    }

    /**
     * A run that constructs nothing for a file knows its path alone, and the run lists the file
     * by its id. The newest row of the path the run lists is the file.
     */
    public function testAPathResultTakesTheRowItsFileIsListedOn(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path) VALUES (9, '/tv/a.mkv'), (10, '/tv/a.mkv'), (11, 'D:/tv/b.mkv'), (12, '/tv/a.mkv')"));
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => '/tv/a.mkv'], ['mediaFileId' => 11, 'path' => 'D:/tv/b.mkv']]));
        self::assertSucceeded($this->list->seed(8, [['mediaFileId' => 12, 'path' => '/tv/a.mkv']]));
        $notReached = FileReport::summary(FileReport::REASON_RUN_TIME_LIMIT)->toJson();

        self::assertSame(0, self::assertSucceeded($this->list->resolve(7, new JobFileResult(0, 'skipped', reportJson: $notReached, path: '/tv/a.mkv'))));
        self::assertSame(1, self::assertSucceeded($this->list->resolve(7, new JobFileResult(0, 'failed', path: 'D:\\tv\\b.mkv'))));

        self::assertSame([[1, 10, 4, 1, null], [2, 11, 5, null, 1]], $this->rows('SELECT seq, media_file_id, state, reason_id, job_file_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame([[11, null]], $this->rows('SELECT media_file_id, file_path FROM runtime.job_files'));
        self::assertSame([[12, 0]], $this->rows('SELECT media_file_id, state FROM runtime.job_listed_files WHERE job_id = 8'));
    }

    public function testADetailRowIsWrittenOnceForAListedFile(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => '']]));

        $first = self::assertSucceeded($this->list->detailRowId(7, 10));
        self::assertSame($first, self::assertSucceeded($this->list->detailRowId(7, 10)));
        self::assertSame(0, self::assertSucceeded($this->list->detailRowId(7, 11)), 'A file the run does not list gets no row.');
        self::assertSame([[$first, 'queued']], $this->rows('SELECT id, status FROM runtime.job_files'));

        self::assertSucceeded($this->list->resolve(7, new JobFileResult(10, 'evaluated', matched: false)));
        self::assertSame([[$first, 'evaluated']], $this->rows('SELECT id, status FROM runtime.job_files'), 'Resolving updates the row it already has.');
    }

    public function testUnreachedFilesBecomeSkippedWithTheGivenReason(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => ''], ['mediaFileId' => 0, 'path' => '/tv/x.mkv']]));
        self::assertSucceeded($this->list->resolve(7, new JobFileResult(10, 'evaluated', JobFileEffect::Changed)));
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 1 WHERE job_id = 7 AND seq = 2');

        self::assertSame(2, self::assertSucceeded($this->list->resolveUnreached(7, 'Not reached before the run was canceled')));

        self::assertSame([[1, 2, null], [2, 4, 1], [3, 4, 1]], $this->rows('SELECT seq, state, reason_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame('skipped', $this->db->querySingle("SELECT status FROM runtime.job_files WHERE file_path = '/tv/x.mkv'"));
        self::assertSame(0, self::assertSucceeded($this->list->resolveUnreached(7, null)));
    }

    /**
     * A run that ends while it holds a title folder leaves the list of the files it was given: the
     * folder and the files the claim alone listed, with a status no other row has, are none of them.
     */
    public function testWhatAClaimListedIsNoFileOfAnEndedRun(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 0, 'path' => '/tv/x.mkv']]));
        foreach ([3 => '/tv/Show', 4 => '/tv/Show/.tmp/x.mp4'] as $seq => $path) {
            $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, status, created_at) VALUES (7, 0, '$path', 'processing', '2026-12-15 00:00:00')");
            $this->db->exec("INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id) VALUES (7, $seq, 0, 1, (SELECT id FROM runtime.job_files WHERE file_path = '$path'))");
        }

        self::assertSame(2, self::assertSucceeded($this->list->resolveUnreached(7, JobListedFileRepository::CANCELED_REASON)));

        self::assertSame([[1, 4], [2, 4]], $this->rows('SELECT seq, state FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame([['/tv/x.mkv']], $this->rows('SELECT file_path FROM runtime.job_files WHERE job_id = 7'));
    }

    /**
     * The sweep of a canceled run removes what a claim listed by reading the run's own path rows,
     * so the query plan auditor finds nothing in it and a person who stops a run in a console with
     * Ctrl+C reads no notice of it, while another run's claimed rows stay.
     */
    public function testTheSweepOfWhatAClaimListedReadsOnlyTheRunsOwnRows(): void
    {
        $logger = new SpyLogger();
        $this->db->setAuditor(new QueryPlanAuditor($logger));
        foreach ([7, 8] as $jobId) {
            self::assertSucceeded($this->list->seed($jobId, [['mediaFileId' => 10, 'path' => '']]));
            $path = '/tv/Show ' . $jobId;
            $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, status, created_at) VALUES ($jobId, 0, '$path', 'processing', '2026-12-22 00:00:00')");
            $this->db->exec("INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id) VALUES ($jobId, 2, 0, 1, (SELECT id FROM runtime.job_files WHERE file_path = '$path'))");
        }

        self::assertSame(1, self::assertSucceeded($this->list->resolveUnreached(7, JobListedFileRepository::CANCELED_REASON, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON)));

        self::assertSame([], $logger->messagesAt(LogLevel::Notice));
        self::assertSame([[7, 1], [8, 1], [8, 2]], $this->rows('SELECT job_id, seq FROM runtime.job_listed_files ORDER BY job_id, seq'));
        self::assertSame([[8, '/tv/Show 8']], $this->rows('SELECT job_id, file_path FROM runtime.job_files ORDER BY job_id'));
    }

    /**
     * The Task Monitor's header counts the files a canceled run never reached apart from the files
     * it skipped, so a run canceled at a third does not read as done.
     */
    public function testTheFilesACanceledRunNeverReachedAreCountedApart(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => ''], ['mediaFileId' => 12, 'path' => ''], ['mediaFileId' => 13, 'path' => '']]));
        self::assertSucceeded($this->list->resolve(7, new JobFileResult(10, 'evaluated', JobFileEffect::Changed)));
        self::assertSucceeded($this->list->resolve(7, new JobFileResult(11, 'skipped', reportJson: FileReport::summary(FileReport::REASON_PROCESSED)->toJson())));
        self::assertSucceeded($this->list->resolveUnreached(7, JobListedFileRepository::CANCELED_REASON));
        $history = new TaskFileHistoryRepository($this->main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));

        self::assertSame(2, self::assertSucceeded($history->notReachedCountForJob(7)));
        self::assertSame(0, self::assertSucceeded($history->notReachedCountForJob(8)));
    }

    /**
     * A canceled run says of the file it was working on, the one in flight and any it held a claim
     * on, that it was canceled while it worked on it, and of the files it never reached that it
     * never reached them. The header counts each apart, and a run from before the second reason,
     * which gave every file the first, still counts its files as not reached.
     */
    public function testAFileACanceledRunWasWorkingOnSaysSo(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => ''], ['mediaFileId' => 12, 'path' => ''], ['mediaFileId' => 13, 'path' => ''], ['mediaFileId' => 14, 'path' => '']]));
        self::assertSucceeded($this->list->resolve(7, new JobFileResult(10, 'evaluated', JobFileEffect::Changed)));
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 1 WHERE job_id = 7 AND media_file_id = 12');

        self::assertSame(4, self::assertSucceeded($this->list->resolveUnreached(7, JobListedFileRepository::CANCELED_REASON, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, 11)));

        self::assertSame(
            [[10, null], [11, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON], [12, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON], [13, JobListedFileRepository::CANCELED_REASON], [14, JobListedFileRepository::CANCELED_REASON]],
            $this->rows('SELECT l.media_file_id, r.summary FROM runtime.job_listed_files l LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id WHERE l.job_id = 7 ORDER BY l.seq'),
        );
        $history = new TaskFileHistoryRepository($this->main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        self::assertSame(2, self::assertSucceeded($history->notReachedCountForJob(7)));
        self::assertSame(2, self::assertSucceeded($history->canceledWhileWorkingCountForJob(7)));

        self::assertSucceeded($this->list->seed(8, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => '']]));
        self::assertSucceeded($this->list->resolveUnreached(8, JobListedFileRepository::CANCELED_REASON));
        self::assertSame(2, self::assertSucceeded($history->notReachedCountForJob(8)));
        self::assertSame(0, self::assertSucceeded($history->canceledWhileWorkingCountForJob(8)));
    }

    public function testAPathTakesItsRegisteredIdUnlessTheRunListsThatIdAlready(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 0, 'path' => '/tv/a.mkv'], ['mediaFileId' => 0, 'path' => '/tv/b.mkv'], ['mediaFileId' => 20, 'path' => '']]));

        self::assertSame(1, self::assertSucceeded($this->list->rebindPath(7, '/tv/a.mkv', 10)));
        self::assertSame(0, self::assertSucceeded($this->list->rebindPath(7, '/tv/b.mkv', 20)));
        self::assertSame(0, self::assertSucceeded($this->list->rebindPath(7, '/tv/none.mkv', 30)));

        self::assertSame([[1, 10], [2, 0], [3, 20]], $this->rows('SELECT seq, media_file_id FROM runtime.job_listed_files WHERE job_id = 7 ORDER BY seq'));
        self::assertSame(10, $this->db->querySingle("SELECT media_file_id FROM runtime.job_files WHERE file_path = '/tv/a.mkv'"));
    }

    public function testCountsCoverEveryState(): void
    {
        self::assertSucceeded($this->list->seed(7, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => ''], ['mediaFileId' => 12, 'path' => '']]));
        self::assertSucceeded($this->list->resolveAll(7, [new JobFileResult(10, 'failed'), new JobFileResult(11, 'evaluated', JobFileEffect::Changed)]));

        $counts = self::assertSucceeded($this->list->countByState(7));

        self::assertSame([
            JobFileState::Queued->value => 1, JobFileState::Processing->value => 0, JobFileState::Changed->value => 1,
            JobFileState::Unchanged->value => 0, JobFileState::Skipped->value => 0, JobFileState::Failed->value => 1,
            JobFileState::Staged->value => 0,
        ], $counts);
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
        }
        $result->finalize();
        return $rows;
    }
}
