<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\Config;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\Library\TitleTags\Remote\TitleTagRemoteMatches;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Query\TagEditorQuery;
use App\Web\Query\TagSyncDialogQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagConfigurationTransferFixture;
use Tests\Support\TitleTagStorageTest;

/** Remote keys and names share Unicode lowercase across PHP and SQLite. */
final class TagKeyUnicodeTest extends TitleTagStorageTest
{
    protected function setUp(): void
    {
        parent::setUp();
        (new SqliteConnectionFactory())->configure($this->db, $this->logger);
    }

    /** @return iterable<string, array{string, string}> */
    public static function keys(): iterable
    {
        yield 'Unicode' => ['Été', 'ÉTÉ'];
        yield 'ASCII' => ['Keep', 'KEEP'];
    }

    #[DataProvider('keys')]
    public function testEditorAndLookupShareOneMapping(string $key, string $variant): void
    {
        $saved = $this->fixture->integration->saveMapping(null, 'sonarr', 'inbound', 1, $key, 1, true);
        self::assertSucceeded($saved);
        $first = self::assertSucceeded($this->fixture->integration->mappingIdFor(1, $key));
        self::assertSame($first, self::assertSucceeded($this->fixture->integration->mappingIdFor(1, $variant)));
        $duplicate = $this->fixture->integration->saveMapping(null, 'sonarr', 'inbound', 1, $variant, 2, true);
        self::assertTrue($duplicate->isFailure());
        self::assertStringContainsString('already has a mapping', $duplicate->getMessage());
        self::assertSame([['count' => 3]], $this->rows('SELECT COUNT(*) AS count FROM tag_mappings'));
    }

    #[DataProvider('keys')]
    public function testDirectLinkInsertChecksForAnExistingKey(string $key, string $variant): void
    {
        self::assertSucceeded($this->fixture->integration->insertLink(1, $key, $key, 1, 'inbound'));
        $duplicate = $this->fixture->integration->insertLink(1, $variant, $variant, 2, 'inbound');
        self::assertTrue($duplicate->isFailure());
        self::assertStringContainsString('already has a mapping', $duplicate->getMessage());
        self::assertSame([['count' => 3]], $this->rows('SELECT COUNT(*) AS count FROM tag_mappings'));
    }

    #[DataProvider('keys')]
    public function testSkipInsertPreservesTheFirstKindAndDate(string $key, string $variant): void
    {
        $skips = new TagSkipRepository($this->main, $this->logger, $this->factory);
        self::assertSame(1, self::assertSucceeded($skips->markUnlinked(1, $key)));
        $this->exec("UPDATE tag_remote_skips SET created_at = '2026-01-01 00:00:00'");
        self::assertSame(0, self::assertSucceeded($skips->markSkipped(1, $variant)));
        self::assertSame(
            [['skip_kind' => 'unlinked', 'created_at' => '2026-01-01 00:00:00']],
            $this->rows('SELECT skip_kind, created_at FROM tag_remote_skips'),
        );
        self::assertSame(1, self::assertSucceeded($skips->removeUnlinked(1, $variant)));
        self::assertSame(1, self::assertSucceeded($skips->markSkipped(1, $key)));
        self::assertSame(1, self::assertSucceeded($skips->remove(1, $variant)));
    }

    public function testLinkedSkipsClearAcrossUnicodeCase(): void
    {
        $this->exec("UPDATE tag_mappings SET remote_key = 'Été' WHERE id = 1");
        $skips = new TagSkipRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($skips->markSkipped(1, 'ÉTÉ'));
        self::assertSame(1, self::assertSucceeded($skips->removeLinked(1)));
    }

