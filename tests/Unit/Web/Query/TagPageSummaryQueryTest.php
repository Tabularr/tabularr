<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagPageSummaryQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;

/** Runs the page's card and nav counts against the production schema. */
final class TagPageSummaryQueryTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TagPageSummaryQuery $query;
    private TagSyncSettingsService $settings;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, $logger);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($main, $logger, $factory, $transaction, $config);
        $this->settings = $fixture->settings;
        $this->query = new TagPageSummaryQuery(
            $main,
            $logger,
            $factory,
            $fixture->settings,
            $fixture->engine,
            new TagGroupService(new TagGroupRepository($main, $logger, $factory), $transaction),
            new ResultHandler($logger),
        );

        $now = self::NOW;
        // Sonarr A and Sonarr B both hold a remote tag 7, and only A links it.
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'p', 'Plex', 'plex'),
            (4, 'gone', 'Gone', 'radarr')");
        $this->write("UPDATE connections SET deleted_at = '{$now}' WHERE id = 4");
        $this->write("INSERT INTO tag_groups (id, name, name_normalized, join_filters_json, created_at, updated_at)
            VALUES (1, 'Family', 'family', '[]', '{$now}', '{$now}')");
        $this->write("INSERT INTO tags
            (id, tag_key, label, label_normalized, group_id, is_archived, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 1, 0, '{$now}', '{$now}'),
            (2, 'local', 'Local', 'local', NULL, 0, '{$now}', '{$now}'),
            (3, 'old', 'Old', 'old', NULL, 1, '{$now}', '{$now}'),
            (4, 'orphan', 'Orphan', 'orphan', NULL, 0, '{$now}', '{$now}')");
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'kids', 4), (1, 'sonarr', '8', 'anime', 2), (1, 'sonarr', '9', 'new-one', 1),
            (2, 'sonarr', '7', 'other', 9)");
        // Plex lists a label once per section, so one name counts once.
        $this->write("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES
            (3, 'plex', '900', 'Netflix', 13), (3, 'plex', '901', 'NETFLIX', 2), (3, 'plex', '902', 'HBO', 1)");
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (10, 'inbound', 1, '7', 'kids', 1, 1, '{$now}', '{$now}'),
            (11, 'inbound', 4, '5', 'orphan', 4, 1, '{$now}', '{$now}')");
        $this->write("INSERT INTO tag_definitions
            (kind, name, name_normalized, config_json, stats_json, created_at, updated_at) VALUES
            ('rule', 'Rule A', 'rule a', '{}', '{}', '{$now}', '{$now}'),
            ('rule', 'Rule B', 'rule b', '{}', '{}', '{$now}', '{$now}'),
            ('policy', 'Policy A', 'policy a', '{}', '{}', '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testCountsTagsDefinitionsGroupsAndEachConnectionsOwnCatalogAndLinks(): void
    {
        $summary = $this->summary();

        self::assertSame(3, $summary->tagCount);
        // A link on a deleted connection leaves Orphan local, beside Local.
        self::assertSame(2, $summary->localCount);
        self::assertSame(1, $summary->linkedCount());
        self::assertSame(1, $summary->archivedCount);
        self::assertSame(2, $summary->ruleCount);
        self::assertSame(1, $summary->policyCount);
        self::assertSame(1, $summary->groupTagCount(1));
        self::assertSame(2, $summary->ungroupedCount);

        self::assertSame([1, 2, 3], array_map(
            static fn(TagConnectionSummary $card): int => $card->connectionId,
            $summary->connections,
        ));
        $sonarrA = $summary->connection(1);
        $sonarrB = $summary->connection(2);
        $plex = $summary->connection(3);
        self::assertNotNull($sonarrA);
        self::assertNotNull($sonarrB);
        self::assertNotNull($plex);
        self::assertSame([3, 1], [$sonarrA->catalogCount, $sonarrA->linkCount]);
        self::assertSame([1, 0], [$sonarrB->catalogCount, $sonarrB->linkCount]);
        self::assertSame([2, 0], [$plex->catalogCount, $plex->linkCount]);
        self::assertSame('label', $plex->tagNoun());
        self::assertNull($summary->connection(4));
    }

    /** A card says how many of the app's tags are linked, so a link whose tag the app lacks is left out. */
    public function testACardCountsOnlyTheLinksWhoseTagTheCatalogHolds(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (12, 'inbound', 1, '5', 'gone', 2, 1, '{$now}', '{$now}'),
            (13, 'bidirectional', 1, 'name:8', '8', 2, 1, '{$now}', '{$now}'),
            (14, 'inbound', 3, 'netflix', 'netflix', 2, 1, '{$now}', '{$now}')");

        $sonarrA = $this->summary()->connection(1);
        $plex = $this->summary()->connection(3);

        self::assertNotNull($sonarrA);
        self::assertNotNull($plex);
        self::assertSame([3, 3, 1], [$sonarrA->catalogCount, $sonarrA->linkCount, $sonarrA->linkedInCatalog()]);
        self::assertSame([2, 1, 1], [$plex->catalogCount, $plex->linkCount, $plex->linkedInCatalog()]);
    }

    public function testCatalogCountFoldsUnicodeLabelNames(): void
    {
        $this->write("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name)
            VALUES (3, 'plex', '903', 'Ärger'), (3, 'plex', '904', 'ärger'),
                   (3, 'plex', '905', 'Ωmega'), (3, 'plex', '906', 'ωmega')");
        $plex = $this->summary()->connection(3);
        self::assertNotNull($plex);
        self::assertSame(4, $plex->catalogCount);
    }

    public function testPanelCountsIncludeOnlyActiveTagsAndRefreshAfterAChange(): void
    {
        self::assertSame(3, $this->summary()->panelShownCount);
        self::assertSame(0, $this->summary()->panelHiddenCount);
        $this->write('UPDATE tags SET show_in_media_panel = 0');
        self::assertSame(0, $this->summary()->panelShownCount);
        self::assertSame(3, $this->summary()->panelHiddenCount);
    }

    public function testOnlyAReviewConnectionCountsItsWaitingTags(): void
    {
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());
        self::assertTrue($this->settings->save(3, ['mode' => 'automatic'])->isSuccess());

        $summary = $this->summary();

        // Sonarr A waits on anime and new-one, since its tag 7 is linked. Sonarr B shares the id 7 and is Off.
        self::assertSame(2, $summary->connection(1)?->reviewCount);
        self::assertNull($summary->connection(2)?->reviewCount);
        self::assertNull($summary->connection(3)?->reviewCount);
        self::assertSame(2, $summary->reviewCount());
        self::assertSame(2, $summary->syncingCount());
    }

    public function testUnlinkedCountLeavesReviewSkipsAndDeletedConnectionsOut(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES
            (1, '8', 'unlinked', '{$now}'), (2, '7', 'skipped', '{$now}'),
            (4, '5', 'unlinked', '{$now}')");

        self::assertSame(1, $this->summary()->unlinkedCount);
    }

    public function testThePaneHeadersCountsRunNoReviewPreview(): void
    {
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());

        $summary = $this->query->summary(countReview: false);

        self::assertTrue($summary->isSuccess(), $summary->getMessage());
        self::assertNull($summary->getValue()->connection(1)?->reviewCount);
        self::assertSame(0, $summary->getValue()->reviewCount());
        self::assertSame(3, $summary->getValue()->tagCount);
    }

    public function testMissingGroupsAndCatalogsAndDefinitionsHaveZeroCounts(): void
    {
        $this->write('DELETE FROM tag_definitions; DELETE FROM mediamanager_tags; DELETE FROM mediaserver_labels');
        $summary = $this->summary();

        self::assertSame(0, $summary->groupTagCount(999));
        self::assertSame(0, $summary->ruleCount);
        self::assertSame(0, $summary->policyCount);
        self::assertSame([0, 0, 0], array_map(static fn($connection): int => $connection->catalogCount, $summary->connections));
    }

    private function summary(): TagPageSummary
    {
        $summary = $this->query->summary();
        self::assertTrue($summary->isSuccess(), $summary->getMessage());

        return $summary->getValue();
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
