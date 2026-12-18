<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskRegistry;

/**
 * The option values a run took from a default, kept in `job_settings` so the task monitor
 * can say what an old run used after the defaults have changed, and a staged output's Accept
 * runs with what its staging run used.
 *
 * The worker writes a run's record once, after its options are applied. The record goes
 * with its job. A run started before the table existed has none, and reads as an empty
 * record.
 */
class JobSettingsRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly TaskRegistry    $taskRegistry,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * @param array<string, array{value: mixed, source: RunSettingSource}> $settings
     * @return Result<null>
     */
    public function record(int $jobId, array $settings): Result
    {
        $stored = [];
        foreach ($settings as $key => $setting) {
            $stored[$key] = ['value' => $setting['value'], 'source' => $setting['source']->value];
        }

        $stmt = $this->db->prepare(
            'INSERT INTO job_settings (job_id, settings_json) VALUES (:job_id, :settings_json)
             ON CONFLICT(job_id) DO UPDATE SET settings_json = excluded.settings_json',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the run settings write: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $settingsJson = Json::encodeValue($stored);
        if ($settingsJson === null) {
            return Result::invalidJsonFailure('Could not encode settings_json as JSON: ' . json_last_error_msg());
        }

        $stmt->bindValue(':settings_json', $settingsJson, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'JobSettingsRepository record') === false) {
            return Result::databaseFailure('Failed to record the settings of task run #' . $jobId . ': ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Run settings recorded for job #' . $jobId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * A run's record, keyed by option key. It is empty for a run that has none.
     *
     * @return Result<array<string, array{value: mixed, source: RunSettingSource}>>
     */
    public function forJob(int $jobId): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchOne(
            'SELECT s.settings_json, j.task_key FROM job_settings s LEFT JOIN jobs j ON j.id = s.job_id WHERE s.job_id = :job_id',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'forJob',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $settings = [];
        $row = $fetched->getValue();
        $settingsJson = Cast::toString($row['settings_json'] ?? '');
        $stored = trim($settingsJson) === '' ? [] : Json::decodeValue($settingsJson, $jsonError);
        if (!is_array($stored) || array_filter(array_keys($stored), is_int(...)) !== []) {
            $this->logger->warning(StoredJsonProblem::row('job_settings', 'settings_json', $jobId, $jsonError ?? 'Expected an array or object.', 'no settings'), LogCategory::forClass(self::class));
            $stored = [];
        }
        // A run records its defaults under the names its options had then, so they are read under
        // the names they have now.
        $stored = SavedTaskOptions::recordedDefaults($this->taskRegistry->get(Cast::toString($row['task_key'] ?? '')), Cast::toStringKeyedArray($stored));
        foreach ($stored as $key => $setting) {
            $source = is_array($setting) ? RunSettingSource::tryFrom(Cast::toString($setting['source'] ?? '')) : null;
            if ($source === null || !array_key_exists('value', $setting)) {
                continue;
            }
            $settings[$key] = ['value' => $setting['value'], 'source' => $source];
        }

        /** @var Result<array<string, array{value: mixed, source: RunSettingSource}>> $result */
        $result = Result::successWithArray($settings, 'Run settings read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        return $result;
    }
}
