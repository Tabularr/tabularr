<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use PHPUnit\Framework\TestCase;

/**
 * The difference pass: what a mapping owes, and what the satellite column says the
 * remote already holds.
 *
 * The two questions are separate. The first is the three-outcome echo rule, the
 * second is the match the inbound sweep uses, and a row is queued only where they
 * disagree. Both are asked in SQL, so they are tested through a real schema.
 */
final class TitleTagOutboundDifferTest extends TestCase
{
    /** A failed difference read returns a failure without queueing changes. */
    public function testAFailedDifferenceReadReturnsAFailure(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tag_mappings'));
        $result = $this->differ->enqueueDifferences();
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $result->getSubtype());
    }

    private const string NOW = '2026-01-01 00:00:00';

    private SqliteConnection $db;

    private TitleTagOutboundDiffer $differ;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $this->differ = new TitleTagOutboundDiffer(
            $mainDatabase,
            $logger,
            $factory,
            new TitleTagOwedPushRepository($mainDatabase, $logger, $factory),
            new MediaWriteTransaction($mainDatabase, $logger, $factory),
        );

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testATagAssertedLocallyAndAbsentRemotelyIsQueuedAsAnAdd(): void
    {
        $this->mapping(1, 1, '208');
        $this->assign(11, 'manual', 'manual');

        $queued = $this->differ->enqueueDifferences();

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        // Title 11 gains the tag. Title 10 carries it on the remote with nothing
        // asserting it here, so the same pass owes a remove for it.
        self::assertSame(['add' => 1, 'remove' => 1], $queued->getValue());
        self::assertSame([[1, 10, 'remove'], [1, 11, 'add']], $this->owedPushRows());
    }

    /**
     * A link whose tag id the app now names otherwise owes nothing, because the titles carrying
     * that id carry another tag.
     */
    public function testALinkWhoseAppNameChangedOwesNothing(): void
    {
        $this->mapping(1, 1, '208');
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET remote_name = 'sci-fi' WHERE id = 1"));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '208', 'decoy')",
        ));
        $this->assign(11, 'manual', 'manual');

        $queued = $this->differ->enqueueDifferences();

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame([['add' => 0, 'remove' => 0], []], [$queued->getValue(), $this->owedPushRows()]);
    }

    public function testATagNoOwnerAssertsAndTheRemoteStillHoldsIsQueuedAsARemove(): void
    {
        $this->mapping(1, 1, '208');

        $queued = $this->differ->enqueueDifferences();

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(['add' => 0, 'remove' => 1], $queued->getValue());
        // Title 10 carries Servarr tag 208 remotely and nothing asserts it here.
        self::assertSame([[1, 10, 'remove']], $this->owedPushRows());
    }

    public function testOnlyTheMappingsOwnImportedRowQueuesNothingAtAll(): void
    {
        // The echo rule's third outcome. Reading "the mapping's own row is not local intent" as
        // "nothing asks for this tag" makes a bidirectional mapping delete from the
        // remote everything it just pulled in.
        $this->mapping(1, 1, '208');
        $this->assign(10, 'integration', 'mapping:1');

        $queued = $this->differ->enqueueDifferences();

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(['add' => 0, 'remove' => 0], $queued->getValue());
        self::assertSame([], $this->owedPushRows());
    }

    /** A refused difference is not queued again, and a refused pair that agrees again is deleted outside a preview. */
    public function testARefusedPairIsSkippedAndASettledRefusalIsDeleted(): void
    {
        $now = self::NOW;
        $this->mapping(1, 1, '208');
        $this->assign(10, 'manual', 'manual');
        $this->assign(11, 'manual', 'manual');
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at)
             VALUES (1, 10, 'add', 6, 'stripped', '{$now}', '{$now}', '{$now}'),
                    (1, 11, 'add', 6, 'stripped', '{$now}', '{$now}', '{$now}')",
        ));

        $preview = $this->differ->enqueueDifferences(true);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        $afterPreview = $this->owedPushRows();
        $run = $this->differ->enqueueDifferences();
        self::assertTrue($run->isSuccess(), $run->getMessage());

        self::assertSame(
            [['add' => 0, 'remove' => 0], [[1, 10, 'add'], [1, 11, 'add']], ['add' => 0, 'remove' => 0], [[1, 11, 'add']]],
            [$preview->getValue(), $afterPreview, $run->getValue(), $this->owedPushRows()],
        );
    }

    /** A refused row whose pair now owes the other operation is replaced and queued. */
    public function testARefusedRowIsReplacedWhenThePairOwesTheOtherOperation(): void
    {
        $now = self::NOW;
        $this->mapping(1, 1, '208');
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at)
             VALUES (1, 10, 'add', 6, 'stripped', '{$now}', '{$now}', '{$now}')",
        ));

        $queued = $this->differ->enqueueDifferences();
        self::assertTrue($queued->isSuccess(), $queued->getMessage());

        self::assertSame(
            [['add' => 0, 'remove' => 1], [['remove', 0]]],
            [$queued->getValue(), array_map(static fn(array $row): array => [Cast::toString($row['operation'] ?? ''), Cast::toInt($row['attempts'] ?? null)], $this->pushRows())],
        );
    }

    public function testAnAgreeingPairQueuesNothing(): void
    {
        $this->mapping(1, 1, '208');
        $this->assign(10, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
        self::assertSame([], $this->owedPushRows());
    }

    public function testAServarrMappingKeyedOnALabelResolvesThroughTheCatalog(): void
    {
        // `mediamanager_titles.tags_json` stores ids, so a mapping whose key is a label has to
        // resolve through `mediamanager_tags` before it can say the remote holds it.
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES (208, 'sonarr', 'Anime', (SELECT id FROM connections WHERE type = 'sonarr' ORDER BY id LIMIT 1))",
        ));
        $this->mapping(1, 1, 'anime');
        $this->assign(10, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testAServarrLabelKeyResolvesWithinItsOwnInstanceKind(): void
    {
        // The same label routinely exists in Sonarr and Radarr under different ids.
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (7, 'radarr', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES (999, 'radarr', 'Anime', (SELECT id FROM connections WHERE type = 'radarr' ORDER BY id LIMIT 1))",
        ));
        $this->mapping(1, 1, 'anime');
        $this->assign(10, 'manual', 'manual');

        // Radarr's id 999 must not satisfy a Sonarr mapping, so the add is still owed.
        self::assertSame(['add' => 1, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testAMediaServerMappingMatchesTheStoredLabelName(): void
    {
        $this->mapping(1, 4, 'Sci-Fi');
        $this->assign(20, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testAMediaServerMappingKeyedOnALabelIdResolvesThroughTheCatalog(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name)
             VALUES (4, 'plex', '55', 'Sci-Fi')",
        ));
        $this->mapping(1, 4, '55');
        $this->assign(20, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testEachServersMappingComparesOnlyThatServersLabels(): void
    {
        // Two Plex servers. Title 20 carries the label on connection 4 and not on 6, so
        // the second server's mapping owes the add and the first server's owes nothing.
        $this->seedSecondPlex();
        $this->mapping(1, 4, 'Sci-Fi');
        $this->mapping(2, 6, 'Sci-Fi');
        $this->assign(20, 'manual', 'manual');

        self::assertSame(['add' => 1, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
        self::assertSame([[2, 20, 'add']], $this->owedPushRows());
    }

    public function testAnotherServerHoldingTheLabelOwesThisServersMappingNothing(): void
    {
        // Only connection 4 holds the label and only connection 6 has a mapping. Reading
        // any server's labels would owe a remove the mapping's own server cannot perform.
        $this->seedSecondPlex();
        $this->mapping(2, 6, 'Sci-Fi');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
        self::assertSame([], $this->owedPushRows());
    }

    public function testAComparisonScopedToAConnectionQueuesOnlyItsLinks(): void
    {
        // Both servers' links owe an add for title 20, since neither holds the label. A run
        // scoped to the second server compares its link alone.
        $this->seedSecondPlex();
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET labels_json = '[]' WHERE connection_id = 4"));
        $this->mapping(1, 4, 'Sci-Fi');
        $this->mapping(2, 6, 'Sci-Fi');
        $this->assign(20, 'manual', 'manual');

        self::assertSame(['add' => 1, 'remove' => 0], $this->differ->enqueueDifferences(false, [6])->getValue());
        self::assertSame([[2, 20, 'add']], $this->owedPushRows());
    }

    public function testAPullOnlyMappingIsNeverCompared(): void
    {
        $this->mapping(1, 1, '208', 'inbound');
        $this->assign(11, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testADisabledMappingIsNeverCompared(): void
    {
        $this->mapping(1, 1, '208', 'outbound', false);
        $this->assign(11, 'manual', 'manual');

        self::assertSame(['add' => 0, 'remove' => 0], $this->differ->enqueueDifferences()->getValue());
    }

    public function testADryRunCountsTheDifferenceAndWritesNoRow(): void
    {
        $this->mapping(1, 1, '208');
        $this->assign(11, 'manual', 'manual');

        self::assertSame(['add' => 1, 'remove' => 1], $this->differ->enqueueDifferences(true)->getValue());
        self::assertSame([], $this->owedPushRows());
    }

    public function testTheMessageLeadsWithTheRemoveCount(): void
    {
        // A mapping onto a remote tag that already had members takes it off every title
        // not tagged here, and that is the number the user needs to read first.
        $this->mapping(1, 1, '208');

        $message = $this->differ->enqueueDifferences(true)->getMessage();

        self::assertStringStartsWith('1 tag(s) to remove', $message);
    }

    private function mapping(
        int $id,
        int $connectionId,
        string $remoteKey,
        string $direction = 'outbound',
        bool $enabled = true,
    ): void {
        $now = self::NOW;
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_mappings
                (id, direction, connection_id, remote_key, tag_id, enabled, created_at, updated_at)
             VALUES (%d, '%s', %d, '%s', 1, %d, '%s', '%s')",
            $id,
            $direction,
            $connectionId,
            $remoteKey,
            $enabled ? 1 : 0,
            $now,
            $now,
        )));
    }

    private function assign(int $mediaTitleId, string $sourceType, string $sourceKey): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             VALUES (%d, 1, '%s', '%s', '', '%s', '%s')",
            $mediaTitleId,
            $sourceType,
            $sourceKey,
            $now,
            $now,
        )));
    }

    /** A second Plex connection whose row for title 20 carries no label. */
    private function seedSecondPlex(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
             VALUES (6, 'plex-music', 'Plex Music', 'plex', 1, NULL, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
             VALUES (20, 6, 'plex', 'rk-20b', 'movie', '[]', '{$now}', '{$now}')",
        ));
    }

    /** @return list<array<string, mixed>> */
    private function pushRows(): array
    {
        $result = $this->db->query('SELECT operation, attempts FROM tag_owed_pushes ORDER BY id');
        self::assertNotFalse($result);

        $out = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = $row;
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: string}> mapping id, title id, operation */
    private function owedPushRows(): array
    {
        $result = $this->db->query(
            'SELECT mapping_id, media_title_id, operation FROM tag_owed_pushes
              ORDER BY mapping_id, media_title_id',
        );
        self::assertNotFalse($result);

        $out = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = [
                Cast::toInt($row['mapping_id'] ?? null),
                Cast::toInt($row['media_title_id'] ?? null),
                Cast::toString($row['operation'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * One Sonarr connection and one Plex connection, a tag, and four titles.
     *
     * Title 10 carries Sonarr tag 208 remotely, title 11 carries an unrelated one.
     * Title 20 carries the Plex label "Sci-Fi", title 21 carries none.
     */
    private function seed(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'sci-fi', 'Sci-Fi', 'sci-fi', '', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, '{$now}', '{$now}'),
                    (4, 'plex-main', 'Plex Main', 'plex', 1, NULL, '{$now}', '{$now}')",
        ));
        foreach ([10, 11, 20, 21] as $titleId) {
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
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (10, 1, 101, '[33,208]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 1)),
                    (11, 1, 102, '[44]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 1))",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
             VALUES (20, 4, 'plex', 'rk-20', 'movie', '[\"Sci-Fi\"]', '{$now}', '{$now}'),
                    (21, 4, 'plex', 'rk-21', 'movie', '[]', '{$now}', '{$now}')",
        ));
    }
}
