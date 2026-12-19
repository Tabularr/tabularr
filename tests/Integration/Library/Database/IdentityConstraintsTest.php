<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The identity chain's constraints refuse a duplicate volume, a duplicate entry, a
 * cross-title entry and a second item at one entry position, each by the constraint that
 * exists to refuse it. See docs/MEDIA_IDENTITY.md.
 */
final class IdentityConstraintsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-09-26 00:00:00';

    private MainDatabase $library;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('identity-constraints'));
        $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->library->getDb();

        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->library, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $this->seedChain();
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    public function testVolumesAreUniquePerTitleEditionAndNumber(): void
    {
        $this->assertRejected(
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (10, 1, 'now', 'now')",
            'UNIQUE constraint failed: media_volumes.media_title_id, media_volumes.edition, media_volumes.number',
        );
        $this->assertRejected(
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (10, NULL, 'now', 'now')",
            'UNIQUE constraint failed: media_volumes.media_title_id',
        );
        self::assertTrue($this->db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (20, 1, 'now', 'now')"));
        self::assertTrue($this->db->exec("INSERT INTO media_volumes (media_title_id, edition, number, created_at, updated_at) VALUES (10, 'release-deluxe', 1, 'now', 'now')"));
    }

    public function testEntriesAreNumberedUniquelyWithinTheirOwnTitlesVolume(): void
    {
        $this->assertRejected(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 10, 1, 'now', 'now')",
            'UNIQUE constraint failed: media_entries.media_volume_id, media_entries.number',
        );
        $this->assertRejected(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 10, NULL, 'now', 'now')",
            'NOT NULL constraint failed: media_entries.number',
        );
        $this->assertRejected(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 20, 3, 'now', 'now')",
            'FOREIGN KEY constraint failed',
        );
    }

    public function testAnItemHoldsOneEntryPerPosition(): void
    {
        $this->assertRejected(
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1001, 5000, 10, 1, 'now')",
            'UNIQUE constraint failed: media_entry_items.media_item_id, media_entry_items.position',
        );
        self::assertTrue($this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1001, 5000, 10, 2, 'now')"));
        $this->assertRejected(
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1000, 5000, 10, 2, 'now')",
            'UNIQUE constraint failed: media_entry_items.media_item_id, media_entry_items.position',
        );
    }

    /** A series with one numbered and one unknown volume, two entries and one linked item, and a movie. */
    private function seedChain(): void
    {
        $now = self::NOW;
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (10, 'Test Series', '/lib/Test Series', 'series', '{$now}', '{$now}')",
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (20, 'Test Movie', '/lib/Test Movie', 'movie', '{$now}', '{$now}')",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (100, 10, 1, '{$now}', '{$now}')",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (101, 10, NULL, '{$now}', '{$now}')",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1000, 100, 10, 1, '{$now}', '{$now}')",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1001, 100, 10, 2, '{$now}', '{$now}')",
            "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (5000, 10, 'media', '{$now}', '{$now}')",
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1000, 5000, 10, 1, '{$now}')",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
        }
    }

    /**
     * A write the constraints must refuse, asserted by which constraint refused it.
     *
     * A refused write returns false and raises no warning, so the run's `failOnWarning`
     * catches any write that starts raising one.
     */
    private function assertRejected(string $sql, string $expectedError): void
    {
        self::assertFalse($this->db->exec($sql), 'Expected the write to be refused: ' . $sql);
        self::assertSame($expectedError, $this->db->lastErrorMsg());
    }
}
