<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\PersonPhotoRepository;
use PHPUnit\Framework\TestCase;

/** Photo reads preserve URLs and select active Plex connections for the credited person. */
final class PersonPhotoRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private PersonPhotoRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach ([
            'CREATE TABLE people (id INTEGER PRIMARY KEY, photo_url TEXT)',
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)',
            'CREATE TABLE media_title_people (media_title_id INTEGER, person_id INTEGER)',
            'CREATE TABLE mediaserver_titles (media_title_id INTEGER, connection_id INTEGER, service TEXT)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql));
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->repository = new PersonPhotoRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testPhotoUrlsAreTrimmedAndMissingPhotosReturnNull(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO people VALUES (1, '  https://images.example/actor.jpg  '), (2, NULL), (3, ''), (4, '   ')"));
        self::assertSame('https://images.example/actor.jpg', $this->repository->fetchPhotoUrl(1));
        foreach ([2, 3, 4, 99] as $id) {
            self::assertNull($this->repository->fetchPhotoUrl($id));
        }
    }

    public function testConnectionKeysExcludeOtherPeopleServicesAndDeletedConnections(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type, deleted_at) VALUES
            (3, 'third', 'plex', NULL), (1, 'first', 'plex', NULL),
            (2, 'deleted', 'plex', '2026-10-01 00:00:00'), (4, 'jellyfin', 'jellyfin', NULL),
            (5, 'other-person', 'plex', NULL), (6, 'wrong-satellite', 'plex', NULL)"));
        self::assertTrue($this->db->exec('INSERT INTO media_title_people VALUES (10, 1), (11, 1), (12, 2)'));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_titles VALUES
            (10, 3, 'plex'), (10, 1, 'plex'), (11, 1, 'plex'), (10, 2, 'plex'),
            (10, 4, 'jellyfin'), (12, 5, 'plex'), (10, 6, 'emby')"));
        self::assertSame(['plex' => ['first', 'third']], $this->repository->fetchLinkedConnectionKeys(1, ['plex']));
        self::assertSame(['plex' => ['other-person']], $this->repository->fetchLinkedConnectionKeys(2, ['plex']));
        self::assertSame([], $this->repository->fetchLinkedConnectionKeys(99, ['plex']));
        // Several types group by type, and a satellite row counts only under its own connection's type.
        self::assertSame(
            ['plex' => ['first', 'third'], 'jellyfin' => ['jellyfin']],
            $this->repository->fetchLinkedConnectionKeys(1, ['plex', 'jellyfin', 'emby']),
        );

        // A connection that is turned off is not asked for a photo either.
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 3'));
        self::assertSame(['plex' => ['first']], $this->repository->fetchLinkedConnectionKeys(1, ['plex']));
    }

    public function testFailedReadsReturnTheDocumentedDefaults(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE people'));
        self::assertTrue($this->db->exec('DROP TABLE connections'));
        self::assertNull($this->repository->fetchPhotoUrl(1));
        self::assertSame([], $this->repository->fetchLinkedConnectionKeys(1, ['plex']));
    }
}
