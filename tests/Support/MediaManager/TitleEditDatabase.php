<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\MediaManagerTitleEditService;
use Override;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;

/**
 * An in-memory library database with the current schema, and a real
 * {@see MediaManagerTitleEditService} over it, for a test of a caller of that `final` service.
 *
 * {@see seedTitle()} gives a title the `mediamanager_titles` rows of the connections named.
 */
final class TitleEditDatabase
{
    public const string NOW = '2026-10-25 12:00:00';

    public readonly SqliteConnection $db;
    public readonly MainDatabase $main;
    public readonly SpyLogger $logger;

    public function __construct()
    {
        $this->db = new SqliteConnection(':memory:');
        Assert::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $this->main = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $handle) {}

            #[Override]
            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }

            #[Override]
            public function getDatabasePath(): string
            {
                return ':memory:';
            }
        };
        $this->logger = new SpyLogger();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
    }

    public function service(MediaManagerTitleEditors $editors, VersionedCache $cache): MediaManagerTitleEditService
    {
        return TitleEditServiceFactory::create($this->main, $this->logger, $editors, $cache);
    }

    /**
     * Adds a title and, for each connection, an enabled connection row and its satellite row.
     *
     * @param array<int, array{string, string, string}> $connections id => name, type, remote id
     */
    public function seedTitle(int $titleId, string $title, string $titlePath, array $connections): void
    {
        $now = self::NOW;
        $this->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (%d, '%s', '%s', '%s', 'series', '%s', '%s')",
            $titleId,
            $title,
            strtolower($title),
            $titlePath,
            $now,
            $now,
        ));
        foreach ($connections as $id => [$name, $type, $remoteId]) {
            $this->exec(sprintf(
                "INSERT OR IGNORE INTO connections (id, config_key, name, type, enabled, address, port, api_key, created_at, updated_at)
                 VALUES (%d, '%s-%d', '%s', '%s', 1, 'localhost', 1, 'test', '%s', '%s')",
                $id,
                $type,
                $id,
                $name,
                $type,
                $now,
                $now,
            ));
            $this->exec(sprintf(
                "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, monitored, tags_json, created_at, updated_at)
                 VALUES (%d, %d, '%s', '%s', 1, '[]', '%s', '%s')",
                $titleId,
                $id,
                $type,
                $remoteId,
                $now,
                $now,
            ));
        }
    }

    public function exec(string $sql): void
    {
        Assert::assertTrue($this->db->exec($sql), $sql);
    }
}
