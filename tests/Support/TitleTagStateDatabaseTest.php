<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagReads;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\State\TitleTagSource;
use PHPUnit\Framework\TestCase;

/**
 * The tag state of titles, the link records, and the history, over the production schema in
 * memory with the runtime database attached, and the three authorities that write them.
 *
 * A connection's items and the tags each holds are written into the satellite rows as a read
 * writes them, and {@see read()} records that read. Connection 1 is Plex, 2 Jellyfin, 3 Emby,
 * 4 Sonarr, 5 Radarr, and 6 Lidarr; tag N is linked Both Ways on every connection as remote key
 * `tag-N` on a media server and N on an app.
 */
abstract class TitleTagStateDatabaseTest extends TestCase
{
    use AssertsResults;

    public const int PLEX = 1;
    public const int JELLYFIN = 2;
    public const int EMBY = 3;
    public const int SONARR = 4;
    public const int RADARR = 5;
    public const int LIDARR = 6;

    private const array TYPES = [
        self::PLEX => 'plex', self::JELLYFIN => 'jellyfin', self::EMBY => 'emby',
        self::SONARR => 'sonarr', self::RADARR => 'radarr', self::LIDARR => 'lidarr',
    ];

    protected SqliteConnection $db;
    protected MainDatabase $main;
    protected LoggerInterface $logger;
    protected SqliteRunnerFactory $factory;
    protected MediaWriteTransaction $transaction;
    protected TitleTagSends $sends;
    protected TitleTagChanges $changes;
    protected TitleTagReads $reads;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $this->main->method('getDatabasePath')->willReturn(':memory:');
        $this->logger = self::createStub(LoggerInterface::class);
        $this->factory = new SqliteRunnerFactory();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->transaction = new MediaWriteTransaction($this->main, $this->logger, $this->factory);
        $this->sends = new TitleTagSends($this->main, $this->logger, $this->factory);
        $this->changes = new TitleTagChanges($this->main, $this->logger, $this->factory, $this->transaction, $this->sends);
        $this->reads = new TitleTagReads($this->main, $this->logger, $this->factory, $this->transaction, $this->changes, $this->sends);
        foreach (self::TYPES as $id => $type) {
            $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}-1', 'Lab " . ucfirst($type) . "', '{$type}')");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A tag here, linked to every connection named with the direction given.
     *
     * @param list<int> $connections
     */
    protected function tag(int $tagId, array $connections = [self::PLEX, self::JELLYFIN, self::EMBY], string $direction = 'bidirectional'): void
    {
        $this->exec("INSERT OR IGNORE INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            VALUES ({$tagId}, 'tag-{$tagId}', 'Tag {$tagId}', 'tag {$tagId}', '2026-01-01', '2026-01-01')");
        foreach ($connections as $connectionId) {
            $this->link($tagId, $connectionId, $direction);
        }
    }

    /** One link of a tag to a connection; its id is the connection id times 100 and the tag id. */
    protected function link(int $tagId, int $connectionId, string $direction = 'bidirectional'): int
    {
        $id = $connectionId * 100 + $tagId;
        $key = $this->isServer($connectionId) ? 'tag-' . $tagId : (string) $tagId;
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES ({$id}, '{$direction}', {$connectionId}, '{$key}', '{$key}', {$tagId}, '2026-01-01', '2026-01-01')");

        return $id;
    }

    protected function title(int $titleId, string $kind = 'movie'): void
    {
        $this->exec("INSERT OR IGNORE INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            VALUES ({$titleId}, 'Title {$titleId}', 'title {$titleId}', '/media/{$titleId}', '{$kind}', '2026-01-01', '2026-01-01')");
    }

