<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Keeps the kinds of alert each row of New Subtitles shows in `runtime.cache_new_subtitle_alerts`,
 * and finds the rows whose kinds are not kept yet, which Read New Subtitles reads.
 *
 * A kept row holds while the page's row keeps the subtitle hash and the time it was listed that
 * it was read with, because a row whose subtitle changed, or that waits again because its video
 * changed, is listed again with a new time. {@see ALERT_KINDS} is the SQL of a row's kinds that
 * the page's Alerts filter tests, which reads a row with no kinds that hold as Not Read, so a row
 * nobody has read yet is under Not Read until it is read. A row read only in part, such as one
 * that waits for a track of its video, keeps the kinds it shows and stays owed, so the filter finds
 * it under every alert it shows.
 */
class NewSubtitleAlertRepository
{
    /** The condition that the page's row `n` waits again, by a reason other than New, which shows Video Changed. */
    private const string WAITS_AGAIN = "n.reason_kind IN ('video_changed', 'subtitle_replaced')";

    /**
     * The end of the condition that kept kinds hold for the page's row `n`. An install of
     * 0.2.0-beta kept Video Changed for a row with the reason `video_cut` or `timing_changed`,
     * which reads as New now, so those kinds hold no more and the row is read once again.
     */
    private const string FOR_ITS_REASON = '& :alerts_video_changed) = 0 OR ' . self::WAITS_AGAIN . ')';

    /**
     * The kinds of alert of the page's row `n`, as bits: the kept kinds while they hold, and
     * otherwise Not Read, with Video Changed when the row waits again, which its reason says
     * without a read.
     */
    public const string ALERT_KINDS = 'coalesce(
            (SELECT a.alert_kinds FROM runtime.cache_new_subtitle_alerts a
              WHERE a.new_subtitle_id = n.id AND a.subtitle_hash = n.subtitle_hash AND a.listed_at = n.listed_at
                AND ((a.alert_kinds ' . self::FOR_ITS_REASON . '),
            :alerts_not_read | CASE WHEN ' . self::WAITS_AGAIN . ' THEN :alerts_video_changed ELSE 0 END)';

    /**
     * The join of the kept kinds of the page's row `n`, for a statement that reads the kinds of
     * every row more than once, which {@see JOINED_ALERT_KINDS} then reads. A scalar subquery such
     * as {@see ALERT_KINDS} is run again for each place a statement names it, so the Alerts menu's
     * nine counts read each kept row nine times through it, and through this join once.
     */
    public const string KEPT_KINDS_JOIN = 'LEFT JOIN runtime.cache_new_subtitle_alerts ak
               ON ak.new_subtitle_id = n.id AND ak.subtitle_hash = n.subtitle_hash AND ak.listed_at = n.listed_at
              AND ((ak.alert_kinds ' . self::FOR_ITS_REASON;

    /** The kinds of alert of the page's row `n` over {@see KEPT_KINDS_JOIN}, as {@see ALERT_KINDS} reads them. */
    public const string JOINED_ALERT_KINDS = 'coalesce(ak.alert_kinds,
            :alerts_not_read | CASE WHEN ' . self::WAITS_AGAIN . ' THEN :alerts_video_changed ELSE 0 END)';

    /**
     * What the stored rules key of a row that is still owed a read starts with, such as one that
     * waits for its video's tracks. No rules key equals it, so every look for an owed row finds the
     * row, while the Alerts filter, which reads no rules key, finds it by the kinds it shows now.
     */
    private const string OWED_PREFIX = 'owed:';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The bindings {@see ALERT_KINDS} names.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public static function alertKindBindings(): array
    {
        return [
            ':alerts_not_read' => [NewSubtitleAlertKind::NotRead->bit(), SQLITE3_INTEGER],
            ':alerts_video_changed' => [NewSubtitleAlertKind::VideoChanged->bit(), SQLITE3_INTEGER],
        ];
    }

    /**
     * Keeps the kinds of each row read, in one transaction, replacing what was kept for it.
     *
     * @param list<NewSubtitleAlertRow> $rows
     * @return Result<int> How many rows it kept.
     */
    public function save(array $rows, string $rulesKey): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0, 'No alert kinds to keep.', LogLevel::Debug);
        }

