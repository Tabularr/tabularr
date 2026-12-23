<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEventAction;

/**
 * The reads and writes of a merge of two titles and of its Split Apart, for {@see TitleMerges}
 * and {@see TitleMerge}. See docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
 *
 * A file that left has a successor when a live file of the same edge hash and size is on another
 * title and was first found at most {@see SUCCESSOR_DAYS} days before the file left. The merge
 * moves the merged title's file rows onto the kept title's items, copies a person's choices to it
 * where it holds none, and moves its media manager and media server rows to it. The snapshots of
 * the kept title's choices before and after the copy, and the items, episodes, and seasons the merge
 * made on it, let Split Apart take back what the merge gave and what nobody changed since.
 */
class TitleMergeRepository
{
    /** How long before a file left its copy may have arrived for the file to count as moved. */
    public const int SUCCESSOR_DAYS = 7;

    /** The reasons a title's last files may have left for the title to merge. A trashed file was deleted by a person. */
    public const array GONE_REASONS = [DeleteReason::MISSING, DeleteReason::MOVED, DeleteReason::LIBRARY_PATH_DELETED, DeleteReason::LIBRARY_DELETED];

    /**
     * The tables of a person's choices a merge copies, each with its columns, the columns that
     * name a row within one title, and how the title's rows are found. Split Apart writes a row
     * back to what it was before the merge only while it holds what the merge gave it.
     *
     * @var array<string, array{columns: list<string>, key: list<string>, of: string}>
     */
    public const array CHOICE_TABLES = [
        'metadataprovider_title_choices' => [
            'columns' => ['media_title_id', 'service', 'provider_id', 'confirmed_at', 'episode_order', 'episode_order_group', 'episode_order_name',
                'episode_order_chosen_at', 'not_on_provider_at', 'not_on_provider_folder', 'hidden_at', 'episode_orders_hidden_at', 'next_episode_hidden_at'],
            'key' => ['media_title_id', 'service'],
            'of' => 'media_title_id = :title',
        ],
        'media_title_metadata_choices' => [
            'columns' => ['media_title_id', 'first_source', 'provider_language', 'certification_country', 'use_original_title', 'chosen_at'],
            'key' => ['media_title_id'],
            'of' => 'media_title_id = :title',
        ],
        'media_title_folder_choices' => [
            'columns' => ['media_title_id', 'folder_name', 'manager_id', 'kept_at', 'reason'],
            'key' => ['media_title_id'],
            'of' => 'media_title_id = :title',
        ],
        'tag_mapping_exclusions' => [
            'columns' => ['mapping_id', 'media_title_id', 'created_at'],
            'key' => ['mapping_id', 'media_title_id'],
            'of' => 'media_title_id = :title',
        ],
        'tag_definition_titles' => [
            'columns' => ['definition_id', 'media_title_id', 'kind', 'dedupe_key', 'reason', 'created_at'],
            'key' => ['dedupe_key'],
            'of' => "media_title_id = :title AND kind = 'exclusion'",
        ],
        'metadataprovider_entry_matches' => [
            'columns' => ['media_entry_id', 'service', 'state', 'provider_id', 'provider_ids_json', 'proofs_json', 'joined', 'converted_from',
                'converted_id', 'converted_at', 'created_at', 'updated_at', 'set_aside_answer_json'],
            'key' => ['media_entry_id', 'service'],
            'of' => "media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :title) AND (state = 'person' OR set_aside_answer_json IS NOT NULL)",
        ],
    ];

    /** The tables whose rows a merge can make on the kept title, children first. */
    private const array IDENTITY_TABLES = ['media_items', 'media_title_extras', 'media_entries', 'media_volumes'];

