<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Models\AppTagWrite;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Web\Presenters\TitleAppTagEditor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\TitleTagStack;
use Tests\Support\TitleAppTagEditorFactory;

/**
 * Pins the editor payload, title-specific warnings and saved result lines against real SQLite.
 *
 * @phpstan-import-type EditorConfig from TitleAppTagEditor
 */
final class TitleAppTagEditorTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TitleAppTagEditor $editor;
    private TitleTagAssignmentRepository $assignments;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $factory = new SqliteRunnerFactory();
        $this->editor = TitleAppTagEditorFactory::create($main, $logger, $factory);
        $this->assignments = new TitleTagAssignmentRepository($main, $logger, $factory, TitleTagStack::over($main, $logger, $factory)->changes);
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            VALUES (7, 'Show', 'show', '/show', 'series', '', ''), (8, 'Other', 'other', '/other', 'series', '', '')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, color, icon, created_at, updated_at)
            VALUES (1, 'anime', 'Anime', 'anime', 'style-red', 'fa-star', '', '')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testATitleWithNoAppHasNoSections(): void
    {
        self::assertSame(['connections' => [], 'results' => [], 'mapping_ids' => []], $this->config());
    }

    public function testAnOffConnectionOffersLinkedUnlinkedAndAbsentCatalogTags(): void
    {
        $this->sonarr();
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, roles_json) VALUES
            (1, 'sonarr', '33', 'anime-remote', '{\"release_profile\":[{\"id\":4,\"name\":\"No x265\"}]}'),
            (1, 'sonarr', '34', 'unlinked', '{}'), (1, 'sonarr', '35', 'offered', '{}')");
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[33,34]' WHERE connection_id = 1");
        $section = $this->config()['connections'][0];
        self::assertSame([1, 'Sonarr Main', 'sonarr'], [$section['connection_id'], $section['name'], $section['type']]);
        self::assertSame('http://localhost:1/settings/tags', $section['settings_url']);
        self::assertSame('Other programs that edit Sonarr Main tags can change them again.', $section['note']);
        self::assertSame(['33', '34'], array_column($section['current_tags'], 'remote_key'));
        $linked = $section['options'][0];
        self::assertSame(
            ['33', 'anime-remote', 'Anime', 'style-red', 'fa-star', 1],
            [$linked['remote_key'], $linked['remote_name'], $linked['label'], $linked['color'], $linked['icon'], $linked['linked_tag']],
        );
        self::assertSame(['Sonarr Main uses this tag for release profile No x265.'], $linked['remove_warnings']);
        self::assertSame($linked['remove_warnings'], $linked['add_warnings']);
        self::assertSame([['mapping_id' => 10, 'tag_id' => 1, 'direction' => 'bidirectional', 'enabled' => true, 'hidden' => false]], $linked['links']);
        self::assertSame(['unlinked', null, '', ''], [$section['options'][2]['label'], $section['options'][2]['linked_tag'], $section['options'][2]['color'], $section['options'][2]['icon']]);
        self::assertFalse($section['options'][1]['current']);
    }

    /**
     * A section carries the connection's links by the tag here they belong to, with whether each
     * runs Both Ways, and how many of the connection's titles have each tag, which a tag typed or
     * picked there is offered and counted by.
     */
    public function testASectionCarriesItsLinksByTagAndHowManyOfItsTitlesHaveEachTag(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('manual', 'manual');

        $sections = $this->config()['connections'];

        self::assertSame(
            [
                [[['tag_id' => 1, 'remote_name' => 'anime-remote', 'both_ways' => true, 'hidden' => false]], [['tag_id' => 1, 'titles' => 1]]],
                [[['tag_id' => 1, 'remote_name' => 'Anime', 'both_ways' => false, 'hidden' => false]], [['tag_id' => 1, 'titles' => 1]]],
            ],
            array_map(static fn(array $section): array => [$section['tag_links'], $section['tag_titles']], $sections),
        );
        // How many other titles a Save sends a new link's tag to, so the note can name the run that sends the rest.
        self::assertSame([SettingsRegistry::TITLE_TAG_PUSH_INLINE_LIMIT, SettingsRegistry::TITLE_TAG_PUSH_INLINE_LIMIT], array_column($sections, 'save_sends'));
    }

    public function testHiddenTagsCarryTheirMappingIdsWithoutClearingTheirRemoteMembership(): void
    {
        $this->sonarr();
        $this->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (10, 7, '')");
        $section = $this->config()['connections'][0];
        self::assertSame(10, $section['hidden_tags'][0]['mapping_id']);
        self::assertSame('Anime', $section['hidden_tags'][0]['label']);
        self::assertTrue($section['current_tags'][0]['links'][0]['hidden']);
        self::assertSame([], $section['current_tags'][0]['hide']);
    }

    public function testAnOffConnectionWithNoLinkStillOffersItsTagsAndWarnings(): void
    {
        $this->sonarr();
        $this->exec('DELETE FROM tag_mappings');
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, roles_json)
            VALUES (1, 'sonarr', '33', 'anime', '{\"auto_tag_rule\":[{\"id\":4,\"name\":\"Keep anime\"}]}')");
        $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 4, 'Keep anime', 1, '[33]')");
        $option = $this->config()['connections'][0]['options'][0];
        self::assertNull($option['linked_tag']);
        self::assertSame([], $option['links']);
        self::assertSame(['Rule Keep anime adds this tag back while it matches this series.'], $option['remove_warnings']);
        self::assertSame(['Rule Keep anime removes this tag if it does not match this series.'], $option['add_warnings']);
    }

    public function testTheLossWarningLeavesOutAnAppThatDoesNotCarryTheTag(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('manual', 'manual');
        $this->exec("UPDATE mediaserver_titles SET labels_json = '[]'");
        self::assertSame([], $this->config()['connections'][0]['options'][0]['remove_warnings']);
    }

    public function testAStrippedAddAndAnAddUndoneByALinkHaveTheirOwnLinesWithoutHide(): void
    {
        $this->sonarr();
        $outcome = new TitleAppTagEditOutcome(7, [
            new AppTagWrite(1, 'Sonarr Main', '33', 'anime', RemoteTagOperation::Add, AppTagWriteStatus::Reverted),
            new AppTagWrite(1, 'Sonarr Main', '33', 'anime', RemoteTagOperation::Add, AppTagWriteStatus::UndoneByLink),
        ], 0);
        $lines = $this->config($outcome)['results'];
        self::assertSame([
            'Sonarr Main removed anime again.',
            'Sonarr Main added anime, but a link removes it again because this title does not have the tag in this library.',
        ], array_column($lines, 'text'));
        self::assertSame([[], []], array_column($lines, 'hide'));
    }

    public function testARefusedPushNamesItsOperationAndItsTagRemainsOffered(): void
    {
        $this->sonarr();
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]'");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '33', 'anime-remote')");
        $attempts = TitleTagOwedPushRepository::REFUSED_ATTEMPTS;
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, attempts, available_at, created_at, updated_at)
            VALUES (10, 7, 'add', {$attempts}, '', '', '')");
        $section = $this->config()['connections'][0];
        self::assertSame('add', $section['refused_pushes'][0]['operation']);
        self::assertStringContainsString('Sonarr Main removed Anime again after the sync sent it.', $section['refused_pushes'][0]['message']);
        self::assertFalse($section['options'][0]['current']);
    }

    /** A copy's refused push shows the stored line, which names the folder the app holds. */
    public function testARefusedPushOfACopyShowsItsStoredReason(): void
    {
        $this->sonarr();
        $attempts = TitleTagOwedPushRepository::COPY_ATTEMPTS;
        $reason = 'Adding tag anime was not sent to Sonarr Main, because Show is a copy. Sonarr holds series 5 at "/tv/ANIME/Show", which is another folder than "/media/ANIME-DUB/Show". Only the title in that folder sends tags to it.';
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, attempts, last_error, available_at, created_at, updated_at)
            VALUES (10, 7, 'add', {$attempts}, '{$reason}', '', '', '')");

        $refused = $this->config()['connections'][0]['refused_pushes'][0];

        self::assertSame([true, $reason], [$refused['copy'], $refused['message']]);
    }

    public function testRemovalWarnsWhenAManualOwnerAlsoFeedsPlex(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('manual', 'manual');
        $option = $this->config()['connections'][0]['options'][0];
        self::assertSame(['Plex Main loses this label too, because nothing else here gives this title the tag.'], $option['remove_warnings']);
        self::assertSame([['mapping_id' => 10, 'warnings' => []]], $option['hide']);
    }

    public function testHideWarnsWhenTheHiddenLinkIsPlexsOnlyOwner(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('integration', 'mapping:10');
        $option = $this->config()['connections'][0]['options'][0];
        self::assertSame([['mapping_id' => 10, 'warnings' => ['Plex Main loses this label too, because nothing else here gives this title the tag.']]], $option['hide']);
    }

    public function testAnotherAppsImportedOwnerWarnsThatTheTagComesBack(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('integration', 'mapping:20');
        $option = $this->config()['connections'][0]['options'][0];
        self::assertSame(['Plex Main also gives this title the tag, so the link adds it back to Sonarr Main. Remove it there too.'], $option['remove_warnings']);
        self::assertSame([['mapping_id' => 10, 'warnings' => []]], $option['hide']);
    }

    public function testAPullOrHiddenLinkDoesNotRemoveTheOwnersHere(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('manual', 'manual');
        $this->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 10");
        self::assertSame([], $this->config()['connections'][0]['options'][0]['remove_warnings']);
        $this->exec("UPDATE tag_mappings SET direction = 'bidirectional' WHERE id = 10");
        $this->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (10, 7, '')");
        self::assertSame([], $this->config()['connections'][0]['options'][0]['remove_warnings']);
    }

    public function testAPullLinkRemovalWarnsWhenItsImportedOwnerIsPlexsOnlyOwner(): void
    {
        $this->sonarr();
        $this->plex();
        $this->owner('integration', 'mapping:10');
        $this->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 10");
        $option = $this->config()['connections'][0]['options'][0];
        self::assertSame(['Plex Main loses this label too, because nothing else here gives this title the tag.'], $option['remove_warnings']);
        $this->owner('manual', 'manual');
        self::assertSame([], $this->config()['connections'][0]['options'][0]['remove_warnings']);
    }

    public function testRevertsNameTheirRulesAsOneCauseAmongSeveral(): void
    {
        $this->sonarr();
        $outcome = new TitleAppTagEditOutcome(7, [
            new AppTagWrite(1, 'Sonarr Main', '33', 'anime', RemoteTagOperation::Remove, AppTagWriteStatus::Reverted, ruleNames: ['A', 'B', 'C']),
            new AppTagWrite(1, 'Sonarr Main', '34', 'kids', RemoteTagOperation::Add, AppTagWriteStatus::Reverted, ruleNames: ['Kids only']),
            new AppTagWrite(1, 'Sonarr Main', '35', 'dub', RemoteTagOperation::Add, AppTagWriteStatus::Failed),
        ], 0);
        self::assertSame([
            'Sonarr Main added anime back. One of the rules A, B, and C still matches this series.',
            'Sonarr Main removed kids again. Rule Kids only does not match this series.',
            'Sonarr Main could not add dub.',
        ], array_column($this->config($outcome)['results'], 'text'));
    }

    public function testMappingIdsListEveryLinkOfTheShownSections(): void
    {
        $this->sonarr();
        $this->plex();
        self::assertSame([10, 20], $this->config()['mapping_ids']);
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertSame([10], $this->config()['mapping_ids']);
    }

    public function testDisabledDeletedUnrelatedAndUnsupportedConnectionsHaveNoSection(): void
    {
        $this->sonarr();
        $this->plex();
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        self::assertSame(['plex'], array_column($this->config()['connections'], 'type'));
        $this->exec("UPDATE connections SET deleted_at = '2026-10-22' WHERE id = 2");
        self::assertSame([], $this->config()['connections']);
        $this->exec("UPDATE connections SET enabled = 1, type = 'jellyfin' WHERE id = 1");
        self::assertSame([], $this->config()['connections']);
        $this->exec("UPDATE connections SET type = 'sonarr' WHERE id = 1");
        self::assertSame([], self::assertSucceeded($this->editor->config(8, []))['connections']);
    }

    /**
     * Plex labels a music album as it labels a movie or a series, so an album has a Plex section,
     * and a row whose kind Plex does not name has none, because no label write could reach it.
     */
    public function testAPlexMusicAlbumHasASectionAndARowWithNoKindHasNone(): void
    {
        $this->sonarr();
        $this->plex();
        $this->exec("UPDATE mediaserver_titles SET library_type = 'album'");
        self::assertSame(['sonarr', 'plex'], array_column($this->config()['connections'], 'type'));
        $this->exec('UPDATE mediaserver_titles SET library_type = NULL');
        self::assertSame(['sonarr'], array_column($this->config()['connections'], 'type'));
    }

    public function testPlexUsesLabelsWithoutASettingsLinkAndFoldsCase(): void
    {
        $this->plex();
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '99', 'ANIME')");
        $section = $this->config()['connections'][0];
        self::assertSame('', $section['settings_url']);
        self::assertSame('label', $section['tag_noun']);
        self::assertCount(1, $section['options']);
        self::assertSame(1, $section['options'][0]['linked_tag']);
        self::assertTrue($section['options'][0]['current']);
    }

    #[DataProvider('failedTables')]
    public function testAReadFailureFailsTheEditor(string $table): void
    {
        $this->sonarr();
        $this->exec('DROP TABLE ' . $table);
        self::assertTrue($this->editor->config(7, [])->isFailure());
    }

    /** @return iterable<string, array{string}> */
    public static function failedTables(): iterable
    {
        foreach (['mediamanager_titles', 'tag_mappings', 'tag_mapping_exclusions', 'tag_owed_pushes', 'mediamanager_auto_tag_rules'] as $table) {
            yield $table => [$table];
        }
    }

    public function testSavedResultsDistinguishRevertsFailuresAndLinksAndOfferHideOnlyForALinkedRevertedRemoval(): void
    {
        $this->sonarr();
        $outcome = new TitleAppTagEditOutcome(7, [
            new AppTagWrite(1, 'Sonarr Main', '33', 'anime-remote', RemoteTagOperation::Remove, AppTagWriteStatus::Reverted, ruleNames: ['Keep anime']),
            new AppTagWrite(1, 'Sonarr Main', '34', 'other', RemoteTagOperation::Remove, AppTagWriteStatus::Reverted),
            new AppTagWrite(1, 'Sonarr Main', '35', 'failed', RemoteTagOperation::Add, AppTagWriteStatus::Failed, 'Connection refused.'),
            new AppTagWrite(1, 'Sonarr Main', '36', 'returned', RemoteTagOperation::Remove, AppTagWriteStatus::UndoneByLink),
            new AppTagWrite(1, 'Sonarr Main', '37', 'kept', RemoteTagOperation::Add, AppTagWriteStatus::Kept),
        ], 0);
        $lines = $this->config($outcome)['results'];
        self::assertCount(4, $lines);
        self::assertSame('Sonarr Main added anime-remote back. Rule Keep anime still matches this series.', $lines[0]['text']);
        self::assertSame([['mapping_id' => 10, 'warnings' => []]], $lines[0]['hide']);
        self::assertSame('http://localhost:1/settings/tags', $lines[0]['settings_url']);
        self::assertSame([], $lines[1]['hide']);
        self::assertSame('Sonarr Main could not add failed. Connection refused.', $lines[2]['text']);
        self::assertSame('Sonarr Main removed returned, but a link adds it back because this title still has the tag in this library.', $lines[3]['text']);
    }

    /** @return EditorConfig */
    private function config(?TitleAppTagEditOutcome $outcome = null): array
    {
        return self::assertSucceeded($this->editor->config(7, self::assertSucceeded($this->assignments->listEffectiveForTitle(7)), $outcome));
    }

    private function sonarr(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
            VALUES (1, 'sonarr', 'Sonarr Main', 'sonarr', 1, '', '')");
        $this->exec("INSERT INTO mediamanager_titles (connection_id, service, remote_id, media_title_id, tags_json, created_at, updated_at)
            VALUES (1, 'sonarr', '101', 7, '[33]', '', '')");
        $this->exec("INSERT INTO tag_mappings (id, connection_id, tag_id, remote_key, remote_name, direction, created_at, updated_at)
            VALUES (10, 1, 1, '33', 'anime-remote', 'bidirectional', '', '')");
    }

    private function plex(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
            VALUES (2, 'plex', 'Plex Main', 'plex', 1, '', '')");
        $this->exec("INSERT INTO mediaserver_titles (connection_id, service, remote_id, media_title_id, library_type, labels_json, created_at, updated_at)
            VALUES (2, 'plex', '201', 7, 'series', '[\"Anime\"]', '', '')");
        $this->exec("INSERT INTO tag_mappings (id, connection_id, tag_id, remote_key, remote_name, direction, created_at, updated_at)
            VALUES (20, 2, 1, 'anime', 'Anime', 'outbound', '', '')");
    }

    private function owner(string $kind, string $key): void
    {
        $stmt = $this->db->prepare("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (7, 1, :kind, :key, '')");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $stmt->close();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
