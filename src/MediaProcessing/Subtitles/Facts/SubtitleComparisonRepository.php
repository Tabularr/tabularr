<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;

/**
 * Keeps each subtitle's {@see SubtitleComparison} in `runtime.cache_subtitle_timing_comparisons`
 * by the subtitle's key in the store of checks and its video's file.
 *
 * A row answers only while its video stamp and its rules key are the caller's, so a replaced
 * video or a changed comparison is compared again. A row also keeps what the comparison counted of
 * the subtitle's lines, `spoken_lines` and `track_lines` with -1 for a count it did not make and
 * `line_gaps` as JSON. runtime.db may lose the table, and a lost row is compared again.
 */
class SubtitleComparisonRepository
{
    /** Rows bound in one query, two values each, below SQLite's limit of bound values. */
    private const int CHUNK = 400;

    /** The days a comparison is kept before Prune History and Logs deletes it. */
    public const int KEEP_DAYS = 30;

    /** What `spoken_lines` and `track_lines` hold for a number that was not counted. */
    private const int NOT_COUNTED = -1;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $database, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($database->getDb(), $logger);
    }

    /**
     * The kept comparisons of these subtitles that carry the rules key and their video's stamp,
     * by {@see SubtitleComparisonRequest::key()}.
     *
     * @param list<SubtitleComparisonRequest> $requests
     * @return Result<array<string, SubtitleComparison>>
     */
    public function find(array $requests, string $rulesKey): Result
    {
        $found = [];
        foreach (array_chunk($requests, self::CHUNK) as $chunk) {
            $params = [':rules_key' => [$rulesKey, SQLITE3_TEXT]];
            $conditions = [];
            $stamps = [];
            foreach ($chunk as $i => $request) {
                $conditions[] = '(subtitle_key = :k' . $i . ' AND video_file_id = :v' . $i . ')';
                $params[':k' . $i] = [$request->subtitleKey, SQLITE3_TEXT];
                $params[':v' . $i] = [$request->videoId, SQLITE3_INTEGER];
                $stamps[$request->key()] = $request->videoStamp;
            }
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the conditions hold only bound placeholders */
                'SELECT subtitle_key, video_file_id, video_stamp, status, reference_name, reference_key, method, offset_ms, speed,
                        agreeing, subject_lines, reference_lines, confidence, compared_at,
                        spoken_lines, track_lines, line_gaps
                   FROM runtime.cache_subtitle_timing_comparisons
                  WHERE rules_key = :rules_key AND (' . implode(' OR ', $conditions) . ')',
                $params,
                __METHOD__,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $key = RowCast::string($row['subtitle_key']) . '|' . RowCast::int($row['video_file_id']);
                $status = SubtitleComparisonStatus::tryFrom(RowCast::string($row['status']));
                if (($stamps[$key] ?? null) !== RowCast::string($row['video_stamp']) || $status === null || !$status->isSettled()) {
                    continue;
                }
                $found[$key] = new SubtitleComparison(
                    $status,
                    RowCast::string($row['reference_name']),
                    RowCast::string($row['reference_key']),
                    $status === SubtitleComparisonStatus::NoReference ? null : new SubtitleTimingMatch(
                        $status === SubtitleComparisonStatus::Found,
                        SubtitleTimingMethod::tryFrom(RowCast::string($row['method'])),
                        RowCast::int($row['offset_ms']),
                        SubtitleSpeed::tryFrom(RowCast::string($row['speed'])) ?? SubtitleSpeed::None,
                        RowCast::int($row['agreeing']),
                        RowCast::int($row['subject_lines']),
                        RowCast::int($row['reference_lines']),
                        RowCast::float($row['confidence']),
                    ),
                    RowCast::int($row['compared_at']),
                    self::linesOf($row),
                );
            }
        }

        return Result::successWithArray($found);
    }

    /**
     * What a row counted of its subtitle's lines, or null when it counted nothing.
     *
     * @param array<string, mixed> $row
     */
    private static function linesOf(array $row): ?SubtitleLineCounts
    {
        $spoken = RowCast::int($row['spoken_lines']);
        if ($spoken === self::NOT_COUNTED) {
            return null;
        }
        $track = RowCast::int($row['track_lines']);

        return new SubtitleLineCounts($spoken, $track === self::NOT_COUNTED ? null : $track, SubtitleLineCounts::gapsFromJson(RowCast::string($row['line_gaps'])));
    }

    /**
     * Keeps one subtitle's settled comparison, replacing what an earlier one kept.
     *
     * @return Result<int>
     */
    public function save(SubtitleComparisonRequest $request, string $rulesKey, SubtitleComparison $comparison): Result
    {
        $match = $comparison->match;

        return $this->runner->execute(
            'INSERT INTO runtime.cache_subtitle_timing_comparisons
                (subtitle_key, video_file_id, video_stamp, rules_key, status, reference_name, reference_key, method, offset_ms, speed,
                 agreeing, subject_lines, reference_lines, confidence, compared_at, spoken_lines, track_lines, line_gaps)
            VALUES (:key, :video, :stamp, :rules_key, :status, :name, :reference, :method, :offset, :speed,
                 :agreeing, :subject_lines, :reference_lines, :confidence, :compared_at, :spoken_lines, :track_lines, :line_gaps)
            ON CONFLICT(subtitle_key, video_file_id) DO UPDATE SET video_stamp = excluded.video_stamp, rules_key = excluded.rules_key,
                status = excluded.status, reference_name = excluded.reference_name, reference_key = excluded.reference_key,
                method = excluded.method, offset_ms = excluded.offset_ms, speed = excluded.speed, agreeing = excluded.agreeing,
                subject_lines = excluded.subject_lines, reference_lines = excluded.reference_lines,
                confidence = excluded.confidence, compared_at = excluded.compared_at,
                spoken_lines = excluded.spoken_lines, track_lines = excluded.track_lines, line_gaps = excluded.line_gaps',
            [
                ':key' => [$request->subtitleKey, SQLITE3_TEXT],
                ':video' => [$request->videoId, SQLITE3_INTEGER],
                ':stamp' => [$request->videoStamp, SQLITE3_TEXT],
                ':rules_key' => [$rulesKey, SQLITE3_TEXT],
                ':status' => [$comparison->status->value, SQLITE3_TEXT],
                ':name' => [$comparison->referenceName, SQLITE3_TEXT],
                ':reference' => [$comparison->referenceKey, SQLITE3_TEXT],
                ':method' => [$match?->method === null ? '' : $match->method->value, SQLITE3_TEXT],
                ':offset' => [$match === null ? 0 : $match->offsetMs, SQLITE3_INTEGER],
                ':speed' => [$match === null ? SubtitleSpeed::None->value : $match->speed->value, SQLITE3_TEXT],
                ':agreeing' => [$match === null ? 0 : $match->agreeing, SQLITE3_INTEGER],
                ':subject_lines' => [$match === null ? 0 : $match->subjectLines, SQLITE3_INTEGER],
                ':reference_lines' => [$match === null ? 0 : $match->referenceLines, SQLITE3_INTEGER],
                ':confidence' => [$match === null ? 0.0 : $match->confidence, SQLITE3_FLOAT],
                ':compared_at' => [$comparison->comparedAt, SQLITE3_INTEGER],
                ':spoken_lines' => [$comparison->lines === null ? self::NOT_COUNTED : $comparison->lines->spokenLines, SQLITE3_INTEGER],
                ':track_lines' => [$comparison->lines->trackLines ?? self::NOT_COUNTED, SQLITE3_INTEGER],
                ':line_gaps' => [$comparison->lines?->gapsJson() ?? '', SQLITE3_TEXT],
            ],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes one subtitle's comparison with its video, which the comparison asks for when the
     * answer it saved may rest on a track that is no reference any more.
     *
     * @return Result<int> how many comparisons it deleted
     */
    public function forget(SubtitleComparisonRequest $request): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.cache_subtitle_timing_comparisons WHERE subtitle_key = :key AND video_file_id = :video',
            [':key' => [$request->subtitleKey, SQLITE3_TEXT], ':video' => [$request->videoId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the comparisons of every subtitle key from `$from` up to but not including `$to`
     * except `$keep`, with every video, which {@see SubtitleContentFactsService} asks for with the
     * range of a rewritten file's version keys when it keeps a new version, so the comparisons of
     * the file's older versions leave no rows behind. The range reads the primary key, so the delete
     * reads only the rows it deletes.
     *
     * @return Result<int> how many comparisons it deleted
     */
    public function deleteBetween(string $from, string $to, string $keep): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.cache_subtitle_timing_comparisons WHERE subtitle_key >= :from AND subtitle_key < :to AND subtitle_key <> :keep',
            [':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT], ':keep' => [$keep, SQLITE3_TEXT]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the comparisons of one video's subtitles, which a check of any subtitle of the video
     * against the speech asks for when it ends, because a track inside the video that the check
     * found in sync may now be the reference of the others, and one it found off may no longer be.
     *
     * @return Result<int> how many comparisons it deleted
     */
    public function deleteOfVideo(int $videoId): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.cache_subtitle_timing_comparisons WHERE video_file_id = :video',
            [':video' => [$videoId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the comparisons made more than {@see KEEP_DAYS} days before `$now`, which Prune
     * History and Logs asks for, because a file Basic Sync changes adds a row for each of its
     * stamps. The comparison of a subtitle New Subtitles still lists is kept, because an answer
     * stays until the subtitle or the video changes.
     *
     * @param int $now the Unix time to count back from
     * @return Result<int> how many comparisons it deleted
     */
    public function prune(int $now): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM runtime.cache_subtitle_timing_comparisons WHERE compared_at < :before
                AND subtitle_key NOT IN (SELECT subtitle_hash FROM media_new_subtitles)',
            [':before' => [$now - self::KEEP_DAYS * 86_400, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );

        return $deleted->isFailure() ? $deleted : Result::successWithInt($deleted->getValue(), 'Deleted ' . CountFormatter::withNoun($deleted->getValue(), 'subtitle timing comparison', 'subtitle timing comparisons') . ' older than ' . self::KEEP_DAYS . ' days.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