    /**
     * Writes what a connection holds on a title's item, as a read writes it. A media server item
     * is `$remoteId`, by default the title id with the connection id in front, and an app item the
     * same; a Lidarr album's item is its artist.
     *
     * @param list<int> $tagIds
     */
    protected function holds(int $connectionId, int $titleId, array $tagIds, ?string $remoteId = null, ?string $artist = null, string $section = '1'): void
    {
        $this->title($titleId, $connectionId === self::LIDARR ? 'music' : 'movie');
        $remoteId ??= $connectionId . '0' . $titleId;
        $type = self::TYPES[$connectionId];
        if ($this->isServer($connectionId)) {
            $labels = json_encode(array_map(static fn(int $tag): string => 'tag-' . $tag, $tagIds));
            $kind = 'movie';
            $updated = $this->db->exec("UPDATE mediaserver_titles SET labels_json = '{$labels}'
                WHERE connection_id = {$connectionId} AND remote_id = '{$remoteId}'");
            self::assertTrue($updated);
            if ($this->db->changes() === 0) {
                $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, labels_json, created_at, updated_at)
                    VALUES ({$titleId}, {$connectionId}, '{$type}', '{$section}', '{$kind}', '{$remoteId}', '{$labels}', '2026-01-01', '2026-01-01')");
            }

            return;
        }
        $tags = json_encode(array_values($tagIds));
        $artistSql = $artist === null ? 'NULL' : "'{$artist}'";
        $this->exec("DELETE FROM mediamanager_titles WHERE connection_id = {$connectionId} AND media_title_id = {$titleId}");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, artist_remote_id, tags_json, created_at, updated_at)
            VALUES ({$titleId}, {$connectionId}, '{$type}', '{$remoteId}', {$artistSql}, '{$tags}', '2026-01-01', '2026-01-01')");
    }

    /**
     * Writes a Lidarr artist's tags on every album row of the artist, as a Lidarr read does.
     *
     * @param list<int> $tagIds
     */
    protected function artistHolds(string $artist, array $tagIds): void
    {
        $tags = json_encode(array_values($tagIds));
        $this->exec("UPDATE mediamanager_titles SET tags_json = '{$tags}' WHERE connection_id = " . self::LIDARR . " AND artist_remote_id = '{$artist}'");
    }

    /**
     * Records a fresh read of one connection's titles named, or of every title.
     *
     * @param list<int>|null $titleIds
     */
    protected function read(int $connectionId, ?array $titleIds = null, bool $fresh = true): void
    {
        self::assertSucceeded($this->reads->record($connectionId, $titleIds, $fresh));
    }

    protected function addHere(int $titleId, int $tagId): void
    {
        self::assertSucceeded($this->changes->apply([TitleTagChange::add($titleId, $tagId, TitleTagSource::person(1))]));
    }

    protected function removeHere(int $titleId, int $tagId): void
    {
        self::assertSucceeded($this->changes->apply([TitleTagChange::remove($titleId, $tagId, TitleTagSource::person(1))]));
    }

    /**
     * The tags on for a title.
     *
     * @return list<int>
     */
    protected function on(int $titleId): array
    {
        return array_values(array_map(RowCast::int(...), array_column($this->rows("SELECT tag_id FROM media_title_tags WHERE media_title_id = {$titleId} ORDER BY tag_id"), 'tag_id')));
    }

    /**
     * The send a link owes a title, as `add`, `remove`, or null, with its state.
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function owed(int $connectionId, int $titleId, int $tagId): array
    {
        $row = $this->rows('SELECT send_operation, send_state FROM tag_mapping_titles WHERE mapping_id = ' . ($connectionId * 100 + $tagId) . " AND media_title_id = {$titleId}")[0] ?? [];

        return [RowCast::nullableString($row['send_operation'] ?? null), RowCast::nullableString($row['send_state'] ?? null)];
    }

    /** What a link last confirmed on a title: 1, 0, or null with no row. */
    protected function confirmed(int $connectionId, int $titleId, int $tagId): ?int
    {
        $row = $this->rows('SELECT confirmed FROM tag_mapping_titles WHERE mapping_id = ' . ($connectionId * 100 + $tagId) . " AND media_title_id = {$titleId}")[0] ?? null;

        return $row === null ? null : RowCast::nullableInt($row['confirmed'] ?? null);
    }

    /**
     * Delivers every waiting send as the connection would take it: the satellite then holds the
     * change, as the next read finds it.
     */
    protected function deliver(?int $connectionId = null): void
    {
        $rows = $this->rows("SELECT r.media_title_id, r.send_operation, m.connection_id, m.tag_id
            FROM tag_mapping_titles r JOIN tag_mappings m ON m.id = r.mapping_id
            WHERE r.send_state = 'waiting'" . ($connectionId === null ? '' : ' AND m.connection_id = ' . $connectionId));
        foreach ($rows as $row) {
            $connection = RowCast::int($row['connection_id'] ?? null);
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $tagId = RowCast::int($row['tag_id'] ?? null);
            foreach ($this->itemsOf($connection, $titleId) as [$remoteId, $tags, $artist]) {
                $tags = $row['send_operation'] === 'add' ? array_values(array_unique([...$tags, $tagId])) : array_values(array_diff($tags, [$tagId]));
                if ($connection === self::LIDARR && $artist !== null) {
                    $this->artistHolds($artist, $tags);
                } else {
                    $this->holds($connection, $titleId, $tags, $remoteId);
                }
            }
            $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = attempts + 1 WHERE media_title_id = {$titleId}
                AND mapping_id = " . ($connection * 100 + $tagId) . " AND send_state = 'waiting'");
        }
    }

    /** @return list<array{0: string, 1: list<int>, 2: ?string}> */
    protected function itemsOf(int $connectionId, int $titleId): array
    {
        $out = [];
        if ($this->isServer($connectionId)) {
            foreach ($this->rows("SELECT remote_id, labels_json FROM mediaserver_titles WHERE connection_id = {$connectionId} AND media_title_id = {$titleId}") as $row) {
                $labels = Json::decodeArrayOrEmpty(RowCast::string($row['labels_json'] ?? null));
                $out[] = [RowCast::string($row['remote_id'] ?? null), array_values(array_map(static fn(mixed $label): int => (int) substr(RowCast::string($label), 4), $labels)), null];
            }

            return $out;
        }
        foreach ($this->rows("SELECT remote_id, artist_remote_id, tags_json FROM mediamanager_titles WHERE connection_id = {$connectionId} AND media_title_id = {$titleId}") as $row) {
            $out[] = [
                RowCast::string($row['remote_id'] ?? null),
                array_values(array_map(RowCast::int(...), Json::decodeArrayOrEmpty(RowCast::string($row['tags_json'] ?? null)))),
                RowCast::nullableString($row['artist_remote_id'] ?? null),
            ];
        }

        return $out;
    }

    protected function isServer(int $connectionId): bool
    {
        return in_array($connectionId, [self::PLEX, self::JELLYFIN, self::EMBY], true);
    }

    protected function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