    /** An item of `:title` among `:ids` that holds no file row and no subtitle check. */
    private const string EMPTY_MADE_ITEM = 'mi.media_title_id = :title AND mi.id IN (SELECT value FROM json_each(:ids))
                    AND NOT EXISTS (SELECT 1 FROM media_files x WHERE x.media_item_id = mi.id)
                    AND NOT EXISTS (SELECT 1 FROM media_subtitle_checks x WHERE x.media_item_id = mi.id)
                    AND NOT EXISTS (SELECT 1 FROM media_new_subtitles x WHERE x.media_item_id = mi.id)';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The titles that may have moved: each holds no live file, is merged into no title, and had a
     * file leave at or after `$since`, the oldest first. The partial index of removed files finds
     * the files, so a scan reads only the files that left in the window.
     *
     * @return Result<list<int>>
     */
    public function findEmptiedSince(string $since): Result
    {
        $read = $this->runner->fetchColumnList(
            "SELECT /* bulk-read-allow: the titles that emptied in the last days, a handful */ t.id
               FROM media_titles t
              WHERE t.id IN (SELECT mi.media_title_id FROM media_files mf INDEXED BY idx_media_files_deleted_at
                               JOIN media_items mi ON mi.id = mf.media_item_id
                              WHERE mf.deleted_at >= :since)
                AND t.merged_into_id IS NULL AND t.title_path <> ''
                AND NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                                 WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL)
              ORDER BY t.id",
            [':since' => [$since, SQLITE3_TEXT]],
            'findEmptiedTitles',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $read->getValue()));
    }

    /**
     * The files of each item of a title that left when the item last lost a file, a video and the
     * subtitle beside it on one episode's item both, with the titles that hold a successor of each: a
     * live file of its edge hash and size on another title, first found at most
     * {@see SUCCESSOR_DAYS} days before it left. A file with no edge hash or of no size has none.
     *
     * @return Result<list<array{id: int, extension: string, reason: string, deleted_at: string, successors: list<int>}>>
     */
    public function findLastFiles(int $titleId): Result
    {
        $read = $this->runner->fetchAll(
            "WITH last AS (
                SELECT mf.id, mf.edge_hash, mf.file_size, mf.file_extension, mf.deleted_at, mf.deleted_reason
                  FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                 WHERE mi.media_title_id = :title
                   AND mf.deleted_at = (SELECT MAX(x.deleted_at) FROM media_files x WHERE x.media_item_id = mi.id))
             SELECT last.id, last.file_extension, last.deleted_reason, last.deleted_at,
                    CASE WHEN last.edge_hash IS NULL OR last.file_size < 1 THEN '[]' ELSE
                        (SELECT json_group_array(DISTINCT ci.media_title_id)
                           FROM media_files c INDEXED BY idx_media_files_edge_live
                           JOIN media_items ci ON ci.id = c.media_item_id
                          WHERE c.edge_hash = last.edge_hash AND c.file_size = last.file_size AND c.deleted_at IS NULL
                            AND ci.media_title_id <> :title
                            AND c.created_at >= datetime(last.deleted_at, :window)) END AS successors
               FROM last ORDER BY last.id",
            [':title' => [$titleId, SQLITE3_INTEGER], ':window' => ['-' . self::SUCCESSOR_DAYS . ' days', SQLITE3_TEXT]],
            'findLastFilesWithSuccessors',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'         => RowCast::int($row['id'] ?? null),
            'extension'  => strtolower(RowCast::string($row['file_extension'] ?? null)),
            'reason'     => RowCast::string($row['deleted_reason'] ?? null),
            'deleted_at' => RowCast::string($row['deleted_at'] ?? null),
            'successors' => array_values(array_map(RowCast::int(...), Json::decodeArrayOrEmpty(RowCast::string($row['successors'] ?? null)))),
        ], $read->getValue()));
    }

    /**
     * Gives each of these files a scan marked missing the reason `moved` when it has a successor,
     * so File History says it moved. A file with another reason keeps it.
     *
     * @param list<int> $fileIds
     * @return Result<int> The files relabeled.
     */
    public function relabelMovedCopies(array $fileIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($fileIds)));
        if ($fileIds === [] || $ids === null) {
            return Result::successWithInt(0);
        }

        return $this->runner->execute(
            "UPDATE media_files SET deleted_reason = :moved
              WHERE id IN (SELECT value FROM json_each(:ids)) AND deleted_reason = :missing
                AND edge_hash IS NOT NULL AND file_size > 0
                AND EXISTS (SELECT 1 FROM media_files c INDEXED BY idx_media_files_edge_live
                              JOIN media_items ci ON ci.id = c.media_item_id
                             WHERE c.edge_hash = media_files.edge_hash AND c.file_size = media_files.file_size AND c.deleted_at IS NULL
                               AND ci.media_title_id IS NOT (SELECT mi.media_title_id FROM media_items mi WHERE mi.id = media_files.media_item_id)
                               AND c.created_at >= datetime(media_files.deleted_at, :window))",
            [
                ':ids'     => [$ids, SQLITE3_TEXT],
                ':moved'   => [DeleteReason::MOVED, SQLITE3_TEXT],
                ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT],
                ':window'  => ['-' . self::SUCCESSOR_DAYS . ' days', SQLITE3_TEXT],
            ],
            'relabelMovedCopies',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * What decides a merge, for each of these titles: its kind, folder, ids, when it was found,
     * the title it is merged into, and whether it holds a live file.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{kind: string, path: string, ids: array<string, string>, found_at: string, merged_into: ?int, live: bool, title: string}>>
     */
    public function findFacts(array $titleIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($titleIds)));
        if ($titleIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            'SELECT t.id, t.kind, t.title, t.title_path, t.tvdb_id, t.tmdb_id, t.imdb_id, t.musicbrainz_release_group_id, t.created_at, t.merged_into_id,
                    EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL) AS live
               FROM media_titles t WHERE t.id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT]],
            'findMergeFacts',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $facts = [];
        foreach ($read->getValue() as $row) {
            $held = [];
            foreach (['tvdb_id', 'tmdb_id', 'imdb_id', 'musicbrainz_release_group_id'] as $column) {
                $value = RowCast::nullableString($row[$column] ?? null);
                if ($value !== null && $value !== '' && $value !== '0') {
                    $held[$column] = strtolower($value);
                }
            }
            $facts[RowCast::int($row['id'] ?? null)] = [
                'kind'        => RowCast::string($row['kind'] ?? null),
                'path'        => RowCast::string($row['title_path'] ?? null),
                'ids'         => $held,
                'found_at'    => RowCast::string($row['created_at'] ?? null),
                'merged_into' => RowCast::nullableInt($row['merged_into_id'] ?? null),
                'live'        => RowCast::int($row['live'] ?? null) === 1,
                'title'       => RowCast::string($row['title'] ?? null),
            ];
        }

        return Result::successWithArray($facts);
    }

    /**
     * The titles of a title's kind that share its TheTVDB, TMDB, or MusicBrainz release group id,
     * hold a live file, and were first found at or after `$since`, which the media manager is
     * asked about when the files alone do not show where a title went. Each id is looked up in its
     * own index, which the statement names, because a library whose titles hold few ids yet has
     * statistics that rate those indexes useless, and a scan asks this once for each title that
     * emptied.
     *
     * @return Result<list<int>>
     */
    public function findYoungTitlesSharingAnId(int $titleId, string $since): Result
    {
        $read = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: the young titles that share one title\'s ids, a handful */ p.id
               FROM (SELECT s.id FROM media_titles t CROSS JOIN media_titles s INDEXED BY idx_media_titles_tvdb_id ON s.tvdb_id = t.tvdb_id WHERE t.id = :title
                     UNION
                     SELECT s.id FROM media_titles t CROSS JOIN media_titles s INDEXED BY idx_media_titles_tmdb_id ON s.tmdb_id = t.tmdb_id WHERE t.id = :title
                     UNION
                     SELECT s.id FROM media_titles t CROSS JOIN media_titles s INDEXED BY idx_media_titles_musicbrainz_release_group
                         ON s.musicbrainz_release_group_id = t.musicbrainz_release_group_id COLLATE NOCASE WHERE t.id = :title) shared
              CROSS JOIN media_titles p ON p.id = shared.id
              WHERE p.id <> :title AND p.kind = (SELECT t.kind FROM media_titles t WHERE t.id = :title)
                AND p.created_at >= :since AND p.merged_into_id IS NULL
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = p.id AND mf.deleted_at IS NULL)
              ORDER BY p.id LIMIT 10',
            [':title' => [$titleId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'findYoungTitlesSharingAnId',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()));
    }

    /**
     * Whether a person kept the two titles apart, in either order.
     *
     * @return Result<bool>
     */
    public function keptApart(int $titleId, int $otherTitleId): Result
    {
        $read = $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_title_split_choices WHERE (media_title_id = :a AND other_media_title_id = :b)
                                                               OR (media_title_id = :b AND other_media_title_id = :a))',
            [':a' => [$titleId, SQLITE3_INTEGER], ':b' => [$otherTitleId, SQLITE3_INTEGER]],
            'keptApart',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithBool($read->getValue() === 1);
    }

    /**
     * Records that a person kept the two titles apart, so Tabularr never merges them.
     *
     * @return Result<int>
     */
    public function keepApart(int $titleId, int $otherTitleId, string $now): Result
    {
        return $this->runner->execute(
            'INSERT OR IGNORE INTO media_title_split_choices (media_title_id, other_media_title_id, kept_apart_at) VALUES (:a, :b, :now)',
            [':a' => [$titleId, SQLITE3_INTEGER], ':b' => [$otherTitleId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'keepTitlesApart',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets that a person kept the two titles apart, for Merge Again.
     *
     * @return Result<int>
     */
    public function forgetKeptApart(int $titleId, int $otherTitleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_title_split_choices WHERE (media_title_id = :a AND other_media_title_id = :b) OR (media_title_id = :b AND other_media_title_id = :a)',
            [':a' => [$titleId, SQLITE3_INTEGER], ':b' => [$otherTitleId, SQLITE3_INTEGER]],
            'forgetKeptApart',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Each merged title that holds a live file again, with the title it is merged into, which
     * the partial index of merged titles finds.
     *
     * @return Result<list<array{0: int, 1: int}>>
     */
    public function findMergedHoldingFiles(): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: the merged titles that hold a live file again, a handful */ t.id, t.merged_into_id
               FROM media_titles t INDEXED BY idx_media_titles_merged_into
              WHERE t.merged_into_id IS NOT NULL
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL)',
            [],
            'findMergedHoldingFiles',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => [RowCast::int($row['id'] ?? null), RowCast::int($row['merged_into_id'] ?? null)],
            $read->getValue(),
        ));
    }

    /**
     * Marks a title merged into another, or not merged when `$intoId` is null. The triggers of
     * the Title History write the rows of the merge or the split.
     *
     * @return Result<int>
     */
    public function setMergedInto(int $titleId, ?int $intoId): Result
    {
        return $this->runner->execute(
            'UPDATE media_titles SET merged_into_id = :into WHERE id = :id AND merged_into_id IS NOT :into',
            [':id' => [$titleId, SQLITE3_INTEGER], ':into' => [$intoId, $intoId === null ? SQLITE3_NULL : SQLITE3_INTEGER]],
            'setMergedInto',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of the newest row of `$action` on `$titleId` that names `$otherTitleId`, written
     * after `$afterId`, or 0.
     *
     * @return Result<int>
     */
    public function findEvent(int $titleId, TitleEventAction $action, int $otherTitleId, int $afterId = 0): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COALESCE(MAX(id), 0) FROM media_title_events
              WHERE media_title_id = :title AND action = :action AND other_title_id = :other AND id > :after',
            [
                ':title'  => [$titleId, SQLITE3_INTEGER],
                ':action' => [$action->value, SQLITE3_INTEGER],
                ':other'  => [$otherTitleId, SQLITE3_INTEGER],
                ':after'  => [$afterId, SQLITE3_INTEGER],
            ],
            'findTitleEvent',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The value of one row of the Title History.
     *
     * @return Result<string>
     */
    public function eventValue(int $eventId): Result
    {
        $read = $this->runner->fetchOne('SELECT value FROM media_title_events WHERE id = :id', [':id' => [$eventId, SQLITE3_INTEGER]], 'titleEventValue', LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithString(RowCast::string(($read->getValue() ?? [])['value'] ?? null));
    }

    /**
     * Writes what a merge did into its row, for the dialog and for Split Apart.
     *
     * @return Result<int>
     */
    public function setEventValue(int $eventId, string $value): Result
    {
        return $this->runner->execute(
            'UPDATE media_title_events SET value = :value WHERE id = :id',
            [':id' => [$eventId, SQLITE3_INTEGER], ':value' => [$value, SQLITE3_TEXT]],
            'setTitleEventValue',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether the newest merge or split of the two titles, on the kept title's Title History, is
     * one a person split apart, which is when the dialog offers Merge Again.
     *
     * @return Result<bool>
     */
    public function splitByPerson(int $keptTitleId, int $otherTitleId): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT action, actor FROM media_title_events
              WHERE media_title_id = :title AND other_title_id = :other AND action IN (:merged, :split)
              ORDER BY id DESC',
            [
                ':title'  => [$keptTitleId, SQLITE3_INTEGER],
                ':other'  => [$otherTitleId, SQLITE3_INTEGER],
                ':merged' => [TitleEventAction::Merged->value, SQLITE3_INTEGER],
                ':split'  => [TitleEventAction::Split->value, SQLITE3_INTEGER],
            ],
            'splitByPerson',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $newest = $read->getValue() ?? [];

        return Result::successWithBool(RowCast::int($newest['action'] ?? null) === TitleEventAction::Split->value
            && RowCast::int($newest['actor'] ?? null) === TitleChangeCause::PERSON);
    }

    /**
     * The highest id of each of {@see IDENTITY_TABLES}, read before a merge writes, so
     * {@see identityMadeAfter()} finds the rows it made.
     *
     * @return Result<array<string, int>>
     */
    public function identityMarks(): Result
    {
        $marks = [];
        foreach (self::IDENTITY_TABLES as $table) {
            $read = $this->runner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM ' . SqlIdentifier::quote($table), [], 'identityMarks', LogCategory::forClass(self::class));
            if ($read->isFailure()) {
                return $read;
            }
            $marks[$table] = $read->getValue();
        }

        return Result::successWithArray($marks);
    }

    /**
     * The items, extras, episodes, and seasons of a title made since `$marks` was read. The merge reads
     * both inside its own write transaction, so the rows are the ones the merge made. Each table is read
     * from its mark on, which the unary plus on the title keeps the planner to, because a title that
     * many titles merge into holds more rows after each of them, and a read of all its rows made each
     * merge slower than the one before.
     *
     * @param array<string, int> $marks
     * @return Result<array<string, list<int>>>
     */
    public function identityMadeAfter(int $titleId, array $marks): Result
    {
        $made = [];
        foreach (self::IDENTITY_TABLES as $table) {
            $read = $this->runner->fetchColumnList(
                'SELECT /* bulk-read-allow: the rows one merge made on one title */ id FROM ' . SqlIdentifier::quote($table) . ' WHERE id > :mark AND +media_title_id = :title ORDER BY id',
                [':title' => [$titleId, SQLITE3_INTEGER], ':mark' => [$marks[$table] ?? PHP_INT_MAX, SQLITE3_INTEGER]],
                'identityMadeAfter',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $made[$table] = array_map(RowCast::int(...), $read->getValue());
        }

        return Result::successWithArray($made);
    }

    /**
     * Deletes the items, extras, episodes, and seasons a merge made on the kept title that nothing
     * came to since, for a person's Split Apart. An item that holds a file row, a removed one included,
     * or a subtitle check stays, an extra that a line names stays, and so does an episode or a season that an item, a media manager, a
     * media server, an NFO file, a credit, or a match names, because a scan or a person put that
     * there. See docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
     *
     * @param array<string, list<int>> $made What {@see identityMadeAfter()} answered at the merge.
     * @return Result<int> The rows deleted.
     */
    public function deleteMadeIdentity(int $titleId, array $made): Result
    {
        $item = self::EMPTY_MADE_ITEM;
        $deleted = 0;
        foreach ([
            'media_items' => [
                'DELETE FROM media_entry_items WHERE media_item_id IN (SELECT mi.id FROM media_items mi WHERE ' . $item . ')',
                'DELETE FROM media_items AS mi WHERE ' . $item,
            ],
            'media_title_extras' => [
                'DELETE FROM media_title_extras AS e WHERE e.media_title_id = :title AND e.id IN (SELECT value FROM json_each(:ids))
                    AND NOT EXISTS (SELECT 1 FROM media_items x WHERE x.media_title_extra_id = e.id)',
            ],
            'media_entries' => [
                'DELETE FROM media_entries AS me WHERE me.media_title_id = :title AND me.id IN (SELECT value FROM json_each(:ids))
                    AND NOT EXISTS (SELECT 1 FROM media_entry_items x WHERE x.media_entry_id = me.id)
                    AND NOT EXISTS (SELECT 1 FROM mediamanager_entries x WHERE x.media_entry_id = me.id)
                    AND NOT EXISTS (SELECT 1 FROM mediaserver_entries x WHERE x.media_entry_id = me.id)
                    AND NOT EXISTS (SELECT 1 FROM metadataprovider_entry_matches x WHERE x.media_entry_id = me.id)
                    AND NOT EXISTS (SELECT 1 FROM media_entry_people x WHERE x.media_entry_id = me.id)
                    AND NOT EXISTS (SELECT 1 FROM nfo_entries x WHERE x.media_entry_id = me.id)',
            ],
            'media_volumes' => [
                'DELETE FROM media_volumes AS mv WHERE mv.media_title_id = :title AND mv.id IN (SELECT value FROM json_each(:ids))
                    AND NOT EXISTS (SELECT 1 FROM media_entries x WHERE x.media_volume_id = mv.id)
                    AND NOT EXISTS (SELECT 1 FROM mediamanager_volumes x WHERE x.media_volume_id = mv.id)
                    AND NOT EXISTS (SELECT 1 FROM mediaserver_volumes x WHERE x.media_volume_id = mv.id)',
            ],
        ] as $table => $statements) {
            $ids = Json::encodeValue($made[$table] ?? []);
            if (($made[$table] ?? []) === [] || $ids === null) {
                continue;
            }
            foreach ($statements as $sql) {
                /* sql-identifier: each statement is a literal of this method, and the condition a constant of this class */
                $ran = $this->runner->execute($sql, [':title' => [$titleId, SQLITE3_INTEGER], ':ids' => [$ids, SQLITE3_TEXT]], 'deleteMadeIdentity', LogCategory::forClass(self::class));
                if ($ran->isFailure()) {
                    return $ran;
                }
                $deleted += $ran->getValue();
            }
        }

        return Result::successWithInt($deleted);
    }

    /**
     * The ids of the file rows of one item, removed ones among them.
     *
     * @return Result<list<int>>
     */
    public function fileIdsOfItem(int $itemId): Result
    {
        $read = $this->runner->fetchColumnList(
            'SELECT id FROM media_files WHERE media_item_id = :item ORDER BY id',
            [':item' => [$itemId, SQLITE3_INTEGER]],
            'fileIdsOfItem',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()));
    }

    /**
     * Puts the file rows a merge moved back on the item they left. The rows are the merged title's
     * own history, and a later merge of the kept title moves them on, so they are taken from the
     * kept title and from each title it is merged on into. A row on any other title was given back
     * by the Split Apart of an earlier merge, and stays there.
     *
     * @param list<int> $fileIds
     * @return Result<int>
     */
    public function moveFilesBack(array $fileIds, int $fromItemId, int $keptTitleId): Result
    {
        $ids = Json::encodeValue(array_values($fileIds));
        if ($fileIds === [] || $ids === null) {
            return Result::successWithInt(0);
        }

        return $this->runner->execute(
            'WITH RECURSIVE holders(id) AS (
                SELECT :kept
                UNION
                SELECT t.merged_into_id FROM holders h JOIN media_titles t ON t.id = h.id WHERE t.merged_into_id IS NOT NULL)
             UPDATE media_files SET media_item_id = :back
              WHERE id IN (SELECT value FROM json_each(:ids))
                AND (SELECT mi.media_title_id FROM media_items mi WHERE mi.id = media_files.media_item_id) IN (SELECT id FROM holders)',
            [':ids' => [$ids, SQLITE3_TEXT], ':back' => [$fromItemId, SQLITE3_INTEGER], ':kept' => [$keptTitleId, SQLITE3_INTEGER]],
            'moveMergedFilesBack',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Copies the subtitle checks a person marked on one item to another item, because a check is
     * keyed by the item and by the content of both files, and the copy has the same content.
     *
     * @return Result<list<int>> The ids of the checks written.
     */
    public function copySubtitleChecks(int $fromItemId, int $toItemId): Result
    {
        $before = $this->runner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM media_subtitle_checks', [], 'lastSubtitleCheck', LogCategory::forClass(self::class));
        if ($before->isFailure()) {
            return $before;
        }
        $copied = $this->runner->execute(
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             SELECT :to, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at FROM media_subtitle_checks WHERE media_item_id = :from',
            [':from' => [$fromItemId, SQLITE3_INTEGER], ':to' => [$toItemId, SQLITE3_INTEGER]],
            'copySubtitleChecks',
            LogCategory::forClass(self::class),
        );
        if ($copied->isFailure()) {
            return $copied;
        }
        $ids = $this->runner->fetchColumnList(
            'SELECT id FROM media_subtitle_checks WHERE id > :before AND media_item_id = :to',
            [':before' => [$before->getValue(), SQLITE3_INTEGER], ':to' => [$toItemId, SQLITE3_INTEGER]],
            'copiedSubtitleChecks',
            LogCategory::forClass(self::class),
        );

        return $ids->isFailure() ? $ids : Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()));
    }

    /**
     * Copies each task's state of the merged title's file versions to the live file of the same
     * content on the kept title, so a task that skips a rejected or processed file skips its copy.
     *
     * @param list<int> $fileIds The file rows the merge moved.
     * @return Result<list<array{0: string, 1: int}>> Each task key and file the copy wrote.
     */
    public function copyTaskStates(array $fileIds, int $keptTitleId): Result
    {
        $ids = Json::encodeValue(array_values($fileIds));
        if ($fileIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            'SELECT DISTINCT t.task_key, live.id AS file_id, t.status, t.job_id, t.updated_at
               FROM task_processed_files t
               JOIN media_files old ON old.id = t.media_file_id
               JOIN media_files live INDEXED BY idx_media_files_edge_live
                 ON live.edge_hash = old.edge_hash AND live.file_size = old.file_size AND live.deleted_at IS NULL
               JOIN media_items li ON li.id = live.media_item_id AND li.media_title_id = :kept
              WHERE t.media_file_id IN (SELECT value FROM json_each(:ids)) AND old.edge_hash IS NOT NULL AND old.file_size > 0
                AND NOT EXISTS (SELECT 1 FROM task_processed_files e WHERE e.task_key = t.task_key AND e.media_file_id = live.id)',
            [':ids' => [$ids, SQLITE3_TEXT], ':kept' => [$keptTitleId, SQLITE3_INTEGER]],
            'taskStatesToCopy',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $written = [];
        foreach ($read->getValue() as $row) {
            $taskKey = RowCast::string($row['task_key'] ?? null);
            $fileId = RowCast::int($row['file_id'] ?? null);
            if (isset($written[$taskKey . ':' . $fileId])) {
                continue;
            }
            $jobId = RowCast::nullableInt($row['job_id'] ?? null);
            $insert = $this->runner->execute(
                'INSERT OR IGNORE INTO task_processed_files (task_key, media_file_id, status, job_id, updated_at) VALUES (:task, :file, :status, :job, :at)',
                [
                    ':task'   => [$taskKey, SQLITE3_TEXT],
                    ':file'   => [$fileId, SQLITE3_INTEGER],
                    ':status' => [RowCast::string($row['status'] ?? null), SQLITE3_TEXT],
                    ':job'    => [$jobId, $jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':at'     => [RowCast::string($row['updated_at'] ?? null), SQLITE3_TEXT],
                ],
                'copyTaskState',
                LogCategory::forClass(self::class),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $written[$taskKey . ':' . $fileId] = [$taskKey, $fileId];
        }

        return Result::successWithArray(array_values($written));
    }

    /**
     * Deletes the subtitle checks and task states a merge copied.
     *
     * @param list<int> $checkIds
     * @param list<array{0: string, 1: int}> $taskStates
     * @return Result<int>
     */
    public function deleteCopies(array $checkIds, array $taskStates): Result
    {
        $deleted = 0;
        $ids = Json::encodeValue(array_values($checkIds));
        if ($checkIds !== [] && $ids !== null) {
            $checks = $this->runner->execute('DELETE FROM media_subtitle_checks WHERE id IN (SELECT value FROM json_each(:ids))', [':ids' => [$ids, SQLITE3_TEXT]], 'deleteCopiedChecks', LogCategory::forClass(self::class));
            if ($checks->isFailure()) {
                return $checks;
            }
            $deleted += $checks->getValue();
        }
        foreach ($taskStates as [$taskKey, $fileId]) {
            $state = $this->runner->execute(
                'DELETE FROM task_processed_files WHERE task_key = :task AND media_file_id = :file',
                [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$fileId, SQLITE3_INTEGER]],
                'deleteCopiedTaskState',
                LogCategory::forClass(self::class),
            );
            if ($state->isFailure()) {
                return $state;
            }
            $deleted += $state->getValue();
        }

        return Result::successWithInt($deleted);
    }

    /**
     * Moves the merged title's media manager and media server rows to the kept title for each
     * connection it holds no row of, and deletes the others, so no two titles answer for one
     * Sonarr series or one Plex item. The next sync reads them again.
     *
     * @return Result<int> The rows moved or deleted.
     */
    public function moveSourceRows(int $fromTitleId, int $toTitleId): Result
    {
        $changed = 0;
        foreach (['mediamanager_titles', 'mediamanager_released_titles', 'mediaserver_titles'] as $table) {
            foreach ([
                'UPDATE ' . $table . ' SET media_title_id = :to WHERE media_title_id = :from
                    AND connection_id NOT IN (SELECT connection_id FROM ' . $table . ' WHERE media_title_id = :to)',
                'DELETE FROM ' . $table . ' WHERE media_title_id = :from',
            ] as $sql) {
                /* sql-identifier: the table is one of this method's three literal names */
                $ran = $this->runner->execute($sql, [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]], 'moveSourceRows', LogCategory::forClass(self::class));
                if ($ran->isFailure()) {
                    return $ran;
                }
                $changed += $ran->getValue();
            }
        }
        // A title a media manager holds goes by that, so what the merged one was let go with is done.
        $done = $this->runner->execute(
            "DELETE FROM mediamanager_released_titles WHERE media_title_id = :to
                AND EXISTS (SELECT 1 FROM mediamanager_titles WHERE media_title_id = :to AND trim(COALESCE(remote_id, '')) NOT IN ('', '0'))",
            [':to' => [$toTitleId, SQLITE3_INTEGER]],
            'moveSourceRows',
            LogCategory::forClass(self::class),
        );
        if ($done->isFailure()) {
            return $done;
        }

        return Result::successWithInt($changed + $done->getValue());
    }

    /**
     * The rows of each table of {@see CHOICE_TABLES} a title holds, by the key of each row.
     *
     * @return Result<array<string, array<string, array<string, mixed>>>>
     */
    public function snapshotChoices(int $titleId): Result
    {
        $snapshot = [];
        foreach (self::CHOICE_TABLES as $table => $shape) {
            /* sql-identifier: the table, its columns, and its condition are literals of CHOICE_TABLES */
            $read = $this->runner->fetchAll(
                'SELECT ' . implode(', ', array_map(static fn(string $column): string => SqlIdentifier::quote($column)->quoted, $shape['columns'])) . ' FROM ' . SqlIdentifier::quote($table) . ' WHERE ' . $shape['of'],
                [':title' => [$titleId, SQLITE3_INTEGER]],
                'snapshotChoices',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $rows = [];
            foreach ($read->getValue() as $row) {
                $rows[self::keyOf($row, $shape['key'])] = $row;
            }
            $snapshot[$table] = $rows;
        }

        return Result::successWithArray($snapshot);
    }

    /**
     * Writes back each row a merge gave the kept title, from the snapshot after the merge to the
     * one before it, while the row holds what the merge gave it: a row the merge added is deleted,
     * and a row it filled takes its values from before. A row a person changed since stays.
     *
     * @param array<string, array<string, array<string, mixed>>> $before
     * @param array<string, array<string, array<string, mixed>>> $after
     * @return Result<int> The rows written back.
     */
    public function restoreChoices(int $titleId, array $before, array $after): Result
    {
        $now = $this->snapshotChoices($titleId);
        if ($now->isFailure()) {
            return $now;
        }
        $restored = 0;
        foreach (self::CHOICE_TABLES as $table => $shape) {
            foreach ($after[$table] ?? [] as $key => $given) {
                $old = $before[$table][$key] ?? null;
                $current = $now->getValue()[$table][$key] ?? null;
                if ($current === null || $old == $given || $current != $given) {
                    continue;
                }
                $written = $old === null
                    ? $this->deleteRow($table, $shape['key'], $given)
                    : $this->writeRow($table, $shape['columns'], $shape['key'], $old);
                if ($written->isFailure()) {
                    return $written;
                }
                $restored += $written->getValue();
            }
        }

        return Result::successWithInt($restored);
    }

    /**
     * @param list<string> $keyColumns
     * @param array<string, mixed> $row
     * @return Result<int>
     */
    private function deleteRow(string $table, array $keyColumns, array $row): Result
    {
        [$where, $bindings] = self::keyCondition($keyColumns, $row);

        /* sql-identifier: the table and the key columns are literals of CHOICE_TABLES */
        return $this->runner->execute('DELETE FROM ' . SqlIdentifier::quote($table) . ' WHERE ' . $where, $bindings, 'deleteMergedChoice', LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $columns
     * @param list<string> $keyColumns
     * @param array<string, mixed> $row
     * @return Result<int>
     */
    private function writeRow(string $table, array $columns, array $keyColumns, array $row): Result
    {
        [$where, $bindings] = self::keyCondition($keyColumns, $row);
        $sets = [];
        foreach ($columns as $index => $column) {
            if (in_array($column, $keyColumns, true)) {
                continue;
            }
            $sets[] = SqlIdentifier::quote($column) . ' = :v' . $index;
            $bindings[':v' . $index] = self::binding($row[$column] ?? null);
        }

        /* sql-identifier: the table and its columns are literals of CHOICE_TABLES */
        return $this->runner->execute('UPDATE ' . SqlIdentifier::quote($table) . ' SET ' . implode(', ', $sets) . ' WHERE ' . $where, $bindings, 'restoreMergedChoice', LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $keyColumns
     * @param array<string, mixed> $row
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    private static function keyCondition(array $keyColumns, array $row): array
    {
        $terms = [];
        $bindings = [];
        foreach ($keyColumns as $index => $column) {
            $terms[] = SqlIdentifier::quote($column) . ' = :k' . $index;
            $bindings[':k' . $index] = self::binding($row[$column] ?? null);
        }

        return [implode(' AND ', $terms), $bindings];
    }

    /** @return array{0: mixed, 1: int} */
    private static function binding(mixed $value): array
    {
        return match (true) {
            $value === null  => [null, SQLITE3_NULL],
            is_int($value)   => [$value, SQLITE3_INTEGER],
            is_float($value) => [$value, SQLITE3_FLOAT],
            default          => [RowCast::string($value), SQLITE3_TEXT],
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keyColumns
     */
    private static function keyOf(array $row, array $keyColumns): string
    {
        return implode("\x1F", array_map(static fn(string $column): string => RowCast::string($row[$column] ?? null), $keyColumns));
    }

    /**
     * The tags a person or Tabularr turned on for a title, each with when, for the tags a merge
     * gave and Split Apart takes back.
     *
     * @return Result<array<int, array{source: string, changed_at: string}>>
     */
    public function personTags(int $titleId): Result
    {
        $read = $this->runner->fetchAll(
            "SELECT tag_id, source_kind, changed_at FROM media_title_tags WHERE media_title_id = :title AND source_kind IN ('person', 'tabularr')",
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'personTags',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $tags = [];
        foreach ($read->getValue() as $row) {
            $tags[RowCast::int($row['tag_id'] ?? null)] = ['source' => RowCast::string($row['source_kind'] ?? null), 'changed_at' => RowCast::string($row['changed_at'] ?? null)];
        }

        return Result::successWithArray($tags, '', LogLevel::Debug);
    }
}
