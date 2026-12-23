<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * `runtime.metadataprovider_calibration_runs` and `runtime.metadataprovider_calibration_results`,
 * the matcher calibration's runs and the graded row of each title under each name style.
 *
 * Nothing here reaches the main database, so a calibration writes no provider row, no match and
 * no review row.
 */
class CalibrationRunRepository
{
    /** The columns a result row writes, in order. */
    private const array RESULT_COLUMNS = [
        'run_id', 'style', 'media_title_id', 'kind', 'library_path', 'decade', 'language', 'folder_name',
        'query_name', 'query_year', 'truth_state', 'truth_id', 'moved_to', 'named_json', 'truth_title', 'truth_year', 'source_answer',
        'source_answer_id', 'answered', 'without_year', 'candidate_count', 'top_id', 'top_score', 'margin',
        'truth_rank', 'signal_tops_json', 'candidates_json', 'outcome', 'query_form',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Starts a run and answers its id.
     *
     * @param list<NameStyle> $styles
     * @return Result<int>
     */
    public function start(string $provider, CalibrationLevel $level, string $scope, array $styles, ?int $jobId): Result
    {
        $rows = $this->runner->executeReturning(
            'INSERT INTO "runtime"."metadataprovider_calibration_runs" (provider, level, scope, styles_json, job_id, state, started_at)
             VALUES (:provider, :level, :scope, :styles, :job, :state, :now) RETURNING id',
            [
                ':provider' => [$provider, SQLITE3_TEXT],
                ':level'    => [$level->value, SQLITE3_TEXT],
                ':scope'    => [$scope, SQLITE3_TEXT],
                ':styles'   => [Json::encodeValue(array_map(static fn(NameStyle $style): string => $style->value, $styles)) ?? '[]', SQLITE3_TEXT],
                ':job'      => [$jobId, $jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':state'    => [CalibrationRun::RUNNING, SQLITE3_TEXT],
                ':now'      => [DbClock::now(), SQLITE3_TEXT],
            ],
            'start a calibration run',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithInt(RowCast::int($rows->getValue()[0]['id'] ?? null), 'Calibration run started.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a run's end and its counts. Requests sent add up across a run and its rescores,
     * and the answers taken from the record are the latest scoring's own.
     *
     * @return Result<null>
     */
    public function finish(int $runId, string $state, int $titles, int $sent, int $recorded, int $missing): Result
    {
        return $this->update(
            'UPDATE "runtime"."metadataprovider_calibration_runs"
                SET state = :state, titles = :titles, sent = sent + :sent, recorded = :recorded, missing = :missing, finished_at = :now
              WHERE id = :id',
            [
                ':state'    => [$state, SQLITE3_TEXT],
                ':titles'   => [$titles, SQLITE3_INTEGER],
                ':sent'     => [$sent, SQLITE3_INTEGER],
                ':recorded' => [$recorded, SQLITE3_INTEGER],
                ':missing'  => [$missing, SQLITE3_INTEGER],
                ':now'      => [DbClock::now(), SQLITE3_TEXT],
                ':id'       => [$runId, SQLITE3_INTEGER],
            ],
            'finish a calibration run',
        );
    }

    /**
     * Stores the summary of a run's latest scoring.
     *
     * @param array<string, mixed> $summary
     * @return Result<null>
     */
    public function saveSummary(int $runId, array $summary): Result
    {
        $json = Json::encodeValue($summary);
        if ($json === null) {
            return Result::invalidArgumentFailure('The calibration summary of run ' . $runId . ' could not be encoded.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->update(
            'UPDATE "runtime"."metadataprovider_calibration_runs" SET summary_json = :summary, scored_at = :now WHERE id = :id',
            [':summary' => [$json, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$runId, SQLITE3_INTEGER]],
            'save a calibration summary',
        );
    }

    /** @return Result<?CalibrationRun> */
    public function run(int $runId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT * FROM "runtime"."metadataprovider_calibration_runs" WHERE id = :id',
            [':id' => [$runId, SQLITE3_INTEGER]],
            'calibration run',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithNullableObject($value === null ? null : CalibrationRun::fromRow($value), CalibrationRun::class, 'Calibration run read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every run started before the instant with its results, which hold the provider's
     * names and candidates.
     *
     * @return Result<null>
     */
    public function deleteStartedBefore(string $instant): Result
    {
        foreach ([
            'DELETE FROM "runtime"."metadataprovider_calibration_results"
              WHERE run_id IN (SELECT id FROM "runtime"."metadataprovider_calibration_runs" WHERE started_at < :instant)',
            'DELETE FROM "runtime"."metadataprovider_calibration_runs" WHERE started_at < :instant',
        ] as $sql) {
            $deleted = $this->runner->execute($sql, [':instant' => [$instant, SQLITE3_TEXT]], 'delete expired calibration runs', LogCategory::forClass(self::class));
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Expired calibration runs deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The latest runs, newest first, without their summaries.
     *
     * @return Result<list<CalibrationRun>>
     */
    public function latest(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, provider, level, scope, styles_json, job_id, state, titles, sent, recorded, missing, started_at, finished_at, scored_at
               FROM "runtime"."metadataprovider_calibration_runs" ORDER BY id DESC LIMIT :limit',
            [':limit' => [$limit, SQLITE3_INTEGER]],
            'latest calibration runs',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(CalibrationRun::fromRow(...), $rows->getValue()), 'Calibration runs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes result rows, replacing a title's earlier row under the same style.
     *
     * @param list<CalibrationResult> $results
     * @return Result<null>
     */
    public function writeResults(array $results): Result
    {
        foreach (array_chunk($results, 300) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $index => $result) {
                $placeholders = [];
                foreach (self::bindingsOf($result) as $column => $binding) {
                    $name = ':' . $column . '_' . $index;
                    $placeholders[] = $name;
                    $bindings[$name] = $binding;
                }
                $values[] = '(' . implode(', ', $placeholders) . ')';
            }
            $written = $this->runner->execute(
                /* sql-identifier: the column list is RESULT_COLUMNS and the VALUES list is placeholders built above */
                'INSERT OR REPLACE INTO "runtime"."metadataprovider_calibration_results" (' . implode(', ', self::RESULT_COLUMNS) . ') VALUES '
                . implode(', ', $values),
                $bindings,
                'write calibration results',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Calibration results written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles a run graded, for a rescore.
     *
     * @return Result<list<int>>
     */
    public function titleIds(int $runId): Result
    {
        $ids = $this->runner->fetchColumnList(
            /* bulk-read-allow: one int per graded title, at most every movie and series title, tens of thousands on a large library */
            'SELECT DISTINCT media_title_id FROM "runtime"."metadataprovider_calibration_results" WHERE run_id = :run ORDER BY media_title_id',
            [':run' => [$runId, SQLITE3_INTEGER]],
            'calibration run titles',
            LogCategory::forClass(self::class),
        );
        if ($ids->isFailure()) {
            return $ids;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Calibration titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hands every result of a run to a callback, one at a time.
     *
     * @param callable(CalibrationResult): void $onResult
     * @return Result<int>
     */
    public function eachResult(int $runId, callable $onResult): Result
    {
        return $this->runner->fetchUntil(
            'SELECT * FROM "runtime"."metadataprovider_calibration_results" WHERE run_id = :run',
            [':run' => [$runId, SQLITE3_INTEGER]],
            'calibration results',
            static function (array $row) use ($onResult): bool {
                $onResult(CalibrationResult::fromRow($row));

                return true;
            },
            LogCategory::forClass(self::class),
        );
    }

    /**
     * One page of a run's results with an outcome, a style and a kind, highest top score first.
     *
     * @return Result<list<CalibrationResult>>
     */
    public function page(int $runId, CalibrationOutcome $outcome, string $style, string $kind, int $offset, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM "runtime"."metadataprovider_calibration_results"
              WHERE run_id = :run AND outcome = :outcome AND (:style = \'\' OR style = :style) AND (:kind = \'\' OR kind = :kind)
              ORDER BY top_score DESC, media_title_id, style LIMIT :limit OFFSET :offset',
            [
                ':run'     => [$runId, SQLITE3_INTEGER],
                ':outcome' => [$outcome->value, SQLITE3_TEXT],
                ':style'   => [$style, SQLITE3_TEXT],
                ':kind'    => [$kind, SQLITE3_TEXT],
                ':limit'   => [$limit, SQLITE3_INTEGER],
                ':offset'  => [$offset, SQLITE3_INTEGER],
            ],
            'calibration results page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(CalibrationResult::fromRow(...), $rows->getValue()), 'Calibration results read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<null>
     */
    private function update(string $sql, array $bindings, string $context): Result
    {
        $updated = $this->runner->execute(
            /* sql-identifier: $sql is one of this class's literal UPDATE statements */
            $sql,
            $bindings,
            $context,
            LogCategory::forClass(self::class),
        );
        if ($updated->isFailure()) {
            return $updated;
        }

        /** @var Result<null> */
        return Result::success('Calibration run updated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    private static function bindingsOf(CalibrationResult $result): array
    {
        $text = static fn(string $value): array => [$value, SQLITE3_TEXT];
        $int = static fn(?int $value): array => [$value, $value === null ? SQLITE3_NULL : SQLITE3_INTEGER];

        return [
            'run_id'           => $int($result->runId),
            'style'            => $text($result->style->value),
            'media_title_id'   => $int($result->mediaTitleId),
            'kind'             => $text($result->kind->value),
            'library_path'     => $text($result->libraryPath),
            'decade'           => $int($result->decade),
            'language'         => $text($result->language),
            'folder_name'      => $text($result->folderName),
            'query_name'       => $text($result->queryName),
            'query_year'       => $int($result->queryYear),
            'truth_state'      => $text($result->truthState->value),
            'truth_id'         => $text($result->truthId),
            'moved_to'         => $text($result->movedTo),
            'named_json'       => $text(Json::encodeValue((object) $result->named) ?? '{}'),
            'truth_title'      => $text($result->truthTitle),
            'truth_year'       => $int($result->truthYear),
            'source_answer'    => $text($result->sourceAnswer),
            'source_answer_id' => $text($result->sourceAnswerId),
            'answered'         => $int($result->answered ? 1 : 0),
            'without_year'     => $int($result->withoutYear ? 1 : 0),
            'candidate_count'  => $int($result->candidateCount),
            'top_id'           => $text($result->topId),
            'top_score'        => [$result->topScore, SQLITE3_FLOAT],
            'margin'           => [$result->margin, SQLITE3_FLOAT],
            'truth_rank'       => $int($result->truthRank),
            'signal_tops_json' => $text(Json::encodeValue((object) $result->signalTops) ?? '{}'),
            'candidates_json'  => $text(Json::encodeValue($result->candidates) ?? '[]'),
            'outcome'          => $text($result->outcome->value),
            'query_form'       => $text($result->queryForm->value),
        ];
    }
}
