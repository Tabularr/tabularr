<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Manage\UnfinishedUploadRuns;
use App\Tasks\User\Manage\UploadFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredRuns;

/**
 * The uploads whose run has not ended, which the orphan sweeper keeps whatever the age of their
 * staging files, read from the `jobs` table as the app stores them.
 */
final class UnfinishedUploadRunsTest extends TestCase
{
    private SqliteConnection $db;
    private UnfinishedUploadRuns $runs;
    private string $uploadKey;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $registry = new TaskRegistry();
        $this->uploadKey = $registry->keyFor(UploadFiles::class);
        $jobs = new TaskJobRepository(new SystemMonotonicClock(), $main, new SqliteRunnerFactory(), $logger, taskRegistry: $registry, resultHandler: new ResultHandler($logger));
        $this->runs = new UnfinishedUploadRuns($jobs, $registry);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A queued upload is the case the answer exists for, because its browser sends every byte
     * before the run starts, and a run being canceled still owns its files. An ended run, and a
     * run of another task, name no upload.
     */
    public function testNamesTheUploadsOfEveryRunThatHasNotEnded(): void
    {
        $this->job($this->uploadKey, 'queued', 'aaaaaaaaaaaaaaaa');
        $this->job($this->uploadKey, 'running', 'bbbbbbbbbbbbbbbb');
        $this->job($this->uploadKey, 'cancel_requested', 'cccccccccccccccc');
        $this->job($this->uploadKey, 'failed', 'dddddddddddddddd');
        $this->job($this->uploadKey, 'completed', 'eeeeeeeeeeeeeeee');
        $this->job($this->uploadKey, 'canceled', 'ffffffffffffffff');
        $this->job('system-test', 'queued', '1111111111111111');

        $ids = $this->runs->stagingIds();

        self::assertTrue($ids->isSuccess());
        self::assertSame(['aaaaaaaaaaaaaaaa' => true, 'bbbbbbbbbbbbbbbb' => true, 'cccccccccccccccc' => true], $ids->getValue());
    }

    /** A run whose staging id cannot be read makes the answer a failure, so a sweep keeps every upload. */
    public function testAPlanThatDoesNotValidateFailsTheAnswer(): void
    {
        $this->job($this->uploadKey, 'queued', 'aaaaaaaaaaaaaaaa');
        $this->job($this->uploadKey, 'queued', '../../etc');

        self::assertTrue($this->runs->stagingIds()->isFailure());
    }

    private function job(string $taskKey, string $status, string $stagingId): void
    {
        $plan = json_encode([
            'version'         => 1,
            'staging_id'      => $stagingId,
            'destination_dir' => '/media/Uploads',
            'entries'         => [['name' => 'a.mkv', 'path' => '/media/Uploads/a.mkv', 'size' => 10, 'mtime' => null]],
        ], JSON_THROW_ON_ERROR);
        StoredRuns::open($this->db);
        $statement = $this->db->prepare('INSERT INTO stored_runs (task_key, status, plan_json) VALUES (:task_key, :status, :plan_json)');
        self::assertNotFalse($statement);
        $statement->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $statement->bindValue(':status', $status, SQLITE3_TEXT);
        $statement->bindValue(':plan_json', $plan, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }
}
