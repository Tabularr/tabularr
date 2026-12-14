<?php

declare(strict_types=1);

namespace Tests\Integration\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagIntegrationService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagStackFactory;

/**
 * Runs a read of each link, full and scoped, and the comparison that owes sends, through a real
 * audited connection over the real schema.
 *
 * The unit tests next door build their own `:memory:` connection, so the statements
 * these issue never reach {@see \App\Core\Database\QueryPlanAuditor}. Here they
 * do: the plan gate (`composer test:plan-gate`) arms the collecting sink around this
 * suite and fails the build if a read plans as a hot-table scan.
 *
 * The scoped shape is the one worth watching. It adds `media_title_id IN (…)` to the
 * satellite read, and both satellites already carry the index that answers it.
 * `sqlite_autoindex_mediamanager_titles_1` from the inline UNIQUE (media_title_id,
 * connection_id), and `idx_mediaserver_titles_media_title`. No new index, and no
 * schema change, was needed; that is a claim worth a test rather than a comment.
 */
final class TitleTagInboundSyncPlanIntegrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $databasePath;
    private SqliteConnection $db;

    private TitleTagStackFactory $stack;
    private TitleTagIntegrationService $service;

    protected function setUp(): void
    {
        $path = $this->createTemporaryFile('tag-inbound-plan', 'tag-inbound-plan.tmp');
        $this->databasePath = $path;

        $logger = self::createStub(LoggerInterface::class);
        $this->db = (new SqliteConnectionFactory())->open($this->databasePath, $logger, foreignKeys: true);

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn($this->databasePath);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $factory = new SqliteRunnerFactory();
        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $this->stack = new TitleTagStackFactory($mainDatabase, $logger, $factory, $transaction);
        $this->service = new TitleTagIntegrationService(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $this->stack->sends,
            $this->stack->registry,
        );

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
        foreach ([$this->databasePath, $this->databasePath . '-wal', $this->databasePath . '-shm'] as $path) {
            if (is_file($path)) {
                self::assertTrue(unlink($path));
            }
        }
    }

    public function testTheServarrSweepIsAuditedFullAndScoped(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        $full = $this->stack->reads->readTags(null, null, null, true);
        self::assertTrue($full->isSuccess(), $full->getMessage());
        self::assertSame([10], $this->assignedTitleIds());

        // Scoped: the same statements plus the bound id list. Reading the same data again
        // changes nothing, which is what a converged sync looks like.
        $scoped = $this->stack->reads->readTags([10, 11], null, null, true);
        self::assertTrue($scoped->isSuccess(), $scoped->getMessage());
        self::assertSame(0, $scoped->getValue()['added']);
        self::assertSame(0, $scoped->getValue()['removed']);
        self::assertSame([10], $this->assignedTitleIds());
    }

    public function testTheMediaServerSweepIsAuditedFullAndScoped(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'plex', 'inbound', 4, 'Anime', 1, true)->isSuccess());

        $full = $this->stack->reads->readTags(null, null, null, true);
        self::assertTrue($full->isSuccess(), $full->getMessage());
        self::assertSame([12], $this->assignedTitleIds());

        $scoped = $this->stack->reads->readTags([12], null, null, true);
        self::assertTrue($scoped->isSuccess(), $scoped->getMessage());
        self::assertSame([12], $this->assignedTitleIds());
    }

    /** The comparison reads the same records the reads write, so audit it here too. */
    public function testTheComparisonIsAudited(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, 1, 'person', '', '2026-01-01 00:00:00')",
        ));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id = 10"));

        self::assertTrue($this->stack->reads->readTags(null, null, null, true)->isSuccess());
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (11, 1, 'person', '', '2026-01-02 00:00:00')"));
        $queued = $this->stack->sends->owe([[10, 1], [11, 1], [12, 1]]);
        self::assertTrue($queued->isSuccess(), $queued->getMessage());

        $rows = $this->db->query(
            "SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'add' ORDER BY media_title_id",
        );
        self::assertNotFalse($rows);
        $titleIds = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $titleIds[] = Cast::toInt($row['media_title_id'] ?? null);
        }
        // Sonarr's read found the tag off on both titles, and it is on here for both, so both owe an add.
        self::assertSame([10, 11], $titleIds);
    }

    /** @return list<int> */
    private function assignedTitleIds(): array
    {
        $ids = [];
        $result = $this->db->query(
            "SELECT media_title_id FROM media_title_tags WHERE source_kind = 'connection' ORDER BY media_title_id",
        );
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $ids[] = Cast::toInt($row['media_title_id'] ?? null);
        }

        return $ids;
    }

    private function seed(): void
    {
        $now = '2026-01-01 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'dont-encode', 'dont-encode', 'dont-encode', '', '{$now}', '{$now}')",
        ));
        foreach ([[1, 'sonarr'], [4, 'plex']] as [$id, $type]) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
                 VALUES (%d, '%s-%d', '%s', '%s', 1, NULL, '%s', '%s')",
                $id,
                $type,
                $id,
                ucfirst($type),
                $type,
                $now,
                $now,
            )));
        }
        foreach ([10, 11, 12] as $titleId) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                 VALUES (%d, 'Title %d', 'title %d', '/media/title-%d', 'series', '%s', '%s')",
                $titleId,
                $titleId,
                $titleId,
                $titleId,
                $now,
                $now,
            )));
        }
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, tags_json, created_at, updated_at, service, remote_id)
             VALUES (10, 1, '[33,208]', '{$now}', '{$now}', 'sonarr', '110'),
                    (11, 1, '[33]', '{$now}', '{$now}', 'sonarr', '111')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id)
             VALUES (208, 'sonarr', 'dont-encode', 1), (33, 'sonarr', 'other', 1)",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json,
                                             created_at, updated_at)
             VALUES (12, 4, 'plex', 'px-12', 'series', '[\"Anime\"]', '{$now}', '{$now}')",
        ));
    }
}
