<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Database\LikePattern;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Owns `media_subtitle_checks` and `media_new_subtitles`, and the reads of `media_files` the
 * subtitle checks need. Only {@see SubtitleChecks} calls it, so every source keeps one set of
 * rules. See docs/SUBTITLE_MANAGER.md "Subtitle checks".
 *
 * Every read of the page's rows keeps only the rows the New Subtitles settings list, which
 * {@see self::scope()} spells, so a language taken out of Languages to List leaves the page and
 * the top bar's count at once, and its rows come back with their states when it is added again.
 * Every read leaves out the rows {@see self::MADE_BY_TABULARR} names, which 0.2.0-beta listed.
 */
class SubtitleCheckRepository
{
    /** `subtitle_kind` of a subtitle file beside its video. */
    public const string KIND_FILE = 'file';

    /** `subtitle_kind` of a subtitle track inside a video. */
    public const string KIND_TRACK = 'track';

    /**
     * The columns of a file the checks read. A side file's item is the line of the video it goes
     * with, which its own line names, because the checks and the rows of the New Subtitles page of a
     * video and its subtitles are kept on the video's line.
     */
    private const string FILE_COLUMNS = 'media_files.id, COALESCE((SELECT vi.video_item_id FROM media_items vi WHERE vi.id = media_files.media_item_id), media_files.media_item_id) AS media_item_id,
        media_files.file_path, media_files.file_extension, media_files.file_size, media_files.edge_hash, media_files.deleted_at';

    /** The lines whose files go with the video's line `:item`: that line, and the lines of the side files that name it. */
    private const string LINES_OF_ITEM = '(SELECT li.id FROM media_items li WHERE li.id = :item UNION ALL SELECT li.id FROM media_items li WHERE li.video_item_id = :item)';

    private const string NEW_SUBTITLE_COLUMNS = 'n.id, n.media_item_id, n.media_file_id, n.track_number, n.subtitle_hash, n.source_kind,
           n.reason_kind, n.listed_at, n.checked_at, n.media_subtitle_check_id, n.language, n.ignored_at, mf.file_path, mf.deleted_at AS file_deleted_at';

    /** What `owes_languages` holds for a VobSub file that could not be read, where 1 says that no run has tried yet. */
    private const int LANGUAGES_UNREAD = 2;

    /**
     * What MediaInfo read of a track row's track, from the first text track of its video at the
     * row's stream order, which a subtitle file's row has none of.
     */
    private const string TRACK_COLUMNS = ', tt.title AS track_title, coalesce(tt.language_normalized, tt.language) AS track_language,
           tt.service_kind AS track_service_kind, tt."default" AS track_default, tt."forced" AS track_forced,
           tt.unique_id AS track_unique_id';

