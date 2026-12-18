<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of the defaults a run used, in `job_settings`, which goes with its job.
 */
final class JobSettingsRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $library;
    private SqliteConnection $db;
    private JobSettingsRepository $repository;

    protected function setUp(): void
    {
        $tempDir = $this->createTemporaryDirectory('jobsettings');
        $logger = self::createStub(LoggerInterface::class);

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($tempDir);
        $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $logger,
            new RuntimeDatabase($logger, $tempDir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();
        self::assertTrue($this->db->exec("INSERT INTO jobs (id, task_key) VALUES (7, '" . TaskKeys::of(CleanSubtitleFiles::class) . "')"));

        $this->repository = new JobSettingsRepository($this->library, new SqliteRunnerFactory(), $logger, new TaskRegistry());
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    public function testARecordReadsBackWithItsSources(): void
    {
        self::assertTrue($this->repository->record(7, [
            'languages'            => ['value' => ['en', 'und'], 'source' => RunSettingSource::Task],
            'ask_connections_to_rescan' => ['value' => true, 'source' => RunSettingSource::Settings],
            'delay_seconds'                => ['value' => 30, 'source' => RunSettingSource::Settings],
        ])->isSuccess());

        $read = $this->repository->forJob(7);

        self::assertTrue($read->isSuccess());
        self::assertSame([
            'languages'            => ['value' => ['en', 'und'], 'source' => RunSettingSource::Task],
            'ask_connections_to_rescan' => ['value' => true, 'source' => RunSettingSource::Settings],
            'delay_seconds'                => ['value' => 30, 'source' => RunSettingSource::Settings],
        ], $read->getValue());
    }

    /** A worker that runs the job again writes the record again rather than failing. */
    public function testASecondRecordReplacesTheFirst(): void
    {
        self::assertTrue($this->repository->record(7, ['delay_seconds' => ['value' => 30, 'source' => RunSettingSource::Settings]])->isSuccess());
        self::assertTrue($this->repository->record(7, ['delay_seconds' => ['value' => 10, 'source' => RunSettingSource::Task]])->isSuccess());

        self::assertSame(['delay_seconds' => ['value' => 10, 'source' => RunSettingSource::Task]], $this->repository->forJob(7)->getValue());
    }

    public function testARunWithoutARecordReadsAsEmpty(): void
    {
        $read = $this->repository->forJob(99);

        self::assertTrue($read->isSuccess());
        self::assertSame([], $read->getValue());
    }

    /** The record lives beside its job and is deleted with it, so no sweep is needed. */
    public function testTheRecordGoesWithItsJob(): void
    {
        self::assertTrue($this->repository->record(7, ['delay_seconds' => ['value' => 30, 'source' => RunSettingSource::Settings]])->isSuccess());

        self::assertTrue($this->db->exec('DELETE FROM jobs WHERE id = 7'));

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM job_settings'));
    }

    /** A record for a job that does not exist is refused rather than stored with no owner. */
    /** Invalid stored settings are omitted while null remains a valid recorded value. */
    public function testMalformedSettingsDoNotReplaceValidDefaults(): void
    {
        $this->db->exec("INSERT INTO job_settings (job_id, settings_json) VALUES (7,
            '{\"missing_value\":{\"source\":\"task\"},\"missing_source\":{\"value\":1},\"unknown_source\":{\"value\":2,\"source\":\"unknown\"},\"scalar\":3,\"valid\":{\"value\":null,\"source\":\"task\"}}')");
        $result = $this->repository->forJob(7);

        self::assertTrue($result->isSuccess());
        self::assertSame(['valid' => ['value' => null, 'source' => RunSettingSource::Task]], $result->getValue());
    }

    public function testARecordForAMissingJobFails(): void
    {
        self::assertTrue($this->repository->record(8, ['delay_seconds' => ['value' => 30, 'source' => RunSettingSource::Settings]])->isFailure());
    }
}
