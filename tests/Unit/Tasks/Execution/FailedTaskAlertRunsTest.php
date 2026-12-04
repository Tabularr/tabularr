<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\FailedTaskAlertRuns;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\HealthDismissReview;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The runs a task failure item counts are the runs its dismissal reviews, and no others.
 */
final class FailedTaskAlertRunsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private TaskJobRepository $jobs;
    private InMemoryNoticeRepository $notices;

    protected function setUp(): void
    {
        $dbPath = $this->createTemporaryDirectory('alert-runs') . '/library.db';
        $this->db = new SqliteConnection($dbPath);
        $this->db->enableExceptions(true);
        $this->db->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, status TEXT NOT NULL,
            failure_cause TEXT, reviewed_at TEXT, review_source TEXT,
            updated_at TEXT NOT NULL DEFAULT '2026-10-17 09:00:00'
        )");
        $this->db->exec("CREATE INDEX idx_jobs_unreviewed_errors ON jobs(id) WHERE status IN ('failed', 'completed_with_errors') AND reviewed_at IS NULL");

        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($dbPath);
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), );
        $this->notices = new InMemoryNoticeRepository();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Above the cursor, at or below the rendered fingerprint, the item's cause, unreviewed. */
    public function testReviewMarksExactlyTheRunsTheItemCountedWithTheHealthSource(): void
    {
        $this->notices->seed(NoticeKind::Health, FailedTaskHealthCheck::KEY, '10');
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES
            (10, 'dismissed-before', 'failed'),
            (20, 'counted', 'failed'),
            (25, 'clean', 'completed'),
            (30, 'counted', 'completed_with_errors'),
            (60, 'failed-after-render', 'failed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, failure_cause) VALUES (35, 'offline', 'failed', 'internet')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, reviewed_at, review_source) VALUES (40, 'seen', 'failed', '2026-10-16 08:00:00', 'manual')");

        $runs = $this->runs();
        self::assertSame([20, 30], $runs->runIds(FailedTaskHealthCheck::KEY, 50)->getValue());

        $result = $runs->review(FailedTaskHealthCheck::KEY, 50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame([
            10 => null,
            20 => 'health',
            25 => null,
            30 => 'health',
            35 => null,
            40 => 'manual',
            60 => null,
        ], $this->sources());
        self::assertSame('2026-10-16 08:00:00', $this->db->querySingle('SELECT reviewed_at FROM jobs WHERE id = 40'));
        self::assertSame([60], $runs->runIds(FailedTaskHealthCheck::KEY, 60)->getValue());
    }

    /** The internet item has its own cursor and reviews only the runs the internet failed. */
    public function testTheInternetItemReviewsOnlyItsOwnRuns(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (20, 'local', 'failed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, failure_cause) VALUES (30, 'offline', 'failed', 'internet')");

        self::assertSame(1, $this->runs()->review(FailedTaskHealthCheck::INTERNET_KEY, 30)->getValue());
        self::assertSame([20 => null, 30 => 'health'], $this->sources());
    }

    public function testAnotherHealthItemCountsNoRuns(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (20, 'local', 'failed')");
        $runs = $this->runs();

        self::assertFalse($runs->covers('tool.ffmpeg'));
        self::assertTrue($runs->covers(FailedTaskHealthCheck::KEY));
        self::assertTrue($runs->covers(FailedTaskHealthCheck::INTERNET_KEY));
        self::assertSame([], $runs->runIds('tool.ffmpeg', 20)->getValue());
        self::assertSame(0, $runs->review('tool.ffmpeg', 20)->getValue());
        self::assertSame([20 => null], $this->sources());
    }

    /** An unknown stored value reads as Ask, so a hand-edited row never reviews runs on its own. */
    public function testTheStoredChoiceReadsAskForAnUnknownValue(): void
    {
        self::assertSame(HealthDismissReview::Review, $this->runs('review')->storedChoice());
        self::assertSame(HealthDismissReview::Keep, $this->runs(' keep ')->storedChoice());
        self::assertSame(HealthDismissReview::Ask, $this->runs('ask')->storedChoice());
        self::assertSame(HealthDismissReview::Ask, $this->runs('always')->storedChoice());
    }

    public function testRememberStoresTheChoiceUnderTheSettingKey(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('upsertRaw')
            ->with('tasks.health_dismiss_review', 'review')
            ->willReturn(Result::successWithBool(true, 'Saved', LogLevel::Debug));

        self::assertTrue(self::assertSucceeded($this->runs('ask', $settings)->remember(HealthDismissReview::Review)));
    }

    private function runs(string $stored = 'ask', ?AppSettingsRepository $settings = null): FailedTaskAlertRuns
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === FailedTaskAlertRuns::SETTING_KEY ? $stored : '',
        );

        return new FailedTaskAlertRuns(
            $this->jobs,
            $this->notices,
            $config,
            $settings ?? self::createStub(AppSettingsRepository::class),
        );
    }

    /** @return array<int, string|null> The review source of every run, by id. */
    private function sources(): array
    {
        $sources = [];
        $rows = $this->db->query('SELECT id, review_source FROM jobs ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $sources[RowCast::int($row['id'] ?? 0)] = RowCast::nullableString($row['review_source'] ?? null);
        }

        return $sources;
    }
}
