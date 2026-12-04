<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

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
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * Keeps the local copy of a remote tag column in step with what the app just did or
 * just read.
 *
 * `mediamanager_titles.tags_json` holds numeric tag ids and `mediaserver_titles.labels_json` holds
 * label names, so a value written here is a `RemoteTagIdentity::$key` and the bind
 * type follows the column. A push that is not mirrored leaves the next inbound sweep
 * reading the state from before the push and undoing the change the user just made.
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
     * Writes what one push left on the remote into the satellite rows it reached.
     *
     * A `mediamanager_titles` row the remote answered for takes the reported tags whole. Every
     * other accepted title takes the requested change, because Plex answers no state.
     *
     * @return Result<int> rows changed
     */
    public function mirrorOutcome(
        bool $isMediaManager,
        int $connectionId,
        RemoteTagApplyOutcome $outcome,
        string $tagKey,
        RemoteTagOperation $operation,
    ): Result {
        $reportedTags = [];
        $reportedTitles = [];
        if ($isMediaManager) {
            foreach ($outcome->reported as $state) {
                $reportedTags[$state->remoteId] = array_map(Cast::toInt(...), $state->tagKeys);
                $reportedTitles[$state->mediaTitleId] = true;
            }
        }

        $written = $this->writeMediaManagerTags($connectionId, $reportedTags);
        if ($written->isFailure()) {
            return $written;
        }
        $requested = $this->mirrorPush(
            $isMediaManager,
            $connectionId,
            array_values(array_filter(
                $outcome->acceptedTitleIds,
                static fn(int $id): bool => !isset($reportedTitles[$id]),
            )),
            $tagKey,
            $operation,
        );
        if ($requested->isFailure()) {
            return $requested;
        }

        $changed = $written->getValue() + $requested->getValue();

        return Result::successWithInt($changed, sprintf('%s satellite row(s) mirrored.', CountFormatter::format($changed)), LogLevel::Debug);
    }

    /**
     * Adds or removes one remote tag on the satellite rows of the pushed titles.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<int> rows changed
     */
    public function mirrorPush(
        bool $isMediaManager,
        int $connectionId,
        array $mediaTitleIds,
        string $tagKey,
        RemoteTagOperation $operation,
    ): Result {
        $mediaTitleIds = array_values(array_unique(array_filter(
            $mediaTitleIds,
            static fn(int $id): bool => $id > 0,
        )));
        if ($mediaTitleIds === [] || trim($tagKey) === '') {
            return Result::successWithInt(0, 'Nothing to mirror.', LogLevel::Debug);
        }

        $values = $isMediaManager
            ? Result::successWithArray([$tagKey])
            : TitleTagRemoteMatchesFactory::create($this->runner)->values($connectionId, true, $tagKey);
        if ($values->isFailure()) {
            return $values;
        }
        $match = SqlFragment::inList('CAST(je.value AS TEXT)', $values->getValue(), new SqlPlaceholderAllocator());
        $changed = 0;
        foreach (array_chunk($mediaTitleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $bindings = [
                ':typed_key' => $isMediaManager ? [Cast::toInt($tagKey), SQLITE3_INTEGER] : [$tagKey, SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ] + $match->bindings;
            foreach ($chunk as $index => $id) {
                $placeholder = ':title' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }

            /* sql-identifier: updateSql() picks one of this class's literal statements, over a run of named placeholders, one per bound id */
            $result = $this->runner->execute(
                $this->updateSql($isMediaManager, $operation, $match)
                . ' AND media_title_id IN (' . implode(', ', $placeholders) . ')',
                $bindings,
                'mirror tag push',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $changed += $result->getValue();
        }

        return Result::successWithInt($changed, sprintf('%s satellite row(s) mirrored.', CountFormatter::format($changed)), LogLevel::Debug);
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

    /**
     * The UPDATE that adds or removes one value from a JSON array column.
     *
     * An add filters the value out first and appends it once, so a repeated push cannot store
     * it twice. A remove filters it out and leaves an empty array rather than null. Servarr
     * matches exactly because its values are ids, and the media servers match
     * case-insensitively because Plex and Emby both fold case on a label.
     */
    private function updateSql(bool $isMediaManager, RemoteTagOperation $operation, SqlFragment $match): string
    {
        $table = $isMediaManager ? 'mediamanager_titles' : 'mediaserver_titles';
        $column = $isMediaManager ? 'tags_json' : 'labels_json';
        $kept = "SELECT je.value AS v FROM json_each(COALESCE({$table}.{$column}, '[]')) je WHERE NOT ({$match->sql})";
        $expression = $operation === RemoteTagOperation::Add
            ? "(SELECT json_group_array(v) FROM ({$kept} UNION ALL SELECT :typed_key))"
            : "(SELECT json_group_array(v) FROM ({$kept}))";

        return "UPDATE {$table}
                   SET {$column} = {$expression}, updated_at = :now
                 WHERE connection_id = :connection_id";
    }
}
