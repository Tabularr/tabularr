<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainConnection;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Reads what a table page adds after its rows are fetched, scoped to the page's file ids:
 * the multi-track column values and the files a JSON style rule matches.
 */
class MediaRowEnrichmentRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainConnection                   $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Batch-fetches raw multi-track column values for one `mediainfo_*` group, meaning
     * video, audio or text, across a set of media_file_id values, in per-file track order.
     *
     * MediaRowEnricher::resolveMultiTrackColumns() calls it instead of running one
     * correlated subquery per visible multi-track column per row, which re-scans the same
     * handful of track rows each time. One batched query per group per page measured about
     * five times faster, because each independent subquery pays a bookmark-lookup cost
     * proportional to the source table's row width, and mediainfo_video_tracks is 69 columns.
     *
     * It is model-free. This is a narrow repo-internal projection one caller consumes to
     * build a display string rather than a domain entity, which the Tiering rule in
     * docs/CODING_STANDARDS.md allows.
     *
     * @param string $group One of 'video', 'audio' or 'text', used only for the error
     *                               message. The caller resolves $table through
     *                               MediaColumnReferenceCatalog::partitionMultiTrackKeys().
     * @param string $table Physical table name: mediainfo_video_tracks, mediainfo_audio_tracks or mediainfo_text_tracks.
     * @param string[] $rawColumns Field keys to fetch, such as ['format'], or
     *                               ['width', 'height'] for the derived resolution column.
     *                               Each is read from the column
     *                               MediaColumnReferenceCatalog::physicalColumn() names and
     *                               returned under the field key. Field and table names come
     *                               only from the catalog's own constants.
     * @param int[] $mediaFileIds A bounded batch of ids: a page, the descendants cap, or a copy's
     *                           10,000 selected files.
     *
     * @return Result<array<int, list<array<string, mixed>>>> Keyed by media_file_id. Each value
     *         is a list of track rows carrying the fields plus 'stream_order' and 'id',
     *         ordered by COALESCE(stream_order, id) and then id ascending, matching the
     *         ORDER BY the correlated subqueries used. A media_file_id with no track is absent.
     */
    public function fetchMultiTrackColumns(string $group, string $table, array $rawColumns, array $mediaFileIds): Result
    {
        if ($rawColumns === [] || $mediaFileIds === []) {
            return Result::successWithArray([], 'No columns or IDs supplied for multi-track fetch.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // One bound list rather than a placeholder an id, because SQLite checks each new
        // placeholder name against every earlier one. 10,000 audio track ids took 310 ms as
        // placeholders and 31 ms as a list on the development copy.
        $ids = Json::encodeValue(array_map(intval(...), array_values($mediaFileIds))) ?? '[]';

        // A shared string column reads the string its id names, through the catalog.
        $columnsSql = implode(', ', array_map(
            static fn(string $c): string => MediaColumnReferenceCatalog::fieldValueSql(
                $group,
                $c,
                't."' . str_replace('"', '""', MediaColumnReferenceCatalog::physicalColumn($group, $c)) . '"',
            ) . ' AS "' . str_replace('"', '""', $c) . '"',
            $rawColumns,
        ));

        $quotedTable = SqlIdentifier::quote($table);
        /* sql-identifier: $columnsSql comes from the catalog, the ids are bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT t.media_file_id, {$columnsSql}, t.stream_order, t.id
             FROM {$quotedTable} t
             WHERE t.media_file_id IN (SELECT value FROM json_each(:ids))" . MediaColumnReferenceCatalog::trackRowCondition($group, 't') . "
             ORDER BY t.media_file_id, COALESCE(t.stream_order, t.id), t.id",
            [':ids' => [$ids, SQLITE3_TEXT]],
            'fetchMultiTrackColumns ' . $group,
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $byFileId = [];
        foreach ($fetchResult->getValue() as $row) {
            $fileId = RowCast::int($row['media_file_id'] ?? null);
            $byFileId[$fileId][] = $row;
        }

        return Result::successWithArray($byFileId, 'Multi-track columns fetched for ' . $group . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The media-file ids on this page whose FULL raw-JSON document satisfies one style
     * rule's condition.
     *
     * The rendered cell cannot answer this. A General-grain `extra` or `misc` value is
     * projected as a preview capped at
     * {@see MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP} characters, and on the
     * production library 518 of the 607 `"IsTruncated"` keys sit past that cap, so a style
     * evaluated against the cell decorates 89 files where the identically worded filter
     * finds 607. Reading the documents into PHP is not an option either, because a single
     * `misc` reaches 829 KB and 98 rows exceed 256 KB, all of them on music pages. The
     * matching therefore stays in SQL and only a set of ids comes back.
     *
     * It is scoped to the page's ids, which makes it an index seek per file, because
     * `idx_mediainfo_general_tracks_media_file_id` is UNIQUE. On the production copy that measured
     * 0.4 ms for a 100-row page and 6.7 ms at the 2000-row descendants cap.
     *
     * `$group` selects the table from the code-defined catalog, so no caller-supplied
     * identifier reaches the SQL. `$condition` comes from
     * {@see \App\Web\Query\FilterConditionBuilder::buildJsonBlobCondition()} with its values
     * already bound; its placeholders (`:v1`…) cannot collide with the `:jbid_*` names used
     * for the id list.
     *
     * @param int[] $mediaFileIds
     * @return Result<array<int, true>> Matching ids as a set, for O(1) membership.
     */
    public function fetchJsonBlobStyleMatches(string $group, SqlFragment $condition, array $mediaFileIds): Result
    {
        $table = MediaColumnReferenceCatalog::groupTables()[$group] ?? null;
        if ($table === null) {
            return Result::invalidArgumentFailure(
                'Unknown column group for JSON style match: ' . $group,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($mediaFileIds === []) {
            return Result::successWithArray([], 'No IDs supplied for JSON style match.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $params = $condition->bindings;
        $placeholders = [];
        foreach (array_values($mediaFileIds) as $index => $id) {
            $key = ':jbid_' . $index;
            $placeholders[] = $key;
            $params[$key] = [(int) $id, SQLITE3_INTEGER];
        }

        $quotedTable = SqlIdentifier::quote($table);
        /* sql-identifier: a run of named placeholders, one per bound id */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT DISTINCT media_file_id
             FROM {$quotedTable}
             WHERE media_file_id IN (" . implode(',', $placeholders) . ")
               AND ({$condition->sql})" . MediaColumnReferenceCatalog::trackRowCondition($group, (string) $quotedTable),
            $params,
            'fetchJsonBlobStyleMatches ' . $group,
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $matched = [];
        foreach ($fetchResult->getValue() as $row) {
            $matched[RowCast::int($row['media_file_id'] ?? null)] = true;
        }

        return Result::successWithArray(
            $matched,
            'JSON style matches fetched for ' . $group . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs a style's Only When query. A file maps to true, or to the set of its matching track
     * positions when the query names a track.
     *
     * @return Result<array<int, true|array<int, true>>>
     */
    public function fetchStyleWhenMatches(BuiltQuery $query): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll($query->sql, $query->bindings, 'fetchStyleWhenMatches', LogCategory::forClass(self::class));
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $matches = [];
        $tracks = [];
        foreach ($fetchResult->getValue() as $row) {
            $id = RowCast::int($row['media_file_id'] ?? null);
            $track = RowCast::nullableInt($row['track'] ?? null);
            if ($track === null) {
                $matches[$id] = true;
            } else {
                $tracks[$id][$track] = true;
            }
        }

        return Result::successWithArray($matches + $tracks, NameMark::fromStars('*Only When* matches fetched.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