    public function testCatalogNameLookupAndLinkUseUnicodeCase(): void
    {
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '41', 'Été')");
        self::assertSame('41', self::assertSucceeded($this->fixture->integration->canonicalRemoteKey('sonarr', 1, 'ÉTÉ')));
        $link = self::assertSucceeded($this->fixture->links()->link(1, 1, 'ÉTÉ', 'inbound'));
        self::assertFalse($link['creates_remote']);
        self::assertSame(
            [['remote_key' => '41', 'remote_name' => 'Été']],
            $this->rows('SELECT remote_key, remote_name FROM tag_mappings WHERE id = ' . $link['mapping_id']),
        );
    }

    public function testLiveLinkNameSuppressesItsFormerUnicodeVariant(): void
    {
        $this->exec("UPDATE tag_mappings SET remote_name = 'Été' WHERE id = 1");
        $this->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES (1, 'ÉTÉ', 2, '2026-01-01')");
        $repository = new TagSyncRepository($this->main, $this->logger, $this->factory);
        $index = self::assertSucceeded($repository->loadNameIndex());
        self::assertNull($index->takeFormerLink('ÉTÉ', 1));
    }

    public function testPlexScopeAndPullMatchUnicodeLabels(): void
    {
        $this->exec("UPDATE connections SET type = 'plex' WHERE id = 1");
        $this->exec("UPDATE tag_mappings SET remote_key = 'Été', remote_name = 'Été' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (11, 1, 'plex', '11', 'series', '[\"ÉTÉ\"]', '2026-01-01', '2026-01-01')");
        self::assertSame([['id' => 1]], $this->scopeRows(true, 'Été'));
        self::assertSame([], $this->scopeRows(true, 'Été', true));
        self::assertSucceeded($this->fixture->integration->syncInbound());
        self::assertSame(
            [['media_title_id' => 10], ['media_title_id' => 11]],
            $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'),
        );
    }

    public function testPlexScopeMatchesCatalogNameAcrossUnicodeCase(): void
    {
        $this->exec("UPDATE connections SET type = 'plex' WHERE id = 1");
        $this->exec("UPDATE tag_mappings SET remote_key = '41' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (1, 'plex', '41', 'Été')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (11, 1, 'plex', '11', 'series', '[\"ÉTÉ\"]', '2026-01-01', '2026-01-01')");
        self::assertSame('Été', self::assertSucceeded($this->fixture->integration->canonicalRemoteKey('plex', 1, 'ÉTÉ')));
        self::assertSame([['id' => 1]], $this->scopeRows(true, '41'));
        self::assertSucceeded($this->fixture->integration->syncInbound());
        self::assertSame(
            [['media_title_id' => 10], ['media_title_id' => 11]],
            $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'),
        );
    }

    public function testServarrScopeAndPullResolveUnicodeNames(): void
    {
        $this->exec("UPDATE tag_mappings SET remote_key = 'ÉTÉ' WHERE id = 1");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '41', 'Été')");
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[41]' WHERE media_title_id = 11");
        self::assertSame([['id' => 1]], $this->scopeRows(false, 'ÉTÉ'));
        self::assertSucceeded($this->fixture->integration->syncInbound());
        self::assertSame([['media_title_id' => 11]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1'));
    }

    public function testMirrorReplacesEveryUnicodeVariantWithOneLabel(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (11, 1, 'plex', '11', 'series', '[\"Été\",\"Other\",\"ÉTÉ\"]', '2026-01-01', '2026-01-01')");
        $mirror = new TitleTagSatelliteMirror($this->main, $this->logger, $this->factory);
        self::assertSame(1, self::assertSucceeded($mirror->mirrorPush(false, 1, [11], 'été', RemoteTagOperation::Add)));
        self::assertSame([['labels_json' => '["Other","été"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
        self::assertSame(1, self::assertSucceeded($mirror->mirrorPush(false, 1, [11], 'ÉTÉ', RemoteTagOperation::Remove)));
        self::assertSame([['labels_json' => '["Other"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
    }

    public function testConfigurationImportDeduplicatesLinksAndSkips(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $transfer = TitleTagConfigurationTransferFixture::create(
            $this->main,
            $this->logger,
            $this->factory,
            $this->transaction,
            $this->fixture->integration,
            $config,
        );
        $payload = self::assertSucceeded($transfer->export());
        $payload['tag_mappings'] = [
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'Été', 'remote_name' => 'Été', 'tag_id' => 1, 'direction' => 'inbound', 'enabled' => 1],
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'ÉTÉ', 'remote_name' => 'ÉTÉ', 'tag_id' => 2, 'direction' => 'inbound', 'enabled' => 1],
        ];
        $payload['tag_remote_skips'] = [
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'Hiver', 'skip_kind' => 'unlinked'],
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'HIVER', 'skip_kind' => 'skipped'],
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'ÉTÉ', 'skip_kind' => 'skipped'],
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'Noël', 'skip_kind' => 'unlinked'],
            ['connection_key' => 'sonarr', 'connection_type' => 'sonarr', 'remote_key' => 'NOËL', 'skip_kind' => 'skipped'],
        ];
        self::assertSucceeded($transfer->import($payload));
        self::assertSame([['count' => 3]], $this->rows('SELECT COUNT(*) AS count FROM tag_mappings'));
        self::assertSame(
            [['remote_key' => 'Hiver', 'skip_kind' => 'unlinked'], ['remote_key' => 'Noël', 'skip_kind' => 'unlinked']],
            $this->rows('SELECT remote_key, skip_kind FROM tag_remote_skips ORDER BY remote_key'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function serverLabels(): iterable
    {
        yield 'Latin' => ['Ärger', 'ärger'];
        yield 'Greek' => ['Ωmega', 'ωmega'];
    }

    #[DataProvider('serverLabels')]
    public function testTwoSectionsHoldAndLackOneUnicodeLabel(string $key, string $variant): void
    {
        $this->exec("UPDATE connections SET type = 'plex' WHERE id = 1");
        $this->exec('DELETE FROM tag_mappings WHERE id = 2');
        $runner = $this->factory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        self::assertSucceeded($runner->execute('UPDATE tag_mappings SET remote_key = :key WHERE id = 1', [':key' => [$key, SQLITE3_TEXT]], 'Unicode mapping', 'TagKeyUnicodeTest'));
        self::assertSucceeded($runner->execute(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
             VALUES (11, 1, 'plex', 'first', 'a', 'series', :labels, '2026-01-01', '2026-01-01'),
                    (11, 1, 'plex', 'second', 'b', 'series', '[]', '2026-01-01', '2026-01-01')",
            [':labels' => [\App\Core\Utils\Json::encodeValue([$variant]), SQLITE3_TEXT]],
            'Unicode sections',
            'TagKeyUnicodeTest',
        ));
        self::assertSame([['id' => 1]], $this->scopeRows(true, $key));
        self::assertSame([['id' => 1]], $this->scopeRows(true, $key, true));
        $differ = new TitleTagOutboundDiffer($this->main, $this->logger, $this->factory, $this->owedPushes, $this->transaction);
        self::assertSame(['add' => 0, 'remove' => 1], self::assertSucceeded($differ->enqueueDifferences(true)));
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (11, 1, 'person', '', '2026-01-01')");
        self::assertSame(['add' => 1, 'remove' => 0], self::assertSucceeded($differ->enqueueDifferences(true)));
        self::assertSame(1, self::assertSucceeded($this->fixture->integration->queueRemoteClear(1)));
        self::assertSame([['media_title_id' => 11]], $this->rows('SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND media_title_id = 11'));
    }

    public function testCatalogGroupingAndChoicesUseUnicodeNames(): void
    {
        $this->exec("UPDATE connections SET type = 'plex' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count)
            VALUES (1, 'plex', '41', 'Ärger', 2), (1, 'plex', '42', 'ärger', 3), (1, 'plex', '43', 'Ωmega', 1)");
        $editor = new TagEditorQuery($this->main, $this->logger, $this->factory);
        self::assertSame(
            [['name' => 'ärger', 'titles' => 3], ['name' => 'Ωmega', 'titles' => 1]],
            self::assertSucceeded($editor->linkChoices(1, 'plex')),
        );
        $this->exec("UPDATE tag_mappings SET remote_key = 'ÄRGER' WHERE id = 1");
        self::assertSame([['name' => 'Ωmega', 'titles' => 1]], self::assertSucceeded($editor->linkChoices(1, 'plex')));
        $dialog = new TagSyncDialogQuery($this->main, $this->logger, $this->factory);
        $connection = new TagSyncConnection(1, 'Plex', 'plex', TagSyncSettings::defaults(1));
        self::assertSame(
            [['name' => 'Ärger', 'titles' => 3], ['name' => 'Ωmega', 'titles' => 1]],
            self::assertSucceeded($dialog->names($connection)),
        );
    }

    public function testResolutionFailureRefusesDifferencesAndRemoteClear(): void
    {
        // A tag number needs no resolution, so the link is keyed by a name its catalog resolves.
        $this->exec("UPDATE tag_mappings SET remote_key = 'Été' WHERE id = 1");
        $this->db->refuseStatement('SELECT remote_tag_id FROM mediamanager_tags');
        $result = $this->fixture->integration->queueRemoteClear(1);
        self::assertTrue($result->isFailure());
        $this->db->refuseStatement('SELECT remote_tag_id FROM mediamanager_tags');
        $differ = new TitleTagOutboundDiffer($this->main, $this->logger, $this->factory, $this->owedPushes, $this->transaction);
        self::assertTrue($differ->enqueueDifferences()->isFailure());
        self::assertSame([['id' => 1]], $this->rows('SELECT id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** @return list<array<string, mixed>> */
    private function scopeRows(bool $mediaServer, string $key, bool $negated = false): array
    {
        $runner = $this->factory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $values = self::assertSucceeded((new TitleTagRemoteMatches($runner))->values(1, $mediaServer, $key));
        $allocator = new SqlPlaceholderAllocator();
        $scope = $negated
            ? TitleTagMappingScopeSql::remoteLacksTag('11', $mediaServer, $values, $allocator)
            : TitleTagMappingScopeSql::remoteHoldsTag('11', $mediaServer, $values, $allocator);
        self::assertStringNotContainsString('UNICODE_LOWER', $scope->sql);
        self::assertStringNotContainsString('COLLATE NOCASE', $scope->sql);
        return self::assertSucceeded($runner->fetchAll(
            'SELECT m.id FROM tag_mappings m WHERE m.id = 1 AND ' . $scope->sql,
            $scope->bindings,
            'Unicode scope probe',
            'TagKeyUnicodeTest',
        ));
    }
}
