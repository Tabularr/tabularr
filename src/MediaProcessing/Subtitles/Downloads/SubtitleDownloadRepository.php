<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\NameMark;
use App\Config\Model\MediaKind;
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
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;

/**
 * Reads and writes `media_subtitle_downloads`, what a subtitle manager recorded about each
 * subtitle it downloaded, by the subtitle's content hash, finds the New Subtitles rows that
 * still owe a read of the subtitle manager's history, and keeps the rows an open page asked the
 * background to read first in `runtime.media_subtitle_download_asks`, with the time of the last pass
 * that no subtitle manager answered beside them in `runtime.media_subtitle_download_failures`.
 *
 * Every query is bound, and a page or a pass asks for a whole list of rows at once through
 * `json_each`, so one query serves any number of rows.
 */
class SubtitleDownloadRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The stored read of each of these subtitles that has one, by hash.
     *
     * @param list<string> $hashes
     * @return Result<array<string, SubtitleDownloadRecord>>
     */
    public function known(array $hashes): Result
    {
        $hashList = Json::encodeValue(array_values(array_unique($hashes)));
        if ($hashes === [] || $hashList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT d.subtitle_hash, d.outcome, d.provider, d.score, d.matches_json, d.missed_matches_json, d.action, d.asked, d.read_at, d.sync_offset_ms, d.sync_scale,
                    d.connection_id, coalesce(c.type, \'\') AS connection_type
               FROM media_subtitle_downloads d
               LEFT JOIN connections c ON c.id = d.connection_id
              WHERE d.subtitle_hash IN (SELECT value FROM json_each(:hashes))',
            [':hashes' => [$hashList, SQLITE3_TEXT]],
            NameMark::fromStars('Read the subtitle downloads of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $known = [];
        foreach ($rows->getValue() as $row) {
            $record = SubtitleDownloadRecord::fromRow($row);
            if ($record !== null) {
                $known[$record->subtitleHash] = $record;
            }
        }

        return Result::successWithArray($known);
    }

    /**
     * The stored read of the subtitle of each of these New Subtitles rows that has one, by the
     * row's id, which a request reads to know whether a row may ask its subtitle manager.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<array<int, SubtitleDownloadRecord>>
     */
    public function knownOfRows(array $newSubtitleIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT n.id AS new_subtitle_id, n.subtitle_hash AS row_hash FROM media_new_subtitles n
              WHERE n.id IN (SELECT value FROM json_each(:ids)) AND n.subtitle_hash IS NOT NULL AND n.subtitle_hash <> \'\'',
            [':ids' => [$idList, SQLITE3_TEXT]],
            NameMark::fromStars('Read the subtitle hashes of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $hashOfRow = [];
        foreach ($rows->getValue() as $row) {
            $hashOfRow[RowCast::int($row['new_subtitle_id'] ?? null)] = RowCast::string($row['row_hash'] ?? null);
        }
        $known = $this->known(array_values($hashOfRow));
        if ($known->isFailure()) {
            return $known;
        }
        $records = [];
        foreach ($hashOfRow as $id => $hash) {
            if (isset($known->getValue()[$hash])) {
                $records[$id] = $known->getValue()[$hash];
            }
        }

        return Result::successWithArray($records);
    }

    /**
     * The `connections.id` of the subtitle manager whose history a stored read of this subtitle
     * came from, or 0 when none is stored.
     *
     * @return Result<int>
     */
    public function recordedBy(string $subtitleHash): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT coalesce((SELECT connection_id FROM media_subtitle_downloads WHERE subtitle_hash = :hash), 0)',
            [':hash' => [$subtitleHash, SQLITE3_TEXT]],
            'Find the subtitle manager that recorded a download',
            self::category(),
        );
    }

    /**
     * Stores what the subtitle manager answered about one subtitle, and counts the read, so a
     * subtitle its history did not list yet is asked again only a few times.
     *
     * @return Result<int>
     */
    public function record(string $subtitleHash, int $connectionId, SubtitleDownloadAnswer $answer): Result
    {
        $found = $answer->outcome === SubtitleDownloadOutcome::Found;

        return $this->runner->execute(
            'INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, provider, score, matches_json, missed_matches_json, action, asked, read_at, sync_offset_ms, sync_scale)
             VALUES (:hash, :connection, :outcome, :provider, :score, :matches, :missed, :action, 1, :read_at, :sync_offset, :sync_scale)
             ON CONFLICT(subtitle_hash) DO UPDATE SET connection_id = excluded.connection_id, outcome = excluded.outcome,
                 provider = excluded.provider, score = excluded.score, matches_json = excluded.matches_json,
                 missed_matches_json = excluded.missed_matches_json, action = excluded.action, asked = asked + 1, read_at = excluded.read_at,
                 sync_offset_ms = excluded.sync_offset_ms, sync_scale = excluded.sync_scale',
            [
                ':hash' => [$subtitleHash, SQLITE3_TEXT],
                ':connection' => [$connectionId, SQLITE3_INTEGER],
                ':outcome' => [$answer->outcome->value, SQLITE3_TEXT],
                ':provider' => [$found ? $answer->provider : '', SQLITE3_TEXT],
                ':score' => $found && $answer->score !== null ? [$answer->score, SQLITE3_FLOAT] : [null, SQLITE3_NULL],
                ':matches' => [Json::encodeValue($found ? $answer->matches : []) ?? '[]', SQLITE3_TEXT],
                ':missed' => [Json::encodeValue($found ? $answer->missedMatches : []) ?? '[]', SQLITE3_TEXT],
                ':action' => $found ? [$answer->action->value, SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':read_at' => [DbClock::now(), SQLITE3_TEXT],
                ':sync_offset' => $found && $answer->sync !== null ? [$answer->sync->offsetMs, SQLITE3_INTEGER] : [null, SQLITE3_NULL],
                ':sync_scale' => $found && $answer->sync !== null ? [$answer->sync->scale, SQLITE3_FLOAT] : [null, SQLITE3_NULL],
            ],
            'Store a subtitle download',
            self::category(),
        );
    }

    /**
     * The waiting New Subtitles rows of subtitles Bazarr reported in the last `$windowSeconds`
     * whose history no read found yet: those with no read at all, and those it did not list that
     * were read fewer than `$mostReads` times and not in the last `$rereadSeconds`. SQLite's own
     * clock makes both bounds, in the format {@see DbClock} writes the times in.
     *
     * @return Result<list<int>> the ids of the `media_new_subtitles` rows, oldest first
     */
    public function owed(int $windowSeconds, int $mostReads, int $rereadSeconds, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT n.id FROM media_new_subtitles n
               LEFT JOIN media_subtitle_downloads d ON d.subtitle_hash = n.subtitle_hash
              WHERE n.checked_at IS NULL AND n.track_number IS NULL AND n.source_kind = :bazarr AND n.listed_at >= datetime('now', :window)
                AND (d.subtitle_hash IS NULL OR (d.outcome = :not_listed AND d.asked < :most AND d.read_at < datetime('now', :reread)))
              ORDER BY n.listed_at, n.id LIMIT :limit",
            [
                ':bazarr' => [NewSubtitleSource::Bazarr->value, SQLITE3_TEXT],
                ':window' => [sprintf('%+d seconds', -$windowSeconds), SQLITE3_TEXT],
                ':not_listed' => [SubtitleDownloadOutcome::NotListed->value, SQLITE3_TEXT],
                ':most' => [$mostReads, SQLITE3_INTEGER],
                ':reread' => [sprintf('%+d seconds', -$rereadSeconds), SQLITE3_TEXT],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'Find the subtitles whose download is still to be read',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::ids($rows->getValue()));
    }

    /**
     * The New Subtitles rows whose subtitle file may be a subtitle manager's and has no stored
     * read, as the FROM and the WHERE that {@see self::unread()} and {@see self::unreadAmong()}
     * share. It joins what {@see self::rowsToRead()} joins and keeps the kinds a subtitle manager
     * holds, so every row it names is one a pass can store a read of, and none is named forever.
     */
    private const string UNREAD = 'FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id
               LEFT JOIN media_subtitle_downloads d ON d.subtitle_hash = n.subtitle_hash
              WHERE n.track_number IS NULL AND n.subtitle_hash <> \'\' AND d.subtitle_hash IS NULL
                AND n.source_kind IN (SELECT value FROM json_each(:sources))
                AND t.kind IN (SELECT value FROM json_each(:kinds))';

    /**
     * The New Subtitles rows with no stored read at all, whatever listed them and however long
     * ago, the waiting ones first and the newest listed first. These are the subtitles that were
     * on the page before a subtitle manager connection existed and the ones a scan found.
     *
     * @return Result<list<int>> the ids of the `media_new_subtitles` rows
     */
    public function unread(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT n.id ' . self::UNREAD . ' ORDER BY n.checked_at IS NOT NULL, n.listed_at DESC, n.id DESC LIMIT :limit',
            [...self::unreadBindings(), ':limit' => [$limit, SQLITE3_INTEGER]],
            'Find the subtitles whose download was never read',
            self::category(),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::ids($rows->getValue()));
    }

    /**
     * The rows among these that have no stored read and that a pass can store one of, which the
     * New Subtitles page says of each such row.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<list<int>>
     */
    public function unreadAmong(array $newSubtitleIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT n.id ' . self::UNREAD . ' AND n.id IN (SELECT value FROM json_each(:ids)) ORDER BY n.id',
            [...self::unreadBindings(), ':ids' => [$idList, SQLITE3_TEXT]],
            'Find the subtitles of a page whose download is not read yet',
            self::category(),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::ids($rows->getValue()));
    }

    /**
     * Records that an open New Subtitles page asked for a read of these rows, in
     * `runtime.media_subtitle_download_asks`. A row already asked for keeps its time, so a page
     * that is drawn again does not move its rows to the back, and does not bring forward a row
     * whose read waits until Tabularr asks again, as {@see self::askAgainAfter()} says.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<int> the rows written
     */
    public function ask(array $newSubtitleIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithInt(0);
        }

        return $this->runner->execute(
            'INSERT OR IGNORE INTO "runtime"."media_subtitle_download_asks" (new_subtitle_id, asked_at)
             SELECT value, :now FROM json_each(:ids)',
            [':ids' => [$idList, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'Record the subtitles a page asked the background to read',
            self::category(),
        );
    }

    /**
     * The rows an open page asked for whose time has come, the first asked first. An ask whose
     * read waits until Tabularr asks again is left out until then.
     *
     * @return Result<list<int>> the ids of the `media_new_subtitles` rows
     */
    public function asked(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT new_subtitle_id AS id FROM "runtime"."media_subtitle_download_asks" WHERE asked_at <= :now
              ORDER BY asked_at, new_subtitle_id LIMIT :limit',
            [':limit' => [$limit, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'Read the subtitles a page asked the background to read',
            self::category(),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::ids($rows->getValue()));
    }

    /**
     * Keeps the asks of these rows until `$seconds` from now, after a pass that no subtitle
     * manager answered, so the background asks about them again then and not at every drawing of
     * a page, and the page says when. The time is the ask's own, `asked_at`, which a later ask of
     * a page leaves as it is. The ask of a row that is gone is ended, because nothing reads it.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<int> the asks kept
     */
    public function askAgainAfter(array $newSubtitleIds, int $seconds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithInt(0);
        }
        $ended = $this->runner->execute(
            'DELETE FROM "runtime"."media_subtitle_download_asks" WHERE new_subtitle_id IN (SELECT value FROM json_each(:ids))
                AND new_subtitle_id NOT IN (SELECT id FROM media_new_subtitles)',
            [':ids' => [$idList, SQLITE3_TEXT]],
            'End the asks of subtitles that are gone',
            self::category(),
        );
        if ($ended->isFailure()) {
            return $ended;
        }

        return $this->runner->execute(
            'UPDATE "runtime"."media_subtitle_download_asks" SET asked_at = :at WHERE new_subtitle_id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$idList, SQLITE3_TEXT], ':at' => [DbClock::fromTimestamp(time() + $seconds), SQLITE3_TEXT]],
            'Keep the asks of subtitles no subtitle manager answered until Tabularr asks again',
            self::category(),
        );
    }

    /**
     * When the background asks again about each of these rows whose last read no subtitle manager
     * answered, by row id, as {@see self::askAgainAfter()} kept it. A row whose ask is due, or that
     * has none, is left out.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<array<int, string>> the times, as `media_new_subtitles` ids to UTC datetimes
     */
    public function askedAgainAt(array $newSubtitleIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT new_subtitle_id AS id, asked_at FROM "runtime"."media_subtitle_download_asks"
              WHERE new_subtitle_id IN (SELECT value FROM json_each(:ids)) AND asked_at > :now',
            [':ids' => [$idList, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'Read when the background asks again about subtitles no subtitle manager answered',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $times = [];
        foreach ($rows->getValue() as $row) {
            $times[RowCast::int($row['id'] ?? null)] = RowCast::string($row['asked_at'] ?? null);
        }

        return Result::successWithArray($times);
    }

    /**
     * Ends the asks of these rows once their pass ended, whether or not it stored a read, because
     * a row that still has none is read again with the others that have none.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<int> the rows removed
     */
    public function endAsks(array $newSubtitleIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($newSubtitleIds)));
        if ($newSubtitleIds === [] || $idList === null) {
            return Result::successWithInt(0);
        }

        return $this->runner->execute(
            'DELETE FROM "runtime"."media_subtitle_download_asks" WHERE new_subtitle_id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$idList, SQLITE3_TEXT]],
            'End the asks of subtitles a pass read',
            self::category(),
        );
    }

    /**
     * How many seconds ago the last pass that no subtitle manager answered ended, as
     * {@see self::recordAway()} kept it in `runtime.media_subtitle_download_failures`, or null when no
     * such pass is kept, because a pass stored a read since or none failed.
     *
     * @return Result<int|null>
     */
    public function secondsSinceAway(): Result
    {
        // The database's clock measures the seconds, as it wrote the time with the same clock.
        $rows = $this->runner->fetchAll(
            "SELECT max(0, CAST(strftime('%s', 'now') AS INTEGER) - CAST(strftime('%s', failed_at) AS INTEGER)) AS seconds
             FROM \"runtime\".\"media_subtitle_download_failures\" WHERE id = 1 AND strftime('%s', failed_at) IS NOT NULL",
            [],
            'Read when a subtitle manager last did not answer',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $seconds = $rows->getValue()[0]['seconds'] ?? null;

        return Result::successWithNullableInt($seconds === null ? null : RowCast::int($seconds), '', LogLevel::Debug);
    }

    /**
     * Keeps the time of a pass that no subtitle manager answered, so the background reads only the
     * rows a page asks for until five minutes after it, across a restart of the background runner.
     *
     * @return Result<int>
     */
    public function recordAway(): Result
    {
        return $this->runner->execute(
            'INSERT INTO "runtime"."media_subtitle_download_failures" (id, failed_at) VALUES (1, :now)
             ON CONFLICT(id) DO UPDATE SET failed_at = excluded.failed_at',
            [':now' => [DbClock::now(), SQLITE3_TEXT]],
            'Keep the time a subtitle manager did not answer',
            self::category(),
        );
    }

    /**
     * Forgets the time of the last pass that no subtitle manager answered, once a pass stored a read.
     *
     * @return Result<int>
     */
    public function endAway(): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."media_subtitle_download_failures" WHERE id = 1',
            [],
            'Forget the time a subtitle manager did not answer',
            self::category(),
        );
    }

    /** @return array<string, array{string, int}> */
    private static function unreadBindings(): array
    {
        return [
            ':sources' => [Json::encodeValue(NewSubtitleSource::fromASubtitleManager()) ?? '[]', SQLITE3_TEXT],
            ':kinds' => [Json::encodeValue([MediaKind::Series->value, MediaKind::Movie->value]) ?? '[]', SQLITE3_TEXT],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows);
    }

    /**
     * What a read needs of each of these New Subtitles rows whose subtitle file may be a
     * subtitle manager's, as {@see NewSubtitleSource::mayComeFromASubtitleManager()} says: the
     * subtitle's hash and path, and its video's media item and title.
     *
     * @param list<int> $ids
     * @return Result<list<array{id: int, hash: string, path: string, itemId: int, titleId: int, kind: string}>>
     */
    public function rowsToRead(array $ids): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($ids)));
        $sources = Json::encodeValue(NewSubtitleSource::fromASubtitleManager());
        if ($ids === [] || $idList === null || $sources === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT n.id, n.subtitle_hash, mf.file_path, n.media_item_id, i.media_title_id, coalesce(t.kind, \'\') AS kind
               FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               JOIN media_items i ON i.id = n.media_item_id
               JOIN media_titles t ON t.id = i.media_title_id
              WHERE n.id IN (SELECT value FROM json_each(:ids)) AND n.track_number IS NULL
                AND n.source_kind IN (SELECT value FROM json_each(:sources))
              ORDER BY n.id',
            [':ids' => [$idList, SQLITE3_TEXT], ':sources' => [$sources, SQLITE3_TEXT]],
            'Read the subtitles whose download is to be read',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id' => RowCast::int($row['id'] ?? null),
            'hash' => RowCast::string($row['subtitle_hash'] ?? null),
            'path' => RowCast::string($row['file_path'] ?? null),
            'itemId' => RowCast::int($row['media_item_id'] ?? null),
            'titleId' => RowCast::int($row['media_title_id'] ?? null),
            'kind' => RowCast::string($row['kind'] ?? null),
        ], $rows->getValue()));
    }

    /**
     * The paths of the other files on disk of the media item that New Subtitles row `$id` belongs
     * to, its video among them, which {@see SubtitleRequestNames} reads the video's name from.
     *
     * @return Result<list<string>>
     */
    public function pathsBeside(int $id): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT o.file_path
               FROM media_new_subtitles n
               JOIN media_files o ON o.media_item_id = n.media_item_id AND o.id <> n.media_file_id AND o.deleted_at IS NULL
              WHERE n.id = :id
              ORDER BY o.id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'Read the files beside a subtitle a request names',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['file_path'] ?? null), $rows->getValue()));
    }

    /**
     * The ids the media manager connection holds for the video of a media item: the episode ids
     * of the entries the item plays, or the title's own id, as Sonarr and Radarr answered them.
     *
     * @return Result<list<string>>
     */
    public function remoteIds(int $mediaManagerConnectionId, int $itemId, int $titleId, bool $episodes): Result
    {
        $rows = $episodes
            ? $this->runner->fetchAll(
                'SELECT me.remote_id FROM media_entry_items ei
                   JOIN mediamanager_entries me ON me.media_entry_id = ei.media_entry_id
                  WHERE ei.media_item_id = :item AND me.connection_id = :connection AND me.remote_id IS NOT NULL AND me.remote_id <> \'\'
                  ORDER BY ei.position',
                [':item' => [$itemId, SQLITE3_INTEGER], ':connection' => [$mediaManagerConnectionId, SQLITE3_INTEGER]],
                'Read the episode IDs of a video',
                self::category(),
            )
            : $this->runner->fetchAll(
                'SELECT remote_id FROM mediamanager_titles
                  WHERE media_title_id = :title AND connection_id = :connection AND remote_id IS NOT NULL AND remote_id <> \'\'',
                [':title' => [$titleId, SQLITE3_INTEGER], ':connection' => [$mediaManagerConnectionId, SQLITE3_INTEGER]],
                'Read the movie ID of a video',
                self::category(),
            );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_values(array_unique(array_map(
            static fn(array $row): string => RowCast::string($row['remote_id'] ?? null),
            $rows->getValue(),
        ))));
    }

    /**
     * The `connections.id` of the live connection with this connection key, or 0 when no row
     * has it yet.
     *
     * @return Result<int>
     */
    public function connectionId(string $configKey): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT coalesce((SELECT id FROM connections WHERE config_key = :key AND deleted_at IS NULL), 0)',
            [':key' => [$configKey, SQLITE3_TEXT]],
            'Find the row of a connection',
            self::category(),
        );
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
