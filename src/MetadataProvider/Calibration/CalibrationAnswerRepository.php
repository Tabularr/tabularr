<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * `runtime.metadataprovider_calibration_answers`, the matcher calibration's record of each
 * provider answer, keyed by provider type and request.
 *
 * A rescore answers its searches from this table alone, so changing a weight costs no search. An answer older than
 * {@see SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS} is never read, and the next run or the
 * daily Maintenance deletes it, because TMDB's terms forbid keeping its data longer than six
 * months.
 */
class CalibrationAnswerRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The recorded answers of the given requests that are still fresh, keyed by request.
     *
     * @param list<string> $requestKeys
     * @return Result<array<string, string>>
     */
    public function answers(string $provider, array $requestKeys): Result
    {
        $out = [];
        $freshSince = self::freshSince();
        foreach (array_chunk(array_values(array_unique($requestKeys)), 400) as $chunk) {
            $in = SqlFragment::inList('request_key', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT request_key, answer_json FROM "runtime"."metadataprovider_calibration_answers"
                  WHERE provider = :provider AND fetched_at >= :fresh AND ' . $in->sql,
                [':provider' => [$provider, SQLITE3_TEXT], ':fresh' => [$freshSince, SQLITE3_TEXT], ...$in->bindings],
                'calibration answers',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::string($row['request_key'] ?? null)] = RowCast::string($row['answer_json'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Calibration answers read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records answers, replacing any recorded under the same request.
     *
     * @param array<string, string> $answers JSON by request key.
     * @return Result<null>
     */
    public function record(string $provider, array $answers): Result
    {
        $now = DbClock::now();
        foreach (array_chunk($answers, 200, true) as $chunk) {
            $values = [];
            $bindings = [':provider' => [$provider, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]];
            $index = 0;
            foreach ($chunk as $key => $json) {
                $values[] = '(:provider, :k' . $index . ', :a' . $index . ', :now)';
                $bindings[':k' . $index] = [(string) $key, SQLITE3_TEXT];
                $bindings[':a' . $index] = [$json, SQLITE3_TEXT];
                $index++;
            }
            $written = $this->runner->execute(
                /* sql-identifier: the VALUES list is placeholders built above */
                'INSERT OR REPLACE INTO "runtime"."metadataprovider_calibration_answers" (provider, request_key, answer_json, fetched_at) VALUES '
                . implode(', ', $values),
                $bindings,
                'record calibration answers',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Calibration answers recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the answers past the keep limit.
     *
     * @return Result<null>
     */
    public function deleteExpired(): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_calibration_answers" WHERE fetched_at < :fresh',
            [':fresh' => [self::freshSince(), SQLITE3_TEXT]],
            'delete expired calibration answers',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        /** @var Result<null> */
        return Result::success('Expired calibration answers deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The instant before which a recorded answer is past the keep limit. */
    private static function freshSince(): string
    {
        return DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86400);
    }
}
