<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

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
     * added to the items that hold it and taken off those that do not, and nothing else of an item
     * changes, because a read-back answers that one label.
     *
     * @param array<array-key, bool> $holds remote item id to whether it holds the label, the id an
     *                                       integer key when it is digits alone, as PHP keeps it
     * @return Result<int> rows changed
     */
    public function writeReadBackLabel(int $connectionId, string $label, array $holds): Result
    {
        if ($holds === [] || trim($label) === '') {
            return Result::successWithInt(0, 'Nothing read back.', LogLevel::Debug);
        }
        $values = TitleTagRemoteMatchesFactory::create($this->runner)->values($connectionId, true, $label);
        if ($values->isFailure()) {
            return $values;
        }
        $changed = 0;
        foreach ([true, false] as $held) {
            $ids = array_keys(array_filter($holds, static fn(bool $holds): bool => $holds === $held));
            if ($ids === []) {
                continue;
            }
            $match = SqlFragment::inList('CAST(je.value AS TEXT)', $values->getValue(), new SqlPlaceholderAllocator());
            $kept = "SELECT je.value AS v FROM json_each(COALESCE(mediaserver_titles.labels_json, '[]')) je WHERE NOT ({$match->sql})";
            $expression = $held
                ? "(SELECT json_group_array(v) FROM ({$kept} UNION ALL SELECT :label))"
                : "(SELECT json_group_array(v) FROM ({$kept}))";
            $test = $held
                ? "NOT EXISTS (SELECT 1 FROM json_each(COALESCE(mediaserver_titles.labels_json, '[]')) je WHERE {$match->sql})"
                : "EXISTS (SELECT 1 FROM json_each(COALESCE(mediaserver_titles.labels_json, '[]')) je WHERE {$match->sql})";
            /* sql-identifier: the expression and the test are literals of this method over SqlFragment's bound placeholders */
            $written = $this->runner->execute(
                "UPDATE mediaserver_titles SET labels_json = {$expression}, updated_at = :now
                  WHERE connection_id = :connection_id AND remote_id IN (SELECT value FROM json_each(:ids)) AND {$test}",
                [
                    ':label' => [$label, SQLITE3_TEXT],
                    ':now' => [DbClock::now(), SQLITE3_TEXT],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':ids' => [Json::encodeValue(array_map('strval', $ids)) ?? '[]', SQLITE3_TEXT],
                ] + $match->bindings,
                'write a read-back label',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $changed += $written->getValue();
        }

        return Result::successWithInt($changed, sprintf('%s satellite row(s) read back.', CountFormatter::format($changed)), LogLevel::Debug);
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

        return Result::successWithInt($changed, sprintf('%s Servarr tag column(s) refreshed.', CountFormatter::format($changed)), LogLevel::Debug);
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
