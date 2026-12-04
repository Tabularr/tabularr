<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\MediaManagerLookupRepository;
use PHPUnit\Framework\TestCase;

final class MediaManagerLookupRepositoryTest extends TestCase
{
    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE mediamanager_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL
            )',
        );
        $db->exec(
            'CREATE TABLE mediamanager_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                remote_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0
            )',
        );
        $db->exec(
            'CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                type TEXT NOT NULL,
                deleted_at TEXT,
                enabled INTEGER NOT NULL DEFAULT 1
            )',
        );
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        // A title's Servarr connection now lives on the mediamanager_titles satellite.
        $db->exec(
            'CREATE TABLE mediamanager_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                UNIQUE(media_title_id, connection_id)
            )',
        );
        return $db;
    }

    private function createRepository(SqliteConnection $db): MediaManagerLookupRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);

        return new MediaManagerLookupRepository($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    /** One connection per service, well clear of the ids the connection-map tests insert. */
    private function connectionFor(SqliteConnection $db, string $type): int
    {
        $id = 900 + (int) array_search($type, ['sonarr', 'radarr', 'lidarr'], true);
        self::assertNotFalse($db->exec(
            "INSERT OR IGNORE INTO connections (id, name, type) VALUES ({$id}, '{$type} instance', '{$type}')",
        ));

        return $id;
    }

    private function insertTag(SqliteConnection $db, int $servarrTagId, string $type, string $name): void
    {
        $connectionId = $this->connectionFor($db, $type);
        $stmt = $db->prepare(
            'INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (:conn, :type, :tag_id, :name)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':tag_id', (string) $servarrTagId, SQLITE3_TEXT);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
    }

    private function insertCustomFormat(SqliteConnection $db, int $cfId, string $type, string $name): void
    {
        $connectionId = $this->connectionFor($db, $type);
        $stmt = $db->prepare(
            'INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name) VALUES (:conn, :cf_id, :name)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':cf_id', $cfId, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
    }

    private function insertConnection(SqliteConnection $db, int $id, string $type, int $isDeleted = 0): void
    {
        $stmt = $db->prepare(
            'INSERT INTO connections (id, name, type, deleted_at) VALUES (:id, :name, :type, :deleted_at)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':name', $type . ' instance', SQLITE3_TEXT);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $isDeleted !== 0 ? '2026-01-01 00:00:00' : null, $isDeleted !== 0 ? SQLITE3_TEXT : SQLITE3_NULL);
        $result = $stmt->execute();
        self::assertNotFalse($result);
    }

    private function insertTitle(SqliteConnection $db, int $id, ?int $connectionId): void
    {
        $stmt = $db->prepare('INSERT INTO media_titles (id) VALUES (:id)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        self::assertNotFalse($stmt->execute());

        if ($connectionId === null) {
            return;
        }
        $sat = $db->prepare('INSERT INTO mediamanager_titles (media_title_id, connection_id) VALUES (:mt, :cid)');
        self::assertNotFalse($sat);
        $sat->bindValue(':mt', $id, SQLITE3_INTEGER);
        $sat->bindValue(':cid', $connectionId, SQLITE3_INTEGER);
        self::assertNotFalse($sat->execute());
    }

    // loadTagMapsByType()

    public function testLoadTagMapsByTypeReturnsEmptyWhenNoRows(): void
    {
        $repo = $this->createRepository($this->createInMemoryDb());

        $r = $repo->loadTagMapsByType();
        self::assertTrue($r->isSuccess());
        self::assertSame([], $r->getValue());
    }

    public function testLoadTagMapsByTypeKeysByServarrType(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertTag($db, 10, 'sonarr', 'HDTV-1080p');
        $this->insertTag($db, 20, 'radarr', 'WEBRip-720p');

        $repo = $this->createRepository($db);
        $r = $repo->loadTagMapsByType();
        self::assertTrue($r->isSuccess());
        $maps = $r->getValue();

        self::assertSame('HDTV-1080p', $maps['sonarr'][10]);
        self::assertSame('WEBRip-720p', $maps['radarr'][20]);
    }

    public function testLoadTagMapsByTypePreservesCollidingIdsAcrossTypes(): void
    {
        $db = $this->createInMemoryDb();
        // Same remote id 29 names different tags per instance type.
        $this->insertTag($db, 29, 'radarr', 'not-black-and-white');
        $this->insertTag($db, 29, 'sonarr', '-rsg');

        $repo = $this->createRepository($db);
        $maps = $repo->loadTagMapsByType()->getValue();

        self::assertSame('not-black-and-white', $maps['radarr'][29]);
        self::assertSame('-rsg', $maps['sonarr'][29]);
    }

    public function testLoadTagMapsByTypeNotCachedBetweenCalls(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertTag($db, 10, 'sonarr', 'One');

        $repo = $this->createRepository($db);
        self::assertCount(1, $repo->loadTagMapsByType()->getValue()['sonarr']);

        // No instance cache: a subsequent insert is visible on the next call.
        $this->insertTag($db, 20, 'sonarr', 'Two');
        self::assertCount(2, $repo->loadTagMapsByType()->getValue()['sonarr']);
    }

    // loadCustomFormatMapsByType()

    public function testLoadCustomFormatMapsByTypeKeysByServarrType(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertCustomFormat($db, 74, 'radarr', 'HDR10+ Boost');
        $this->insertCustomFormat($db, 74, 'sonarr', '10bit');

        $repo = $this->createRepository($db);
        $maps = $repo->loadCustomFormatMapsByType()->getValue();

        self::assertSame('HDR10+ Boost', $maps['radarr'][74]);
        self::assertSame('10bit', $maps['sonarr'][74]);
    }

    // loadConnectionTypeMap()

    public function testLoadConnectionTypeMapReturnsIdToType(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, 1, 'sonarr');
        $this->insertConnection($db, 2, 'radarr');
        $this->insertConnection($db, 3, 'tdarr', 1); // deleted. Excluded

        $repo = $this->createRepository($db);
        $map = $repo->loadConnectionTypeMap()->getValue();

        self::assertSame(['1' => 'sonarr', '2' => 'radarr'], $map);
    }

    // loadTitleConnectionTypeMap()

    public function testLoadTitleConnectionTypeMapResolvesTitlesToType(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, 1, 'sonarr');
        $this->insertConnection($db, 2, 'radarr');
        $this->insertTitle($db, 100, 1);
        $this->insertTitle($db, 200, 2);
        $this->insertTitle($db, 300, null); // no connection. Absent from result

        $repo = $this->createRepository($db);
        $map = $repo->loadTitleConnectionTypeMap([100, 200, 300])->getValue();

        self::assertSame('sonarr', $map[100]);
        self::assertSame('radarr', $map[200]);
        self::assertArrayNotHasKey(300, $map);

        // A title whose only media manager is turned off resolves to no type.
        self::assertTrue($db->exec('UPDATE connections SET enabled = 0 WHERE id = 1'));

        self::assertSame([200 => 'radarr'], $repo->loadTitleConnectionTypeMap([100, 200, 300])->getValue());
    }

    public function testLoadTitleConnectionTypeMapEmptyForNoIds(): void
    {
        $repo = $this->createRepository($this->createInMemoryDb());
        $r = $repo->loadTitleConnectionTypeMap([]);
        self::assertTrue($r->isSuccess());
        self::assertSame([], $r->getValue());
    }

    /** Service map keys use lowercase and exclude invalid active connections. */
    public function testMixedCaseServiceMapsAndInvalidConnectionRows(): void
    {
        $db = $this->createInMemoryDb();
        try {
            self::assertTrue($db->exec("INSERT INTO connections (id, name, type) VALUES (0, 'Invalid', 'Sonarr'), (1, 'Movie', 'RADARR'), (2, 'Blank', '')"));
            self::assertTrue($db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'RADARR', '7', 'Favorites')"));
            self::assertTrue($db->exec("INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name) VALUES (1, 7, 'Lossless')"));
            self::assertTrue($db->exec('INSERT INTO media_titles VALUES (1), (2)'));
            self::assertTrue($db->exec('INSERT INTO mediamanager_titles (media_title_id, connection_id) VALUES (1, 1), (2, 2)'));
            $repo = $this->createRepository($db);
            foreach ([
                [$repo->loadTagMapsByType(), ['radarr' => [7 => 'Favorites']]],
                [$repo->loadCustomFormatMapsByType(), ['radarr' => [7 => 'Lossless']]],
                [$repo->loadConnectionTypeMap(), [1 => 'radarr']],
                [$repo->loadTitleConnectionTypeMap([0, -1, 1, 1, 2]), [1 => 'radarr']],
            ] as [$result, $expected]) {
                self::assertTrue($result->isSuccess());
                self::assertSame($expected, $result->getValue());
            }
        } finally {
            $db->close();
        }
    }

}