    private const string TRACK_JOIN = ' LEFT JOIN mediainfo_text_tracks tt ON tt.id = (
               SELECT t2.id FROM mediainfo_text_tracks t2
                WHERE t2.media_file_id = n.media_file_id AND t2.stream_order = n.track_number
                ORDER BY t2.id LIMIT 1)';

    /**
     * The subtitle tracks MediaInfo read inside the live videos of the library `:library` names,
     * among the extensions `:extensions` names, each with its key and its language as an
     * uppercase code or null.
     */
    private const string LIBRARY_TRACKS = "SELECT mf.media_item_id, mf.id, tt.stream_order, tt.id AS track_id,
                    'track:' || mf.id || ':' || CASE WHEN trim(ifnull(tt.unique_id, '')) <> '' THEN 'uid:' || trim(tt.unique_id) ELSE 'order:' || tt.stream_order END AS track_key,
                    nullif(upper(trim(ifnull(tt.language_normalized, ''))), '') AS language
               FROM media_files mf
               JOIN mediainfo_text_tracks tt ON tt.media_file_id = mf.id
              WHERE mf.library_id = :library AND mf.deleted_at IS NULL AND mf.media_item_id IS NOT NULL
                AND lower(mf.file_extension) IN (SELECT value FROM json_each(:extensions))
                AND tt.stream_order IS NOT NULL";

    /**
     * The start of a subquery that finds the row `v` a task of Tabularr's gave a file it made from a
     * file of its run, by the `added` event of the run, which names that file in `made_from`. The id
     * that follows names the file, which can have a newer row than `v` at the same path, as after its
     * date was set or a task rewrote it. A file a rename or a move brought into the library names no
     * file, and a script task is a person's own.
     */
    private const string MADE_FROM_A_FILE = "(SELECT 1 FROM media_files f JOIN media_files v ON v.file_path = f.file_path JOIN media_file_events e ON e.new_media_file_id = v.id
                     WHERE e.kind = 'added' AND json_extract(e.details_json, '$.made_from') IS NOT NULL
                       AND NOT EXISTS (SELECT 1 FROM script_tasks s WHERE s.task_key = e.task_key) AND f.id = ";

    /** The id of the video a track row `n` was first listed in, or last changed in, which its key names. */
    private const string VIDEO_OF_KEY = 'CAST(substr(n.subtitle_hash, 7) AS INTEGER)';

    /**
     * The condition of a row `n` that waits only because Tabularr's own work put it on the page,
     * which 0.2.0-beta did and nothing does now. Every read of the page leaves such a row out, so it
     * is as if the page never held it, and a subtitle that arrives at the same file later takes it.
     *
     * A row is told apart by what it and the records of its file hold:
     *
     * - A subtitle Extract Subtitles wrote, unless its video or the subtitle itself was replaced
     *   from outside since a person checked it.
     * - A track inside a video a task made, by its source, when it was listed after the video its key
     *   names came, because a track that was a subtitle file before it was embedded keeps the earlier
     *   time of the file. A track of a cut video stays when the title holds a track from outside in a
     *   video a task made, or a subtitle file a run was the first to see, because it can be a later
     *   part of that one. A track of a video a script task made stays too.
     * - A subtitle file a task made from another, by the event of its run, when it was listed as the
     *   file came. One cut from a subtitle that waited keeps that one's earlier time.
     *
     * A row a person checked or ignored always stays. So does a waiting row nothing tells apart: a
     * subtitle file a task wrote that was renamed since, a track a task retimed after a person
     * checked it, and a file a run was the first to see, which arrived from outside.
     */
    public const string MADE_BY_TABULARR = "(n.checked_at IS NULL AND n.ignored_at IS NULL AND n.source_kind IN ('extraction', 'task') AND CASE
            WHEN n.source_kind = 'extraction' THEN n.reason_kind NOT IN ('video_changed', 'subtitle_replaced')
            WHEN n.track_number IS NOT NULL THEN n.reason_kind IN ('new', 'video_cut')
                AND n.listed_at >= (SELECT v.created_at FROM media_files v WHERE v.id = " . self::VIDEO_OF_KEY . ')
                AND NOT EXISTS (SELECT 1 FROM media_file_events e JOIN script_tasks s ON s.task_key = e.task_key WHERE e.new_media_file_id = ' . self::VIDEO_OF_KEY . ")
                AND (n.reason_kind = 'new' OR NOT EXISTS (
                    SELECT 1 FROM media_items own JOIN media_items other ON other.media_title_id = own.media_title_id
                      JOIN media_new_subtitles o ON o.media_item_id = other.id
                     WHERE own.id = n.media_item_id AND CASE WHEN o.track_number IS NULL
                           THEN o.source_kind = 'task' AND NOT EXISTS " . self::MADE_FROM_A_FILE . "o.media_file_id)
                           ELSE o.source_kind NOT IN ('task', 'extraction')
                                AND EXISTS (SELECT 1 FROM media_file_events made WHERE made.new_media_file_id = CAST(substr(o.subtitle_hash, 7) AS INTEGER)) END))
            ELSE n.reason_kind = 'new' AND EXISTS " . self::MADE_FROM_A_FILE . "n.media_file_id
                       AND n.listed_at BETWEEN v.created_at AND datetime(v.created_at, '+10 minutes'))
        END)";

    /** The condition of a row the page holds, which every read of the rows of `n` carries. */
    public const string ON_THE_PAGE = self::MADE_BY_TABULARR . ' IS NOT TRUE';

    /** What a listing of existing subtitles does where a row of the file and track is there: it takes a row that is not on the page. */
    private const string TAKES_THE_ROW = 'ON CONFLICT (media_file_id, ifnull(track_number, -1)) DO UPDATE SET
                        media_item_id = excluded.media_item_id, subtitle_hash = excluded.subtitle_hash, source_kind = excluded.source_kind,
                        reason_kind = excluded.reason_kind, listed_at = excluded.listed_at, language = excluded.language
                     WHERE ' . self::MADE_BY_TABULARR;

    private const string CHECK_COLUMNS = 'id, media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at';

    /** The columns {@see NewSubtitleListing} reads, with the year a person sees, as {@see ShownTitleIdentity} reads it. */
    private static function listingColumns(): string
    {
        return 'n.id, n.media_file_id, n.track_number, n.source_kind, n.reason_kind, n.listed_at, n.checked_at, n.language,
                    n.ignored_at, mf.filename, mf.file_path, t.id AS title_id, t.title, ' . ShownTitleIdentity::titleYearSql('t') . ' AS release_year, t.kind AS title_kind,
                    v.number AS season, e.number AS episode,
                    (SELECT json_group_array(json_array(held.season, held.episode))
                       FROM (SELECT hv.number AS season, he.number AS episode
                               FROM media_entry_items hi
                               JOIN media_entries he ON he.id = hi.media_entry_id
                               JOIN media_volumes hv ON hv.id = he.media_volume_id
                              WHERE hi.media_item_id = i.id AND he.number IS NOT NULL AND hv.number IS NOT NULL
                              ORDER BY hi.position) held) AS episodes';
    }

    /**
     * The rows of the page whose subtitle file, or whose video for a track, is live, with the
     * title each belongs to, which every read of the page starts from.
     */
    private const string PAGE_ROWS = 'FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id AND mf.deleted_at IS NULL
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id';

    /** The season a row is grouped by and the first episode its video holds, which the page orders by. */
    private const string EPISODE_JOINS = 'LEFT JOIN media_entry_items ei ON ei.media_item_id = i.id AND ei.position = 1
               LEFT JOIN media_entries e ON e.id = ei.media_entry_id
               LEFT JOIN media_volumes v ON v.id = e.media_volume_id';

    /** The terms of the order the page groups its rows in: by title, then season, then episode and file name. */
    private const string PAGE_ORDER = 't.title COLLATE NOCASE, t.id, v.number, e.number, mf.filename COLLATE NOCASE, n.track_number, n.id';

    /** The time a row of the page shows: when it was ignored, else checked, else listed. */
    private const string SHOWN_AT = 'CASE WHEN n.ignored_at IS NOT NULL THEN n.ignored_at WHEN n.checked_at IS NOT NULL THEN n.checked_at ELSE n.listed_at END';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs the writes as one transaction, or as a savepoint inside the caller's transaction.
     *
     * @template T
     * @param callable(): Result<T> $writes
     * @return Result<T>
     */
    public function atomically(callable $writes): Result
    {
        return $this->transactions->runSavepoint($writes, 'subtitle checks');
    }

    /** @return Result<CheckedFile|null> */
    public function file(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::FILE_COLUMNS . ' FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read a file for the subtitle checks',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : CheckedFile::fromRow($found), CheckedFile::class, 'Read a file for the subtitle checks.', LogLevel::Debug);
    }

    /**
     * The live files of one video's line and of the lines of the side files that name it whose
     * extension is one of these, newest first.
     *
     * @param list<string> $extensions
     * @return Result<list<CheckedFile>>
     */
    public function liveFilesOfItem(int $mediaItemId, array $extensions): Result
    {
        $list = Json::encodeValue(array_values($extensions));
        if ($list === null) {
            return Result::invalidJsonFailure('Could not encode the extensions of a media item\'s files.');
        }
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::FILE_COLUMNS . ' FROM media_files
              WHERE media_files.media_item_id IN ' . self::LINES_OF_ITEM . ' AND media_files.deleted_at IS NULL
                AND media_files.file_extension IN (SELECT value FROM json_each(:extensions))
              ORDER BY media_files.id DESC',
            [':item' => [$mediaItemId, SQLITE3_INTEGER], ':extensions' => [$list, SQLITE3_TEXT]],
            'Read the live files of a media item',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(CheckedFile::fromRow(...), $rows->getValue()));
    }

    /**
     * Every row of the page for one media item, whether it waits or not, oldest first.
     *
     * @return Result<list<NewSubtitle>>
     */
    public function newSubtitlesOfItem(int $mediaItemId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::NEW_SUBTITLE_COLUMNS . ' FROM media_new_subtitles n JOIN media_files mf ON mf.id = n.media_file_id
              WHERE n.media_item_id = :item AND ' . self::ON_THE_PAGE . ' ORDER BY n.id',
            [':item' => [$mediaItemId, SQLITE3_INTEGER]],
            'Read the new subtitles of a media item',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitle::fromRow(...), $rows->getValue()));
    }

    /**
     * Whether the page holds a row, in any state, of one of these `media_files` rows or of the
     * media item one of them belongs to, such as a subtitle beside a video the list names.
     *
     * @param list<int> $mediaFileIds
     * @return Result<bool>
     */
    public function holdsAnyOf(array $mediaFileIds): Result
    {
        $list = (string) Json::encodeValue($mediaFileIds);
        $found = $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_new_subtitles n WHERE n.media_file_id IN (SELECT value FROM json_each(:files)))
                 OR EXISTS (SELECT 1 FROM json_each(:files) f
                              JOIN media_files mf ON mf.id = f.value
                              JOIN media_items mi ON mi.id = mf.media_item_id
                              JOIN media_new_subtitles n ON n.media_item_id IN (mi.id, mi.video_item_id))',
            [':files' => [$list, SQLITE3_TEXT]],
            'Ask whether the new subtitles name one of these files',
            self::category(),
        );

        return $found->isFailure() ? $found : Result::successWithBool($found->getValue() === 1);
    }

    /**
     * Every row of the page that names one `media_files` row, the file's own row and the rows
     * of its tracks, whatever media item the row names, oldest first. A file keeps its
     * `media_files` row when it is given another media item, so a row is found by its file.
     *
     * @return Result<list<NewSubtitle>>
     */
    public function newSubtitlesOfFile(int $mediaFileId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::NEW_SUBTITLE_COLUMNS . ' FROM media_new_subtitles n JOIN media_files mf ON mf.id = n.media_file_id
              WHERE n.media_file_id = :file AND ' . self::ON_THE_PAGE . ' ORDER BY n.id',
            [':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read the new subtitles of a file',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitle::fromRow(...), $rows->getValue()));
    }

    /**
     * The rows of the page with these ids, in id order.
     *
     * @param list<int> $ids
     * @return Result<list<NewSubtitle>>
     */
    public function newSubtitles(array $ids): Result
    {
        $list = Json::encodeValue(array_values(array_unique($ids)));
        if ($ids === [] || $list === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::NEW_SUBTITLE_COLUMNS . ' FROM media_new_subtitles n JOIN media_files mf ON mf.id = n.media_file_id
              WHERE n.id IN (SELECT value FROM json_each(:ids)) AND ' . self::ON_THE_PAGE . ' ORDER BY n.id',
            [':ids' => [$list, SQLITE3_TEXT]],
            'Read new subtitles by ID',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitle::fromRow(...), $rows->getValue()));
    }

    /**
     * Whether another file of the media item holds the same bytes as this new one under its own
     * path or an earlier name, which is a file the scan found renamed, moved, rewritten
     * unchanged, or copied, and so no new subtitle.
     *
     * The scan pairs a rename or a move by its size and edge hash, and the same test finds the
     * earlier version here. A file that changed at its path counts only at the same path, where
     * its edge hash and size are those of the earlier version.
     *
     * @return Result<bool>
     */
    public function hasEarlierVersion(CheckedFile $file): Result
    {
        if ($file->mediaItemId === null || $file->edgeHash === null) {
            return Result::successWithBool(false, 'A file with no item or no edge hash has no earlier version to compare.', LogLevel::Debug);
        }

        return $this->runner->exists(
            'SELECT 1 FROM media_files
              WHERE media_item_id IN ' . self::LINES_OF_ITEM . ' AND id <> :id AND file_size = :size AND edge_hash = :edge
                AND (deleted_at IS NULL OR deleted_reason IN (:renamed, :moved) OR file_path = :path)',
            [
                ':item' => [$file->mediaItemId, SQLITE3_INTEGER],
                ':id' => [$file->id, SQLITE3_INTEGER],
                ':size' => [$file->size, SQLITE3_INTEGER],
                ':edge' => [$file->edgeHash, SQLITE3_BLOB],
                ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT],
                ':moved' => [DeleteReason::MOVED, SQLITE3_TEXT],
                ':path' => [$file->path, SQLITE3_TEXT],
            ],
            'Find an earlier version of a subtitle file',
            self::category(),
        );
    }

    /**
     * The `media_files` id of the version before this file at its path when that version held the
     * same bytes, or 0 when it held others or there is none, so a file whose date alone changed is
     * told from one that was replaced.
     *
     * @return Result<int>
     */
    public function previousVersionAtPath(CheckedFile $file): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COALESCE((SELECT CASE WHEN p.file_size = :size AND p.edge_hash IS :edge THEN p.id ELSE 0 END
                                FROM media_files p WHERE p.file_path = :path AND p.id < :id ORDER BY p.id DESC LIMIT 1), 0)',
            [
                ':size' => [$file->size, SQLITE3_INTEGER],
                ':edge' => [$file->edgeHash, $file->edgeHash === null ? SQLITE3_NULL : SQLITE3_BLOB],
                ':path' => [$file->path, SQLITE3_TEXT],
                ':id' => [$file->id, SQLITE3_INTEGER],
            ],
            'Find the version before a subtitle file at its path',
            self::category(),
        );
    }

    /**
     * The check of this subtitle content on this video content, in any media item.
     *
     * @return Result<SubtitleCheck|null>
     */
    public function findCheck(string $subtitleHash, bool $isTrack, string $videoEdgeHash, int $videoSize): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::CHECK_COLUMNS . ' FROM media_subtitle_checks
              WHERE subtitle_hash = :hash AND video_edge_hash = :edge AND video_size = :size AND subtitle_kind = :kind
              ORDER BY checked_at DESC, id DESC',
            [
                ':hash' => [$subtitleHash, SQLITE3_TEXT],
                ':edge' => [$videoEdgeHash, SQLITE3_BLOB],
                ':size' => [$videoSize, SQLITE3_INTEGER],
                ':kind' => [$isTrack ? self::KIND_TRACK : self::KIND_FILE, SQLITE3_TEXT],
            ],
            'Find a subtitle check',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : SubtitleCheck::fromRow($found), SubtitleCheck::class, 'Looked for a subtitle check.', LogLevel::Debug);
    }

    /** @return Result<SubtitleCheck|null> */
    public function check(int $checkId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::CHECK_COLUMNS . ' FROM media_subtitle_checks WHERE id = :id',
            [':id' => [$checkId, SQLITE3_INTEGER]],
            'Read a subtitle check',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : SubtitleCheck::fromRow($found), SubtitleCheck::class, 'Read a subtitle check.', LogLevel::Debug);
    }

    /**
     * Every check made on the subtitles of one media item.
     *
     * @return Result<list<SubtitleCheck>>
     */
    public function checksOfItem(int $mediaItemId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::CHECK_COLUMNS . ' FROM media_subtitle_checks WHERE media_item_id = :item ORDER BY id',
            [':item' => [$mediaItemId, SQLITE3_INTEGER]],
            'Read the subtitle checks of a media item',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(SubtitleCheck::fromRow(...), $rows->getValue()));
    }

    /**
     * Brings a check onto the media item a row of it moved to, and returns the id of the check
     * that row names there.
     *
     * The check moves when no row of another item names it, as when a video and its subtitle were
     * renamed together to another episode, so a purge of the episode they left no longer removes
     * it. A check that a row of another item still names stays for that row, and the new item gets
     * a copy with the same kind and time. When the new item already holds a check of the same
     * subtitle on the same video, that one is the answer and nothing is written. The caller runs
     * this after the row names the new item, in the same transaction.
     *
     * @return Result<int>
     */
    public function followCheck(int $checkId, int $mediaItemId): Result
    {
        $bindings = [':id' => [$checkId, SQLITE3_INTEGER], ':item' => [$mediaItemId, SQLITE3_INTEGER]];
        $moved = $this->runner->execute(
            'UPDATE OR IGNORE media_subtitle_checks SET media_item_id = :item
              WHERE id = :id AND media_item_id <> :item
                AND NOT EXISTS (SELECT 1 FROM media_new_subtitles n WHERE n.media_subtitle_check_id = :id AND n.media_item_id <> :item)',
            $bindings,
            'Move a subtitle check to the media item its row moved to',
            self::category(),
        );
        if ($moved->isFailure()) {
            return $moved;
        }
        $copied = $this->runner->execute(
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             SELECT :item, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at
               FROM media_subtitle_checks WHERE id = :id AND media_item_id <> :item',
            $bindings,
            'Copy a subtitle check to the media item its row moved to',
            self::category(),
        );
        if ($copied->isFailure()) {
            return $copied;
        }
        $held = $this->runner->fetchOne(
            'SELECT held.id FROM media_subtitle_checks own
               JOIN media_subtitle_checks held
                 ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                AND held.media_item_id = :item
              WHERE own.id = :id',
            $bindings,
            'Find the subtitle check a moved row names',
            self::category(),
        );
        if ($held->isFailure()) {
            return $held;
        }
        $id = RowCast::int($held->getValue()['id'] ?? null);
        if ($id <= 0) {
            return Result::databaseFailure('The subtitle check ' . $checkId . ' has no copy on media item ' . $mediaItemId . '.')->withCategory(self::category());
        }

        return Result::successWithInt($id, 'The check is on the row\'s media item.', LogLevel::Debug);
    }

    /**
     * Records a check, or makes an existing check of the same pair in the same item the latest,
     * and returns its id.
     *
     * @return Result<int>
     */
    public function saveCheck(int $mediaItemId, bool $isTrack, string $subtitleHash, string $videoEdgeHash, int $videoSize, SubtitleCheckKind $kind, string $now): Result
    {
        $rows = $this->runner->executeReturning(
            'INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             VALUES (:item, :kind, :hash, :edge, :size, :check_kind, :now)
             ON CONFLICT (subtitle_hash, video_edge_hash, video_size, subtitle_kind, media_item_id)
             DO UPDATE SET check_kind = excluded.check_kind, checked_at = excluded.checked_at
             RETURNING id',
            [
                ':item' => [$mediaItemId, SQLITE3_INTEGER],
                ':kind' => [$isTrack ? self::KIND_TRACK : self::KIND_FILE, SQLITE3_TEXT],
                ':hash' => [$subtitleHash, SQLITE3_TEXT],
                ':edge' => [$videoEdgeHash, SQLITE3_BLOB],
                ':size' => [$videoSize, SQLITE3_INTEGER],
                ':check_kind' => [$kind->value, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
            ],
            'Record a subtitle check',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $id = RowCast::int($rows->getValue()[0]['id'] ?? null);
        if ($id <= 0) {
            return Result::databaseFailure('Recording a subtitle check returned no ID.')->withCategory(self::category());
        }

        return Result::successWithInt($id, 'Recorded a subtitle check.', LogLevel::Debug);
    }

    /**
     * Adds a row to the page, or replaces the row of the same file and track, and returns its
     * id. A row a person ignored stays ignored when it is replaced.
     *
     * @return Result<int>
     */
    public function saveNewSubtitle(NewSubtitleRow $row): Result
    {
        $rows = $this->runner->executeReturning(
            'INSERT INTO media_new_subtitles
                (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id, language, ignored_at)
             VALUES (:item, :file, :track, :hash, :source, :reason, :listed_at, :checked_at, :check_id, :language, :ignored_at)
             ON CONFLICT (media_file_id, ifnull(track_number, -1)) DO UPDATE SET
                media_item_id = excluded.media_item_id, subtitle_hash = excluded.subtitle_hash, source_kind = excluded.source_kind,
                reason_kind = excluded.reason_kind, listed_at = excluded.listed_at, checked_at = excluded.checked_at,
                media_subtitle_check_id = excluded.media_subtitle_check_id, language = excluded.language,
                ignored_at = coalesce(media_new_subtitles.ignored_at, excluded.ignored_at)
             RETURNING id',
            self::rowBindings($row),
            'Add a new subtitle',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $id = RowCast::int($rows->getValue()[0]['id'] ?? null);
        if ($id <= 0) {
            return Result::databaseFailure('Adding a new subtitle returned no ID.')->withCategory(self::category());
        }

        return Result::successWithInt($id, 'Added a new subtitle.', LogLevel::Debug);
    }

    /**
     * Adds these rows to the page, leaving out any file and track it holds already, and
     * returns how many it added. A row {@see MADE_BY_TABULARR} names is not on the page, so the new
     * row takes its place.
     *
     * @param list<NewSubtitleRow> $rows
     * @return Result<int>
     */
    public function addNewSubtitles(array $rows): Result
    {
        return $this->atomically(function () use ($rows): Result {
            $added = 0;
            foreach ($rows as $row) {
                $inserted = $this->runner->execute(
                    'INSERT INTO media_new_subtitles AS n
                        (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id, language, ignored_at)
                     VALUES (:item, :file, :track, :hash, :source, :reason, :listed_at, :checked_at, :check_id, :language, :ignored_at)
                     ' . self::TAKES_THE_ROW,
                    self::rowBindings($row),
                    'List an existing subtitle',
                    self::category(),
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
                $added += $inserted->getValue();
            }

            return Result::successWithInt($added, sprintf('Listed %s.', CountFormatter::withNoun($added, 'existing subtitle', 'existing subtitles')), LogLevel::Debug);
        });
    }

    /**
     * Rewrites one row of the page, which a rename, a new version, or a check changes.
     *
     * A reason 0.2.0-beta stored that {@see NewSubtitleReason} no longer names reads as New, and a
     * row saved as New keeps it, because {@see MADE_BY_TABULARR} tells by it that the row stays.
     *
     * @return Result<int>
     */
    public function updateNewSubtitle(int $id, NewSubtitleRow $row): Result
    {
        $bindings = self::rowBindings($row);
        $bindings[':id'] = [$id, SQLITE3_INTEGER];

        return $this->runner->execute(
            "UPDATE media_new_subtitles SET media_item_id = :item, media_file_id = :file, track_number = :track, subtitle_hash = :hash,
                    source_kind = :source, reason_kind = CASE WHEN :reason = 'new' AND reason_kind NOT IN ('video_changed', 'subtitle_replaced') THEN reason_kind ELSE :reason END,
                    listed_at = :listed_at, checked_at = :checked_at,
                    media_subtitle_check_id = :check_id, language = :language, ignored_at = :ignored_at
              WHERE id = :id",
            $bindings,
            'Update a new subtitle',
            self::category(),
        );
    }

    /**
     * How many rows the settings keep wait for a check and name a live file, which the top bar
     * shows. An ignored row never counts.
     *
     * @return Result<int>
     */
    public function waitingCount(NewSubtitleSettings $settings): Result
    {
        $scope = self::scope($settings);
        $bindings = $scope->bindings;

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_new_subtitles n INDEXED BY idx_media_new_subtitles_waiting
               JOIN media_files mf ON mf.id = n.media_file_id
              WHERE n.checked_at IS NULL AND n.ignored_at IS NULL AND mf.deleted_at IS NULL AND ' . $scope->sql,
            $bindings,
            'Count the new subtitles that wait',
            self::category(),
        );
    }

    /**
     * One page of the rows the settings keep and the filter matches, in the order the page
     * groups them. Newest orders the titles by the newest row of each that the filter matches, so
     * a title whose newer subtitle is in another status stands where the rows shown put it.
     *
     * @return Result<list<NewSubtitleListing>>
     */
    public function listings(NewSubtitleSettings $settings, NewSubtitleFilter $filter, int $limit, int $offset, NewSubtitleOrder $order = NewSubtitleOrder::Title): Result
    {
        $where = self::where($settings, $filter, true, true);
        $bindings = $where->bindings;
        $bindings[':limit'] = [$limit, SQLITE3_INTEGER];
        $bindings[':offset'] = [$offset, SQLITE3_INTEGER];
        // The newest row of each title is read by a join of its own, which costs about what the
        // page's own sort does, 280 ms beside 274 ms on a list of 80,000 rows, where a window over
        // the page's whole rows took 456 ms.
        [$newestJoin, $orderBy] = match ($order) {
            NewSubtitleOrder::Title  => ['', 'ORDER BY ' . self::PAGE_ORDER],
            NewSubtitleOrder::Newest => [
                ' JOIN (SELECT t.id AS title_id, MAX(' . self::SHOWN_AT . ') AS shown_at ' . self::PAGE_ROWS . ' WHERE ' . $where->sql . ' GROUP BY t.id) newest ON newest.title_id = t.id',
                'ORDER BY newest.shown_at DESC, ' . self::PAGE_ORDER,
            ],
        };
        /* sql-identifier: the listing columns are this class's own, and the year is ShownTitleIdentity's code-built SQL */
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::listingColumns() . self::TRACK_COLUMNS . ' ' . self::PAGE_ROWS . $newestJoin . ' ' . self::EPISODE_JOINS . self::TRACK_JOIN . '
              WHERE ' . $where->sql . ' ' . $orderBy . ' LIMIT :limit OFFSET :offset',
            $bindings,
            'Read a page of new subtitles',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitleListing::fromRow(...), $rows->getValue()));
    }

    /**
     * How many rows the settings keep and the filter matches.
     *
     * @return Result<int>
     */
    public function count(NewSubtitleSettings $settings, NewSubtitleFilter $filter): Result
    {
        $where = self::where($settings, $filter, true, true);
        $bindings = $where->bindings;

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) ' . self::PAGE_ROWS . ' WHERE ' . $where->sql,
            $bindings,
            'Count the new subtitles a filter matches',
            self::category(),
        );
    }

    /**
     * How many rows the settings keep and the filter matches are in each state, whatever state
     * the filter names.
     *
     * @return Result<NewSubtitleCounts>
     */
    public function statusCounts(NewSubtitleSettings $settings, NewSubtitleFilter $filter): Result
    {
        $where = self::where($settings, $filter, false, true);
        $bindings = $where->bindings;
        $row = $this->runner->fetchOne(
            'SELECT COALESCE(SUM(n.ignored_at IS NULL AND n.checked_at IS NULL), 0) AS waiting,
                    COALESCE(SUM(n.ignored_at IS NULL AND n.checked_at IS NOT NULL), 0) AS checked,
                    COALESCE(SUM(n.ignored_at IS NOT NULL), 0) AS ignored
               ' . self::PAGE_ROWS . ' WHERE ' . $where->sql,
            $bindings,
            'Count the new subtitles in each state',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];

        return Result::successWithObject(new NewSubtitleCounts(
            RowCast::int($found['waiting'] ?? null),
            RowCast::int($found['checked'] ?? null),
            RowCast::int($found['ignored'] ?? null),
        ), 'Counted the new subtitles in each state.', LogLevel::Debug);
    }

    /**
     * How many rows the settings keep and the filter matches wait and were listed at `$since` or
     * later, leaving out the rows `$exceptIds` names, whatever state the filter names. A page
     * that does not draw its list again while it holds a selection says this many subtitles
     * arrived after it was drawn. A row listed in the second the list was drawn counts, because
     * the time holds whole seconds and such a row may have been listed after the list was read.
     *
     * @param list<int> $exceptIds
     * @return Result<int>
     */
    public function waitingListedSince(NewSubtitleSettings $settings, NewSubtitleFilter $filter, string $since, array $exceptIds): Result
    {
        $where = self::where($settings, $filter, false, true);
        $bindings = $where->bindings;
        $bindings[':since'] = [$since, SQLITE3_TEXT];
        $bindings[':except_ids'] = [Json::encodeValue($exceptIds) ?? '[]', SQLITE3_TEXT];

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) ' . self::PAGE_ROWS . '
              WHERE n.checked_at IS NULL AND n.ignored_at IS NULL AND n.listed_at >= :since
                AND n.id NOT IN (SELECT value FROM json_each(:except_ids)) AND ' . $where->sql,
            $bindings,
            'Count the new subtitles listed after a page was drawn',
            self::category(),
        );
    }

    /**
     * The languages of the rows the settings keep and the filter matches, whatever languages
     * the filter names, with the most rows first. A row with several languages counts for each of
     * them, because the filter finds it by any.
     *
     * @return Result<list<NewSubtitleLanguageCount>>
     */
    public function languageCounts(NewSubtitleSettings $settings, NewSubtitleFilter $filter): Result
    {
        $where = self::where($settings, $filter, true, false);
        $bindings = $where->bindings;
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one row per language, or per set of languages a VobSub file holds */ n.language, COUNT(*) AS rows_count ' . self::PAGE_ROWS . ' WHERE ' . $where->sql . '
              GROUP BY n.language',
            $bindings,
            'Count the languages of the new subtitles',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $counts = [];
        foreach ($rows->getValue() as $row) {
            foreach (SubtitleLanguageList::codes(RowCast::nullableString($row['language'] ?? null)) ?: [''] as $code) {
                $counts[$code] = ($counts[$code] ?? 0) + RowCast::int($row['rows_count'] ?? null);
            }
        }
        $languages = array_map(
            static fn(string $code, int $count): NewSubtitleLanguageCount => new NewSubtitleLanguageCount($code === '' ? null : $code, $count),
            array_keys($counts),
            $counts,
        );
        usort($languages, static fn(NewSubtitleLanguageCount $a, NewSubtitleLanguageCount $b): int => [$b->count, $a->code === null, $a->code] <=> [$a->count, $b->code === null, $b->code]);

        return Result::successWithArray($languages);
    }

    /**
     * How many rows the settings keep and the filter matches show each kind of alert, whatever
     * kind the filter names, by {@see NewSubtitleAlertKind} value, with `all` for every row. One
     * read of the kinds of each row, through a join, serves every count.
     *
     * @return Result<array<string, int>>
     */
    public function alertCounts(NewSubtitleSettings $settings, NewSubtitleFilter $filter): Result
    {
        $where = self::where($settings, $filter, true, true, false);
        $bindings = [...$where->bindings, ...NewSubtitleAlertRepository::alertKindBindings()];
        $sums = ['COUNT(*) AS "all"'];
        foreach (NewSubtitleAlertKind::cases() as $kind) {
            $sums[] = 'COALESCE(SUM((kinds & ' . $kind->bit() . ') <> 0), 0) AS "' . $kind->value . '"';
        }
        $row = $this->runner->fetchOne(
            /* sql-identifier: the sums name only the kinds' own values and bits */
            'SELECT ' . implode(', ', $sums) . ' FROM (SELECT ' . NewSubtitleAlertRepository::JOINED_ALERT_KINDS . ' AS kinds ' . self::PAGE_ROWS . '
               ' . NewSubtitleAlertRepository::KEPT_KINDS_JOIN . ' WHERE ' . $where->sql . ')',
            $bindings,
            'Count the kinds of alert of the new subtitles',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];
        $counts = ['all' => RowCast::int($found['all'] ?? null)];
        foreach (NewSubtitleAlertKind::cases() as $kind) {
            $counts[$kind->value] = RowCast::int($found[$kind->value] ?? null);
        }

        return Result::successWithArray($counts, 'Counted the kinds of alert of the new subtitles.', LogLevel::Debug);
    }

    /**
     * The ids of the rows a selection holds among the rows the settings keep, in id order. A
     * selection by filter is read now, so it holds the rows that match at this moment.
     *
     * @return Result<list<int>>
     */
    public function selectionIds(NewSubtitleSettings $settings, NewSubtitleSelection $selection): Result
    {
        $where = self::selectionWhere($settings, $selection);
        $bindings = $where->bindings;
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one id per row of the selection */ n.id ' . self::PAGE_ROWS . ' WHERE ' . $where->sql . ' ORDER BY n.id',
            $bindings,
            'Read the new subtitles a selection holds',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()));
    }

    /**
     * How many subtitle files and how many tracks a selection holds.
     *
     * @return Result<NewSubtitleSelectionCounts>
     */
    public function selectionCounts(NewSubtitleSettings $settings, NewSubtitleSelection $selection): Result
    {
        $where = self::selectionWhere($settings, $selection);
        $bindings = $where->bindings;
        $row = $this->runner->fetchOne(
            'SELECT COALESCE(SUM(n.track_number IS NULL), 0) AS files, COALESCE(SUM(n.track_number IS NOT NULL), 0) AS tracks
               ' . self::PAGE_ROWS . ' WHERE ' . $where->sql,
            $bindings,
            'Count the new subtitles a selection holds',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];

        return Result::successWithObject(
            new NewSubtitleSelectionCounts(RowCast::int($found['files'] ?? null), RowCast::int($found['tracks'] ?? null)),
            'Counted a selection of new subtitles.',
            LogLevel::Debug,
        );
    }

    /**
     * The `media_files` ids of the subtitle files a selection holds, never the video of a track.
     *
     * @return Result<list<int>>
     */
    public function selectionFileIds(NewSubtitleSettings $settings, NewSubtitleSelection $selection): Result
    {
        $where = self::selectionWhere($settings, $selection);
        $bindings = $where->bindings;
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one id per subtitle file of the selection */ DISTINCT n.media_file_id ' . self::PAGE_ROWS . ' WHERE n.track_number IS NULL AND ' . $where->sql . ' ORDER BY n.media_file_id',
            $bindings,
            'Read the subtitle files a selection holds',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $rows->getValue()));
    }

    /**
     * Ignores the rows a selection holds from now on and clears their checks, so Stop Ignoring
     * puts them on Waiting. A row ignored already keeps the time it was first ignored.
     *
     * @return Result<int> How many rows are ignored now that were not.
     */
    public function ignore(NewSubtitleSettings $settings, NewSubtitleSelection $selection, string $now): Result
    {
        $where = self::selectionWhere($settings, $selection);
        $bindings = $where->bindings;
        $bindings[':now'] = [$now, SQLITE3_TEXT];

        return $this->runner->execute(
            'UPDATE media_new_subtitles SET ignored_at = :now, checked_at = NULL, media_subtitle_check_id = NULL
              WHERE ignored_at IS NULL AND id IN (SELECT n.id ' . self::PAGE_ROWS . ' WHERE ' . $where->sql . ')',
            $bindings,
            'Ignore new subtitles',
            self::category(),
        );
    }

    /**
     * Ends the ignoring of the rows a selection holds, which then wait for a check. A row whose
     * source is Tabularr's own work takes the source of a subtitle that was already in the library,
     * because a person puts it on the page now, and {@see MADE_BY_TABULARR} would leave it out.
     *
     * @return Result<int> How many rows wait now that were ignored.
     */
    public function stopIgnoring(NewSubtitleSettings $settings, NewSubtitleSelection $selection): Result
    {
        $where = self::selectionWhere($settings, $selection);
        $bindings = $where->bindings;

        return $this->runner->execute(
            "UPDATE media_new_subtitles SET ignored_at = NULL, checked_at = NULL, media_subtitle_check_id = NULL,
                    source_kind = CASE WHEN source_kind IN ('extraction', 'task') THEN 'library' ELSE source_kind END
              WHERE ignored_at IS NOT NULL AND id IN (SELECT n.id " . self::PAGE_ROWS . ' WHERE ' . $where->sql . ')',
            $bindings,
            'Stop ignoring new subtitles',
            self::category(),
        );
    }

    /**
     * The rows of these subtitle files and of the tracks inside these videos, whether they wait or
     * not, in id order, which Edit Subtitles reads to walk through the new subtitles it shows.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsOfFiles(array $mediaFileIds): Result
    {
        $list = Json::encodeValue(array_values(array_unique($mediaFileIds)));
        if ($mediaFileIds === [] || $list === null) {
            return Result::successWithArray([]);
        }
        /* sql-identifier: the listing columns are this class's own, and the year is ShownTitleIdentity's code-built SQL */
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::listingColumns() . self::TRACK_COLUMNS . '
               FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id
               ' . self::EPISODE_JOINS . self::TRACK_JOIN . '
              WHERE n.media_file_id IN (SELECT value FROM json_each(:ids)) AND ' . self::ON_THE_PAGE . '
              ORDER BY n.id',
            [':ids' => [$list, SQLITE3_TEXT]],
            NameMark::fromStars('Read the new subtitles of the files *Edit Subtitles* shows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitleListing::fromRow(...), $rows->getValue()));
    }

    /**
     * The rows of the subtitles of these videos, the files beside each video and the tracks inside
     * it, whether they wait or not, in id order, so the rows a check against the audio of the video
     * changes the comparisons of are read again.
     *
     * @param list<int> $videoIds
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsOfVideos(array $videoIds): Result
    {
        $list = Json::encodeValue(array_values(array_unique($videoIds)));
        if ($videoIds === [] || $list === null) {
            return Result::successWithArray([]);
        }
        /* sql-identifier: the listing columns are this class's own, and the year is ShownTitleIdentity's code-built SQL */
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::listingColumns() . self::TRACK_COLUMNS . '
               FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id
               ' . self::EPISODE_JOINS . self::TRACK_JOIN . '
              WHERE n.media_item_id IN (SELECT v.media_item_id FROM media_files v WHERE v.id IN (SELECT value FROM json_each(:ids))) AND ' . self::ON_THE_PAGE . '
              ORDER BY n.id',
            [':ids' => [$list, SQLITE3_TEXT]],
            'Read the new subtitles of the videos a check against the audio settled',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitleListing::fromRow(...), $rows->getValue()));
    }

    /**
     * The page's rows that show these ids, whether they wait or not, in id order.
     *
     * @param list<int> $ids
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsByIds(array $ids): Result
    {
        $list = Json::encodeValue(array_values(array_unique($ids)));
        if ($ids === [] || $list === null) {
            return Result::successWithArray([]);
        }
        /* sql-identifier: the listing columns are this class's own, and the year is ShownTitleIdentity's code-built SQL */
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::listingColumns() . self::TRACK_COLUMNS . '
               FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id
               ' . self::EPISODE_JOINS . self::TRACK_JOIN . '
              WHERE n.id IN (SELECT value FROM json_each(:ids)) AND ' . self::ON_THE_PAGE . '
              ORDER BY n.id',
            [':ids' => [$list, SQLITE3_TEXT]],
            'Read new subtitles to draw',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(NewSubtitleListing::fromRow(...), $rows->getValue()));
    }

    /**
     * The libraries a person can list the existing subtitles of, by name.
     *
     * @return Result<list<array{id: int, name: string}>>
     */
    public function libraries(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, name FROM libraries WHERE deleted_at IS NULL AND kind = 'library' ORDER BY name COLLATE NOCASE, id",
            [],
            NameMark::fromStars('Read the libraries for *New Subtitles*'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['id' => RowCast::int($row['id'] ?? null), 'name' => RowCast::string($row['name'] ?? null)],
            $rows->getValue(),
        ));
    }

    /**
     * The name of a library, or an empty name when it is gone.
     *
     * @return Result<string>
     */
    public function libraryName(int $libraryId): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT name FROM libraries WHERE id = :id AND deleted_at IS NULL AND kind = 'library'",
            [':id' => [$libraryId, SQLITE3_INTEGER]],
            NameMark::fromStars('Read the name of a library for *New Subtitles*'),
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithString($found === null ? '' : RowCast::string($found['name'] ?? null), 'Read the name of a library.', LogLevel::Debug);
    }

    /**
     * The next rows after `$afterId` whose live VobSub file is still to be read for its languages,
     * in id order, as schema step V339 marked them. `$alsoUnread` adds the rows whose file an
     * earlier run could not read, as {@see keepLanguagesUnread()} marks them.
     *
     * @return Result<list<array{id: int, filePath: string}>>
     */
    public function rowsOwingLanguages(int $afterId, int $limit, bool $alsoUnread = false): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT n.id, mf.file_path FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id AND mf.deleted_at IS NULL
              WHERE ' . ($alsoUnread ? 'n.owes_languages IN (1, ' . self::LANGUAGES_UNREAD . ')' : 'n.owes_languages = 1') . ' AND n.id > :after ORDER BY n.id LIMIT :limit',
            [':after' => [$afterId, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'Read the VobSub subtitles whose languages are still to be read',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['id' => RowCast::int($row['id'] ?? null), 'filePath' => RowCast::string($row['file_path'] ?? null)],
            $rows->getValue(),
        ));
    }

    /**
     * Marks a row whose VobSub file could not be read, as on a drive that is away, so it no longer
     * starts a run and the next run still looks for the file.
     *
     * @return Result<int>
     */
    public function keepLanguagesUnread(int $id): Result
    {
        return $this->runner->execute(
            'UPDATE media_new_subtitles SET owes_languages = ' . self::LANGUAGES_UNREAD . ' WHERE id = :id AND owes_languages = 1',
            [':id' => [$id, SQLITE3_INTEGER]],
            'Keep a VobSub subtitle whose file could not be read',
            self::category(),
        );
    }

    /**
     * Gives a row the languages its VobSub file holds, or keeps its own when `$language` is null,
     * and takes its mark away. Its check and its ignoring stay, because neither says a language.
     *
     * @return Result<int>
     */
    public function saveOwedLanguages(int $id, ?string $language): Result
    {
        return $this->runner->execute(
            'UPDATE media_new_subtitles SET language = coalesce(:language, language), owes_languages = 0 WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':language' => [$language, $language === null ? SQLITE3_NULL : SQLITE3_TEXT]],
            'Keep the languages of a VobSub subtitle',
            self::category(),
        );
    }

    /**
     * The next live subtitle files of one library after `$afterId`, in id order, that the page
     * holds no row of, each with the key a row keeps for its content until a mark reads it.
     *
     * Reading tens of thousands of subtitles would keep a person waiting, so the key is the
     * file's edge hash and size, which {@see SubtitleChecks::edgeKey()} spells. A file whose row
     * has no edge hash yet has the key '', and its caller reads its content for a key.
     *
     * @param list<string> $extensions
     * @return Result<list<array{id: int, mediaItemId: int, fileName: string, filePath: string, key: string}>>
     */
    public function unlistedSubtitleFiles(int $libraryId, array $extensions, int $afterId, int $limit): Result
    {
        $list = Json::encodeValue(array_values($extensions));
        if ($list === null) {
            return Result::invalidJsonFailure('Could not encode the subtitle extensions.');
        }
        $rows = $this->runner->fetchAll(
            "SELECT mf.id, COALESCE((SELECT vi.video_item_id FROM media_items vi WHERE vi.id = mf.media_item_id), mf.media_item_id) AS media_item_id, mf.filename, mf.file_path,
                    CASE WHEN mf.edge_hash IS NULL THEN '' ELSE :prefix || lower(hex(mf.edge_hash)) || ':' || mf.file_size END AS edge_key
               FROM media_files mf
              WHERE mf.library_id = :library AND mf.deleted_at IS NULL AND mf.media_item_id IS NOT NULL AND mf.id > :after
                AND lower(mf.file_extension) IN (SELECT value FROM json_each(:extensions))
                AND NOT EXISTS (SELECT 1 FROM media_new_subtitles n WHERE n.media_file_id = mf.id AND n.track_number IS NULL AND " . self::ON_THE_PAGE . ")
              ORDER BY mf.id LIMIT :limit",
            [
                ':prefix' => [SubtitleChecks::EDGE_KEY_PREFIX, SQLITE3_TEXT],
                ':library' => [$libraryId, SQLITE3_INTEGER],
                ':after' => [$afterId, SQLITE3_INTEGER],
                ':extensions' => [$list, SQLITE3_TEXT],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'Read the existing subtitle files of a library',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id' => RowCast::int($row['id'] ?? null),
            'mediaItemId' => RowCast::int($row['media_item_id'] ?? null),
            'fileName' => RowCast::string($row['filename'] ?? null),
            'filePath' => RowCast::string($row['file_path'] ?? null),
            'key' => RowCast::string($row['edge_key'] ?? null),
        ], $rows->getValue()));
    }

    /**
     * How many subtitle tracks MediaInfo read inside the live files of one library.
     *
     * @return Result<int>
     */
    public function trackCountOfLibrary(int $libraryId): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COALESCE(SUM(g.text_count), 0) FROM media_files mf JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
              WHERE mf.library_id = :library AND mf.deleted_at IS NULL AND mf.media_item_id IS NOT NULL',
            [':library' => [$libraryId, SQLITE3_INTEGER]],
            'Count the subtitle tracks of a library',
            self::category(),
        );
    }

    /**
     * Adds every subtitle track MediaInfo read inside the live videos of one library that the
     * page does not hold yet and whose language the settings list, by its stream order, with
     * the key {@see EmbeddedTrackChecks} gives a track: `track:`, the video's id, and `uid:`
     * with the track's UID, or `order:` with its stream order when it has none. A track's
     * language is the one MediaInfo normalized, uppercase, as {@see LIBRARY_TRACKS} reads it.
     *
     * @param list<string> $videoExtensions
     * @return Result<int> How many tracks were added.
     */
    public function listLibraryTracks(int $libraryId, array $videoExtensions, string $now, NewSubtitleSettings $settings): Result
    {
        $list = Json::encodeValue(array_values($videoExtensions));
        $languages = Json::encodeValue(array_values($settings->languages));
        if ($list === null || $languages === null) {
            return Result::invalidJsonFailure('Could not encode the video extensions or the languages.');
        }

        return $this->runner->execute(
            'INSERT INTO media_new_subtitles AS n (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, language)
             SELECT media_item_id, id, stream_order, track_key, :source, :reason, :now, language
               FROM (' . self::LIBRARY_TRACKS . ')
              WHERE (language IS NULL AND :no_language = 1) OR language IN (SELECT value FROM json_each(:languages))
              ORDER BY id, stream_order, track_id
             ' . self::TAKES_THE_ROW,
            [
                ':source' => [NewSubtitleSource::Library->value, SQLITE3_TEXT],
                ':reason' => [NewSubtitleReason::New->value, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
                ':library' => [$libraryId, SQLITE3_INTEGER],
                ':extensions' => [$list, SQLITE3_TEXT],
                ':no_language' => [$settings->listNoLanguage ? 1 : 0, SQLITE3_INTEGER],
                ':languages' => [$languages, SQLITE3_TEXT],
            ],
            'List the existing subtitle tracks of a library',
            self::category(),
        );
    }

    /**
     * How many subtitle tracks inside the live videos of one library the page holds no row of,
     * which after {@see listLibraryTracks()} are the tracks the settings leave out: those in a
     * language and those that name none.
     *
     * @param list<string> $videoExtensions
     * @return Result<array{int, int}> The tracks in a language, then the tracks that name none.
     */
    public function unlistedTrackLanguages(int $libraryId, array $videoExtensions): Result
    {
        $list = Json::encodeValue(array_values($videoExtensions));
        if ($list === null) {
            return Result::invalidJsonFailure('Could not encode the video extensions.');
        }
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one row of two sums */ COALESCE(SUM(language IS NOT NULL), 0) AS in_language, COALESCE(SUM(language IS NULL), 0) AS no_language
               FROM (' . self::LIBRARY_TRACKS . ') tracks
              WHERE NOT EXISTS (SELECT 1 FROM media_new_subtitles n WHERE n.media_file_id = tracks.id AND n.track_number = tracks.stream_order AND ' . self::ON_THE_PAGE . ')',
            [
                ':library' => [$libraryId, SQLITE3_INTEGER],
                ':extensions' => [$list, SQLITE3_TEXT],
            ],
            'Count the subtitle tracks of a library that are not listed',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? [];

        return Result::successWithArray([RowCast::int($row['in_language'] ?? null), RowCast::int($row['no_language'] ?? null)]);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    private static function rowBindings(NewSubtitleRow $row): array
    {
        return [
            ':item' => [$row->mediaItemId, SQLITE3_INTEGER],
            ':file' => [$row->mediaFileId, SQLITE3_INTEGER],
            ':track' => [$row->trackNumber, $row->trackNumber === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ':hash' => [$row->subtitleHash, SQLITE3_TEXT],
            ':source' => [$row->source->value, SQLITE3_TEXT],
            ':reason' => [$row->reason->value, SQLITE3_TEXT],
            ':listed_at' => [$row->listedAt, SQLITE3_TEXT],
            ':checked_at' => [$row->checkedAt, $row->checkedAt === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ':check_id' => [$row->checkId, $row->checkId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ':language' => [$row->language, $row->language === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ':ignored_at' => [$row->ignoredAt, $row->ignoredAt === null ? SQLITE3_NULL : SQLITE3_TEXT],
        ];
    }

    /**
     * The condition the settings put on every row of the page: a subtitle in one of Languages
     * to List, or with no language while List Subtitles with No Language is on. List Embedded
     * Subtitles is no part of it, because it decides which tracks arrive, and a track that was a
     * subtitle file the page listed before Tabularr embedded it belongs on the page while it is off.
     * The rows Tabularr's own work put on the page are left out, as {@see MADE_BY_TABULARR} says.
     */
    public static function scope(NewSubtitleSettings $settings): SqlFragment
    {
        $languages = SubtitleLanguageList::holdsOneOf('n.language', ':scope_languages', array_values($settings->languages));

        return new SqlFragment(
            '((n.language IS NULL AND :scope_no_language = 1) OR ' . $languages->sql . ') AND ' . self::ON_THE_PAGE,
            [':scope_no_language' => [$settings->listNoLanguage ? 1 : 0, SQLITE3_INTEGER], ...$languages->bindings],
        );
    }

    /**
     * The condition of the rows the settings keep and the filter matches, over
     * {@see self::PAGE_ROWS}, with the filter's status and its languages when asked, and its kind
     * of alert unless `$withAlert` is false. A row's kinds are those
     * {@see NewSubtitleAlertRepository::ALERT_KINDS} reads, so a row not read yet is Not Read.
     *
     */
    private static function where(NewSubtitleSettings $settings, NewSubtitleFilter $filter, bool $withStatus, bool $withLanguages, bool $withAlert = true): SqlFragment
    {
        $scope = self::scope($settings);
        $where = $scope->sql;
        $bindings = $scope->bindings;
        if ($withStatus && $filter->status !== null) {
            $where .= match ($filter->status) {
                NewSubtitleStatus::Waiting => ' AND n.ignored_at IS NULL AND n.checked_at IS NULL',
                NewSubtitleStatus::Checked => ' AND n.ignored_at IS NULL AND n.checked_at IS NOT NULL',
                NewSubtitleStatus::Ignored => ' AND n.ignored_at IS NOT NULL',
            };
        }
        $kind = $filter->show->titleKind();
        if ($kind !== null) {
            $where .= ' AND t.kind = :title_kind';
            $bindings[':title_kind'] = [$kind, SQLITE3_TEXT];
        }
        $where .= match ($filter->origin) {
            NewSubtitleOrigin::All => '',
            NewSubtitleOrigin::External => ' AND n.track_number IS NULL',
            NewSubtitleOrigin::Embedded => ' AND n.track_number IS NOT NULL',
        };
        if ($withLanguages && $filter->languages !== []) {
            $codes = array_values(array_filter($filter->languages, static fn(string $code): bool => $code !== NewSubtitleFilter::NO_LANGUAGE));
            $languages = SubtitleLanguageList::holdsOneOf('n.language', ':filter_languages', $codes);
            $where .= ' AND (' . $languages->sql . ' OR (:filter_no_language = 1 AND n.language IS NULL))';
            $bindings = [...$bindings, ...$languages->bindings];
            $bindings[':filter_no_language'] = [in_array(NewSubtitleFilter::NO_LANGUAGE, $filter->languages, true) ? 1 : 0, SQLITE3_INTEGER];
        }
        if ($filter->search !== '') {
            $where .= " AND (t.title LIKE :search ESCAPE '\\' OR mf.file_path LIKE :search ESCAPE '\\')";
            $bindings[':search'] = [LikePattern::contains($filter->search), SQLITE3_TEXT];
        }
        if ($withAlert && $filter->alert !== null) {
            $where .= ' AND (' . NewSubtitleAlertRepository::ALERT_KINDS . ' & :filter_alert) <> 0';
            $bindings = [...$bindings, ...NewSubtitleAlertRepository::alertKindBindings()];
            $bindings[':filter_alert'] = [$filter->alert->bit(), SQLITE3_INTEGER];
        }

        return new SqlFragment($where, $bindings);
    }

    /**
     * The condition of the rows a selection holds among the rows the settings keep.
     *
     */
    private static function selectionWhere(NewSubtitleSettings $settings, NewSubtitleSelection $selection): SqlFragment
    {
        if ($selection->filter !== null) {
            return self::where($settings, $selection->filter, true, true);
        }
        $scope = self::scope($settings);
        $bindings = $scope->bindings;
        $bindings[':selected_ids'] = [Json::encodeValue($selection->ids) ?? '[]', SQLITE3_TEXT];

        return new SqlFragment($scope->sql . ' AND n.id IN (SELECT value FROM json_each(:selected_ids))', $bindings);
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
