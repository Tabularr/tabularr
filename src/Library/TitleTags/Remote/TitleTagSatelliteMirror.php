<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * Writes what a connection answered about its items' tags into the satellite columns, and finds
 * the items a send addresses.
 *
 * `mediamanager_titles.tags_json` holds numeric tag ids and `mediaserver_titles.labels_json` holds
 * label names. Only a read and an answer write them, never a request, so the satellite says what
 * the connection held when it last answered, which the read rule of {@see
 * \App\Library\TitleTags\State\TitleTagReads} compares with what each link confirmed.
 */
final class TitleTagSatelliteMirror
{
    /** How many rows a read-back reads at once, so a library section never has all its labels in memory. */
    private const int READ_BACK_ROWS = 500;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Writes the tags a Sonarr, Radarr, or Lidarr answer reported for each item into the
     * satellite, which is a read of those items, and names every title whose row it wrote: for a
     * Lidarr artist, every album of the artist.
     *
     * @param list<RemoteTagItemState> $reported
     * @return Result<list<int>>
     */
    public function writeReportedMediaManagerTags(int $connectionId, array $reported): Result
    {
        $tagsByRemoteId = [];
        foreach ($reported as $state) {
            $tagsByRemoteId[$state->remoteId] = array_map(Cast::toInt(...), $state->tagKeys);
        }
        $written = $this->writeMediaManagerTags($connectionId, $tagsByRemoteId);
        if ($written->isFailure()) {
            return $written;
        }
        $column = $this->itemIdColumn($connectionId);
        if ($column->isFailure()) {
            return $column;
        }
        $itemId = $column->getValue();
        /* sql-identifier: itemIdColumn() names one of two literal columns */
        $titles = $this->runner->fetchAll(
            "SELECT DISTINCT media_title_id FROM mediamanager_titles
              WHERE connection_id = :connection_id AND media_title_id IS NOT NULL
                AND {$itemId} IN (SELECT value FROM json_each(:ids))",
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':ids' => [Json::encodeValue(array_map('strval', array_keys($tagsByRemoteId))) ?? '[]', SQLITE3_TEXT],
            ],
            'titles of the answered items',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $titles->getValue()));
    }

    /**
     * Writes the tags a Jellyfin or Emby read after a write reported for each item into the
     * satellite, which is a read of those items, and names the titles of the items.
     *
     * @param list<RemoteTagItemState> $reported
     * @return Result<list<int>>
     */
    public function writeReportedLabels(int $connectionId, array $reported): Result
    {
        $now = DbClock::now();
        $titles = [];
        foreach ($reported as $state) {
            $labels = Json::encodeValue(array_values($state->tagKeys));
            if ($labels === null) {
                return Result::invalidJsonFailure('Could not encode mediaserver_titles.labels_json as JSON: ' . json_last_error_msg());
            }
            $written = $this->runner->execute(
                'UPDATE mediaserver_titles SET labels_json = :labels, updated_at = :now
                  WHERE connection_id = :connection_id AND remote_id = :remote_id',
                [
                    ':labels' => [$labels, SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_TEXT],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':remote_id' => [$state->remoteId, SQLITE3_TEXT],
                ],
                'write the answered labels',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $titles[$state->mediaTitleId] = $state->mediaTitleId;
        }

        return Result::successWithArray(array_values($titles));
    }

    /**
     * Writes what a read-back of one label said each item holds into the satellite: the label is
     * added to the items that hold it, spelled as the server's catalog spells it, which for a link
     * keyed by a label's number is the label's name. Every spelling of it goes from the items that
     * do not, and nothing else of an item changes, because a read-back answers that one label.
     *
     * @param array<array-key, bool> $holds remote item id to whether it holds the label, the id an
     *                                       integer key when it is digits alone, as PHP keeps it
     * @return Result<int> rows changed
     */
    public function writeReadBackLabel(int $connectionId, string $label, array $holds): Result
    {
        $labels = $this->startReadBack($connectionId, [$label], array_map(strval(...), array_keys($holds)));

        return $labels->isFailure() ? $labels : $this->writeReadBackChanges($labels->getValue(), $labels->getValue()->changes([$label => $holds]));
    }

    /**
     * Reads which of the labels each item's row holds now, before a read-back asks for them, and
     * how each label is spelled, for {@see writeReadBackChanges()} to write its answers. A row
     * whose labels are not a JSON list is left out, rather than read as holding none, and so is a
     * blank label.
     *
     * @param list<string> $labels the link keys
     * @param list<string> $remoteIds
     * @return Result<ReadBackLabels>
     */
    public function startReadBack(int $connectionId, array $labels, array $remoteIds): Result
    {
        $matches = TitleTagRemoteMatchesFactory::create($this->runner);
        $spelled = [];
        foreach ($remoteIds === [] ? [] : $labels as $key) {
            if (trim($key) === '') {
                continue;
            }
            $values = $matches->values($connectionId, true, $key);
            if ($values->isFailure()) {
                return $values;
            }
            $label = $matches->serverLabel($connectionId, $key);
            if ($label->isFailure()) {
                return $label;
            }
            $spelled[$key] = ['spellings' => array_fill_keys($values->getValue(), true), 'label' => $label->getValue()];
        }
        $started = new ReadBackLabels($connectionId, $spelled);
        foreach ($spelled === [] ? [] : array_chunk($remoteIds, self::READ_BACK_ROWS) as $chunk) {
            $rows = $this->labelRows($connectionId, $chunk);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $started->add($row['remote_id'], $row['labels']);
            }
        }

        return Result::successWithObject($started, 'The labels held before the read-back were read.', LogLevel::Debug);
    }

    /**
     * Writes what an answer of a read-back changes into the satellite, inside the caller's
     * transaction, reading each changed row again, because another writer may have changed it
     * since the read-back began. {@see ReadBackLabels::after()} says what becomes of its labels.
     *
     * @param array<array-key, array<array-key, bool>> $changes as {@see ReadBackLabels::changes()} gives them
     * @return Result<int> rows changed
     */
    public function writeReadBackChanges(ReadBackLabels $labels, array $changes): Result
    {
        $now = DbClock::now();
        $changed = 0;
        foreach (array_chunk(array_map(strval(...), array_keys($changes)), self::READ_BACK_ROWS) as $chunk) {
            $rows = $this->labelRows($labels->connectionId, $chunk);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $next = $labels->after($row['remote_id'], $row['labels'], $changes[$row['remote_id']] ?? []);
                if ($next === $row['labels']) {
                    continue;
                }
                $written = $this->runner->execute(
                    'UPDATE mediaserver_titles SET labels_json = :labels, updated_at = :now WHERE id = :id',
                    [
                        ':labels' => [Json::encodeValue($next) ?? '[]', SQLITE3_TEXT],
                        ':now' => [$now, SQLITE3_TEXT],
                        ':id' => [$row['id'], SQLITE3_INTEGER],
                    ],
                    'write a read-back label',
                    LogCategory::forClass(self::class),
                );
                if ($written->isFailure()) {
                    return $written;
                }
                $changed++;
            }
        }

        return Result::successWithInt($changed, sprintf('%s read back.', CountFormatter::withNoun($changed, 'satellite row', 'satellite rows')), LogLevel::Debug);
    }

    /**
     * The labels each item's row holds, without a row whose labels are not a JSON list.
     *
     * @param list<string> $remoteIds
     * @return Result<list<array{id: int, remote_id: string, labels: list<string>}>>
     */
    private function labelRows(int $connectionId, array $remoteIds): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, remote_id, COALESCE(labels_json, '[]') AS labels_json FROM mediaserver_titles
              WHERE connection_id = :connection_id AND remote_id IN (SELECT value FROM json_each(:ids))",
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':ids' => [Json::encodeValue($remoteIds) ?? '[]', SQLITE3_TEXT],
            ],
            'labels to read back',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $decoded = Json::decodeValue(RowCast::string($row['labels_json'] ?? null), $error);
            if ($error !== null || !is_array($decoded)) {
                continue;
            }
            $out[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'remote_id' => RowCast::string($row['remote_id'] ?? null),
                'labels' => array_values(array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $decoded)),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * The remote identity of each title on one connection, one item per satellite row.
     *
     * A title with no satellite row on the connection has no item, because no write can
     * reach it there. A Plex title has one row per library section that holds it. A Lidarr
     * item is the row's artist, so titles of one artist share it. A Sonarr or Radarr item
     * carries the title folder and whether another title keeps the same id.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<list<RemoteTagItem>>
     */
    public function itemsFor(int $connectionId, bool $isMediaManager, array $mediaTitleIds): Result
    {
        if ($mediaTitleIds === []) {
            return Result::successWithArray([]);
        }
        $itemId = 'remote_id';
        if ($isMediaManager) {
            $column = $this->itemIdColumn($connectionId);
            if ($column->isFailure()) {
                return $column;
            }
            $itemId = $column->getValue();
        }
        $placeholders = [];
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        foreach (array_values($mediaTitleIds) as $index => $id) {
            $placeholder = ':title' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
        }
        $inList = '(' . implode(', ', $placeholders) . ')';

        $shared = $itemId === 'remote_id'
            ? 'EXISTS (SELECT 1 FROM mediamanager_titles other
                        WHERE other.connection_id = mm.connection_id AND other.remote_id = mm.remote_id
                          AND other.media_title_id <> mm.media_title_id)'
            : '0';
        $sql = $isMediaManager
            ? "SELECT mm.media_title_id, mm.{$itemId} AS remote_id,
                      NULL AS remote_library_id, NULL AS library_type, mm.connection_id,
                      mt.title_path, {$shared} AS shares_remote_item,
                      CASE mm.service WHEN 'sonarr' THEN mm.tvdb_id WHEN 'radarr' THEN mm.tmdb_id
                                      WHEN 'lidarr' THEN mm.musicbrainz_artist_id END AS external_id
                 FROM mediamanager_titles mm
                 LEFT JOIN media_titles mt ON mt.id = mm.media_title_id
                WHERE mm.connection_id = :connection_id AND mm.{$itemId} IS NOT NULL
                  AND mm.media_title_id IN {$inList}"
            : "SELECT media_title_id, remote_id, remote_library_id, library_type, connection_id,
                      NULL AS title_path, 0 AS shares_remote_item, NULL AS external_id
                 FROM mediaserver_titles labeled
                WHERE connection_id = :connection_id AND remote_id IS NOT NULL
                  AND " . TitleTagMappingScopeSql::takesLabels('labeled') . "
                  AND media_title_id IN {$inList}";

        /* sql-identifier: itemIdColumn() names one of two literal columns, $shared is one of two literal expressions and takesLabels() literal title kinds, over a run of named placeholders, one per bound id */
        $fetched = $this->runner->fetchAll($sql, $bindings, 'push targets', LogCategory::forClass(self::class));
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $items = [];
        foreach ($fetched->getValue() as $row) {
            if (RowCast::int($row['connection_id'] ?? null) !== $connectionId) {
                return Result::databaseFailure('Remote tag targets were refused because a satellite belongs to a different connection.', LogLevel::Warning);
            }
            $remoteId = RowCast::string($row['remote_id'] ?? null);
            if ($remoteId === '') {
                continue;
            }
            $items[] = new RemoteTagItem(
                RowCast::int($row['media_title_id'] ?? null),
                $remoteId,
                RowCast::nullableString($row['remote_library_id'] ?? null),
                RowCast::nullableString($row['library_type'] ?? null),
                RowCast::nullableString($row['title_path'] ?? null),
                RowCast::bool($row['shares_remote_item'] ?? null),
                self::providerId(RowCast::nullableString($row['external_id'] ?? null)),
            );
        }

        return Result::successWithArray($items);
    }

    /** The id a title has at its provider, or null where the row holds none, which a zero also says. */
    private static function providerId(?string $stored): ?string
    {
        $id = trim((string) $stored);

        return $id === '' || $id === '0' ? null : $id;
    }

    /**
     * The connection's `mediamanager_titles` rows as remote item id to stored tag ids.
     *
     * PHP folds an all-digit array key to an integer, so the key type is `array-key`
     * rather than the string the remote id reads as. Rows of one Lidarr artist that disagree
     * read as tag id 0, which no app uses, so a refresh rewrites them all.
     *
     * @return Result<array<array-key, list<int>>>
     */
    public function mediaManagerTagsByRemoteId(int $connectionId): Result
    {
        $column = $this->itemIdColumn($connectionId);
        if ($column->isFailure()) {
            return $column;
        }
        $itemId = $column->getValue();
        /* sql-identifier: itemIdColumn() names one of two literal columns */
        $fetched = $this->runner->fetchAll(
            "SELECT id, {$itemId} AS remote_id, tags_json FROM mediamanager_titles
              WHERE connection_id = :connection_id AND {$itemId} IS NOT NULL",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'mediaManagerTagsByRemoteId',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $remoteId = RowCast::int($row['remote_id'] ?? null);
            if ($remoteId < 1) {
                continue;
            }
            $tags = [];
            $tagsJson = RowCast::string($row['tags_json'] ?? null);
            $decodedTags = trim($tagsJson) === '' ? [] : Json::decodeValue($tagsJson, $jsonError);
            if (!is_array($decodedTags)) {
                $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'tags_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no tags'), LogCategory::forClass(self::class));
                $decodedTags = [];
            }
            foreach ($decodedTags as $value) {
                $tags[] = Cast::toInt($value);
            }
            sort($tags);
            $key = (string) $remoteId;
            $out[$key] = isset($out[$key]) && $out[$key] !== $tags ? [0] : $tags;
        }

        return Result::successWithArray($out);
    }

    /**
     * Writes the whole `tags` column for the named remote item ids.
     *
     * Only a refresh whose snapshot covers every remote tag uses it, which is what lets a tag
     * removed remotely disappear locally rather than linger.
     *
     * @param array<array-key, list<int>> $tagsByRemoteId
     * @return Result<int> rows changed
     */
    public function writeMediaManagerTags(int $connectionId, array $tagsByRemoteId): Result
    {
        if ($tagsByRemoteId === []) {
            return Result::successWithInt(0, 'Nothing to write.', LogLevel::Debug);
        }
        $column = $this->itemIdColumn($connectionId);
        if ($column->isFailure()) {
            return $column;
        }
        $itemId = $column->getValue();

        $now = DbClock::now();
        $changed = 0;
        foreach ($tagsByRemoteId as $remoteId => $tags) {
            $tagsJson = Json::encodeValue(array_values($tags));
            if ($tagsJson === null) {
                return Result::invalidJsonFailure('Could not encode mediamanager_titles.tags_json as JSON: ' . json_last_error_msg());
            }

            /* sql-identifier: itemIdColumn() names one of two literal columns */
            $result = $this->runner->execute(
                "UPDATE mediamanager_titles
                    SET tags_json = :tags, updated_at = :now
                  WHERE connection_id = :connection_id AND {$itemId} = :remote_id",
                [
                    ':tags' => [$tagsJson, SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_TEXT],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':remote_id' => [(string) Cast::toInt($remoteId), SQLITE3_TEXT],
                ],
                'writeMediaManagerTags',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $changed += $result->getValue();
        }

        return Result::successWithInt($changed, sprintf('%s refreshed.', CountFormatter::withNoun($changed, 'Servarr tag column', 'Servarr tag columns')), LogLevel::Debug);
    }

    /**
     * The `mediamanager_titles` column holding the id the app's tag editor takes.
     *
     * Lidarr tags an artist while its satellite row describes an album, and only its rows
     * carry an artist id. A row of such a connection with no artist id has no item.
     *
     * @return Result<string>
     */
    private function itemIdColumn(int $connectionId): Result
    {
        $artists = $this->runner->exists(
            'SELECT 1 FROM mediamanager_titles
              WHERE connection_id = :connection_id AND artist_remote_id IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'tag item column',
            LogCategory::forClass(self::class),
        );
        if ($artists->isFailure()) {
            return $artists;
        }

        $column = $artists->getValue() ? 'artist_remote_id' : 'remote_id';

        return Result::successWithString($column, 'Tag items are read from ' . $column . '.', LogLevel::Debug);
    }
}