        return $this->transactions->runSavepoint(function () use ($rows, $rulesKey): Result {
            foreach ($rows as $row) {
                $saved = $this->runner->execute(
                    'INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, subtitle_hash, listed_at, rules_key, alert_kinds)
                     VALUES (:id, :hash, :listed_at, :rules_key, :kinds)
                     ON CONFLICT (new_subtitle_id) DO UPDATE SET subtitle_hash = excluded.subtitle_hash, listed_at = excluded.listed_at,
                        rules_key = excluded.rules_key, alert_kinds = excluded.alert_kinds',
                    [
                        ':id' => [$row->newSubtitleId, SQLITE3_INTEGER],
                        ':hash' => [$row->subtitleHash, SQLITE3_TEXT],
                        ':listed_at' => [$row->listedAt, SQLITE3_TEXT],
                        ':rules_key' => [$row->owed ? self::OWED_PREFIX . $rulesKey : $rulesKey, SQLITE3_TEXT],
                        ':kinds' => [$row->kinds, SQLITE3_INTEGER],
                    ],
                    'Keep the alert kinds of a new subtitle',
                    self::category(),
                );
                if ($saved->isFailure()) {
                    return $saved;
                }
            }

            return Result::successWithInt(count($rows), 'Kept the alert kinds of ' . count($rows) . ' new subtitles.', LogLevel::Debug);
        }, 'new subtitle alerts');
    }

    /**
     * The ids of the next rows the settings keep, whose file or video is live, and whose kinds
     * are not kept under the rules key, newest first and below `$beforeId`, among the rows that
     * wait when `$waiting` is true and among the checked and the ignored rows otherwise.
     *
     * @return Result<list<int>>
     */
    public function owedIds(NewSubtitleSettings $settings, string $rulesKey, bool $waiting, int $beforeId, int $limit): Result
    {
        $scope = SubtitleCheckRepository::scope($settings);
        $bindings = $scope->bindings;
        $bindings[':rules_key'] = [$rulesKey, SQLITE3_TEXT];
        $bindings[':alerts_video_changed'] = [NewSubtitleAlertKind::VideoChanged->bit(), SQLITE3_INTEGER];
        $bindings[':before'] = [$beforeId, SQLITE3_INTEGER];
        $bindings[':limit'] = [$limit, SQLITE3_INTEGER];

        return $this->runner->fetchColumnList(
            'SELECT n.id FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id AND mf.deleted_at IS NULL
              WHERE n.id < :before AND ' . ($waiting ? '(n.checked_at IS NULL AND n.ignored_at IS NULL)' : '(n.checked_at IS NOT NULL OR n.ignored_at IS NOT NULL)') . '
                AND ' . $scope->sql . ' AND ' . self::NOT_KEPT . '
              ORDER BY n.id DESC LIMIT :limit',
            $bindings,
            'Read the new subtitles whose alerts are not kept',
            self::category(),
        );
    }

    /**
     * Whether any row the settings keep, whose file or video is live, has no kinds kept under the
     * rules key, which reads every row of the page when none is owed.
     *
     * @return Result<bool>
     */
    public function anyOwed(NewSubtitleSettings $settings, string $rulesKey): Result
    {
        $scope = SubtitleCheckRepository::scope($settings);
        $bindings = $scope->bindings;
        $bindings[':rules_key'] = [$rulesKey, SQLITE3_TEXT];
        $bindings[':alerts_video_changed'] = [NewSubtitleAlertKind::VideoChanged->bit(), SQLITE3_INTEGER];
        $found = $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id AND mf.deleted_at IS NULL
              WHERE ' . $scope->sql . ' AND ' . self::NOT_KEPT . ')',
            $bindings,
            'Ask whether a new subtitle waits for its alerts',
            self::category(),
        );

        return $found->isFailure() ? $found : Result::successWithBool($found->getValue() === 1, 'Asked whether a new subtitle waits for its alerts.', LogLevel::Debug);
    }

    /**
     * How many rows the settings keep, whose file or video is live, have no kinds kept under the
     * rules key, which a run of Read New Subtitles counts its progress against.
     *
     * @return Result<int>
     */
    public function owedCount(NewSubtitleSettings $settings, string $rulesKey): Result
    {
        $scope = SubtitleCheckRepository::scope($settings);
        $bindings = $scope->bindings;
        $bindings[':rules_key'] = [$rulesKey, SQLITE3_TEXT];
        $bindings[':alerts_video_changed'] = [NewSubtitleAlertKind::VideoChanged->bit(), SQLITE3_INTEGER];

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id AND mf.deleted_at IS NULL
              WHERE ' . $scope->sql . ' AND ' . self::NOT_KEPT,
            $bindings,
            'Count the new subtitles whose alerts are not kept',
            self::category(),
        );
    }

    /**
     * The latest time a row that is not checked was listed, or an empty text when none is, which
     * the index of those rows answers at once. A subtitle that arrives, or that waits again, is
     * listed at the time it does, so the time moves whenever the page gains a row to read.
     *
     * @return Result<string>
     */
    public function latestListing(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT max(listed_at) AS latest FROM media_new_subtitles INDEXED BY idx_media_new_subtitles_waiting WHERE checked_at IS NULL',
            [],
            'Read when the latest new subtitle was listed',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithString(RowCast::string($row->getValue()['latest'] ?? null), 'Read when the latest new subtitle was listed.', LogLevel::Debug);
    }

    /**
     * Deletes the kinds kept under another rules key, which an update that changed the facts
     * leaves, and those of rows the page no longer holds.
     *
     * @return Result<int> How many it deleted.
     */
    public function forgetStale(string $rulesKey): Result
    {
        $rules = $this->runner->execute(
            'DELETE FROM runtime.cache_new_subtitle_alerts WHERE rules_key NOT IN (:rules_key, :owed_key)',
            [':rules_key' => [$rulesKey, SQLITE3_TEXT], ':owed_key' => [self::OWED_PREFIX . $rulesKey, SQLITE3_TEXT]],
            'Forget the alert kinds of other rules',
            self::category(),
        );
        if ($rules->isFailure()) {
            return $rules;
        }
        $gone = $this->runner->execute(
            'DELETE FROM runtime.cache_new_subtitle_alerts
              WHERE NOT EXISTS (SELECT 1 FROM media_new_subtitles n WHERE n.id = runtime.cache_new_subtitle_alerts.new_subtitle_id)',
            [],
            'Forget the alert kinds of rows that are gone',
            self::category(),
        );
        if ($gone->isFailure()) {
            return $gone;
        }

        return Result::successWithInt($rules->getValue() + $gone->getValue(), 'Forgot stale alert kinds.', LogLevel::Debug);
    }

    /** The condition that the kinds of the page's row `n` are not kept under `:rules_key`. */
    private const string NOT_KEPT = 'NOT EXISTS (SELECT 1 FROM runtime.cache_new_subtitle_alerts a
                 WHERE a.new_subtitle_id = n.id AND a.subtitle_hash = n.subtitle_hash AND a.listed_at = n.listed_at AND a.rules_key = :rules_key
                   AND ((a.alert_kinds ' . self::FOR_ITS_REASON . ')';

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
