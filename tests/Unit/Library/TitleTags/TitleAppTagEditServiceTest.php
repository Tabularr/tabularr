<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\AppTagChange;
use App\Library\TitleTags\Models\AppTagWrite;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleAppTagEditService;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleAppTagEditFixture;

/**
 * Drives one Save of Edit title tags over the production schema with a recording gateway, so
 * the write order, the ownership cleanup and the owed pushes settle against real rows.
 */
final class TitleAppTagEditServiceTest extends TestCase
{
    private const string NOW = '2026-10-22 12:00:00';
    private const int TITLE = 10;
    private const int SONARR = 1;
    private const int PLEX = 2;
    private const int RADARR = 3;

    private SqliteConnection $db;
    private RecordingRemoteTagGateway $gateway;
    private TitleAppTagEditService $service;
    private int $autoTagRules = 0;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->gateway = new RecordingRemoteTagGateway();
        $this->service = TitleAppTagEditFixture::service(
            $mainDatabase,
            $logger,
            new SqliteRunnerFactory(),
            $this->gateway,
            StubConnectionRegistry::withTypes('sonarr', 'plex', 'radarr'),
            self::createStub(VersionedCache::class),
        );
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASaveWithNoAppChangeReplacesTheManualTagsAsBefore(): void
    {
        $outcome = $this->save([1], []);

        self::assertSame([], $outcome->writes);
        self::assertSame(1, $outcome->manualRowsChanged);
        self::assertSame([['tag_id' => 1, 'source_kind' => 'manual']], $this->owners());
        self::assertSame([], $this->gateway->applied);
    }

    /**
     * A tag a person gave the title in Sonarr, which a library read of Sonarr stored before any
     * pull read it, has no owner here yet. A Save that changes another tag leaves it in Sonarr.
     */
    /**
     * A title purged while its dialog was open answers that it is gone and writes nothing, where
     * the save answered success because the insert takes only titles that still exist, as a save
     * for title 999999 did on guest 1088 on 2026-12-08. An app change for it is not sent either.
     */
    public function testASaveForATitleThatIsGoneSaysSoAndWritesNothing(): void
    {
        foreach ([[], [new AppTagChange(self::SONARR, ['hdr'], [], [])]] as $changes) {
            $saved = $this->service->save(999999, [1], $changes);

            self::assertTrue($saved->isFailure());
            self::assertSame('This title is no longer in the library.', $saved->getMessage());
        }
        self::assertSame([], $this->gateway->applied);
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 999999')));
    }

    public function testASaveOfAnotherTagLeavesAnAppTagNoPullHasReadYet(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'bidirectional');

        $this->save([2], []);

        self::assertSame([], $this->gateway->applied, 'The Save sent a change of a tag nobody touched.');
        self::assertSame('[33]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->pushes());
    }

    /** The same holds when the Save writes a tag change to another app first. */
    public function testASaveToAnotherAppLeavesAnAppTagNoPullHasReadYet(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'bidirectional');

        $this->save([], [new AppTagChange(self::RADARR, remove: ['7'])]);

        self::assertSame('[33]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->pushes());
    }

    public function testAnUnreachableAppFailsAloneAndItsCleanupIsSkipped(): void
    {
        $this->link(1, self::RADARR, '7', 1, 'outbound');
        $this->manual(1);
        $this->gateway->failApplyOnConnectionIds = [self::RADARR];

        $outcome = $this->save([1], [
            new AppTagChange(self::SONARR, remove: ['33']),
            new AppTagChange(self::RADARR, remove: ['7']),
        ]);

        self::assertSame(
            [[self::SONARR, 'kept', ''], [self::RADARR, 'failed', 'Radarr could not be reached.']],
            array_map(static fn(AppTagWrite $write): array => [$write->connectionId, $write->status->value, $write->message], $outcome->writes),
        );
        self::assertSame('[]', $this->tagsJson(self::SONARR));
        self::assertSame('[7]', $this->tagsJson(self::RADARR));
        self::assertSame([['tag_id' => 1, 'source_kind' => 'manual']], $this->owners());
    }

    public function testARevertedRemovalNamesTheRuleAndRefusesTheQueuedRepeat(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'outbound');
        $this->manual(1);
        $this->autoTagRule(self::SONARR, 'NOT X265', true, '[33]');
        $this->gateway->reportTagsByTitle = [self::TITLE => ['33']];

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, remove: ['33'])]));

        self::assertSame([AppTagWriteStatus::Reverted, ['NOT X265']], [$write->status, $write->ruleNames]);
        self::assertSame('[33]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->owners());
        self::assertSame(
            [['operation' => 'remove', 'attempts' => TitleTagOwedPushRepository::REFUSED_ATTEMPTS]],
            $this->pushes(),
        );
        self::assertCount(1, $this->gateway->applied, 'The refused repeat is not sent.');
    }

    public function testAStrippedAddIsRevertedAndGainsNoOwnerHere(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'outbound');
        $this->autoTagRule(self::SONARR, 'Anime only', true, '[44]');
        $this->autoTagRule(self::SONARR, 'Keeps anime', false, '[44]');
        $this->gateway->reportTagsByTitle = [self::TITLE => ['33']];

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, add: ['44'])]));

        self::assertSame([AppTagWriteStatus::Reverted, ['Anime only']], [$write->status, $write->ruleNames]);
        self::assertSame('[33]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->owners());
    }

    /**
     * A copy sends no tags. Save names the folder Sonarr holds the series at, the copy keeps
     * showing the series' tags, and the tag gains no owner here.
     */
    public function testATagEditFromACopyIsNotSentAndNamesTheFolderTheAppHolds(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'outbound');
        $where = 'Sonarr holds series 5 at "/tv/ANIME/Show", which is another folder than "/media/ANIME-DUB/Show".';
        $this->gateway->heldElsewhere = [self::TITLE => $where];

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, add: ['44'])]));

        self::assertSame(
            [AppTagWriteStatus::Failed, $where . ' A copy sends no tags, so edit them from the title in that folder.'],
            [$write->status, $write->message],
        );
        self::assertSame('[33]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->owners());
        self::assertSame([['operation' => 'add', 'title_ids' => []]], array_map(
            static fn(array $applied): array => ['operation' => $applied['operation'], 'title_ids' => $applied['title_ids']],
            $this->gateway->applied,
        ));
    }

    public function testACreatedTagIsMadeInTheAppAndRecordedInItsCatalog(): void
    {
        $this->gateway->keysByLabel = ['keep-forever' => '55'];

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, create: ["Keep Forever"])]));

        self::assertSame([AppTagWriteStatus::Kept, '55', 'keep-forever', true], [$write->status, $write->tagKey, $write->tagLabel, $write->created]);
        self::assertSame([['', 'keep-forever']], $this->gateway->ensured);
        self::assertSame('[33,55]', $this->tagsJson(self::SONARR));
        self::assertSame(
            'keep-forever',
            $this->db->querySingle("SELECT name FROM mediamanager_tags WHERE connection_id = 1 AND remote_tag_id = '55'"),
        );
        self::assertSame(
            [['Keep Forever', '55', 'keep-forever', 'bidirectional']],
            $this->rows("SELECT t.label, m.remote_key, m.remote_name, m.direction FROM tag_mappings m JOIN tags t ON t.id = m.tag_id WHERE m.connection_id = 1"),
            'The created app tag has a tag here of the typed name, linked to it.',
        );
    }

    /** A Plex label created on the title gets a tag here of its name, linked Both Ways, which the title then has. */
    public function testACreatedPlexLabelMakesALinkedTagHereThatTheTitleHas(): void
    {
        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::PLEX, create: ['Date Night'])]));

        self::assertSame([AppTagWriteStatus::Kept, 'Date Night'], [$write->status, $write->tagKey]);
        self::assertSame(
            [['Date Night', 'Date Night', 'bidirectional']],
            $this->rows('SELECT t.label, m.remote_key, m.direction FROM tag_mappings m JOIN tags t ON t.id = m.tag_id WHERE m.connection_id = 2'),
        );
        self::assertSame([['Date Night', 'integration']], $this->rows(
            "SELECT t.label, a.source_kind FROM media_title_tags a JOIN tags t ON t.id = a.tag_id WHERE a.media_title_id = 10",
        ));
    }

    /** An app tag a link names already is in the tagging system, so a create of it makes no tag here. */
    public function testACreatedAppTagALinkNamesAlreadyMakesNoTagHere(): void
    {
        $this->link(1, self::PLEX, 'Date Night', 1, 'inbound');

        $this->save([], [new AppTagChange(self::PLEX, create: ['date night'])]);

        self::assertSame(['Dont encode', 'Anime'], array_column($this->rows('SELECT label FROM tags ORDER BY id'), 0));
        self::assertSame([['1']], $this->rows('SELECT tag_id FROM tag_mappings'));
    }

    /**
     * A tag here sent to Plex, which it has no link to, is added to the title by its label, linked
     * Both Ways, and queued and sent to every other title in Plex that has it.
     */
    public function testATagSentToPlexWithNoLinkIsLinkedAddedAndSentToEveryTitleThatHasIt(): void
    {
        $this->secondPlexTitleWithAnime();

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::PLEX, send: [2])]));

        self::assertSame([AppTagWriteStatus::Kept, 'Anime', 2], [$write->status, $write->tagKey, $write->sentTagId]);
        self::assertSame([['2', 'Anime', 'Anime', 'bidirectional']], $this->rows('SELECT tag_id, remote_key, remote_name, direction FROM tag_mappings'));
        self::assertSame(
            [['add', 'Anime', [10]], ['add', 'Anime', [11]]],
            array_map(static fn(array $apply): array => [$apply['operation'], $apply['tag'], $apply['title_ids']], $this->gateway->applied),
            'The title is written at once, and the inline drain sends the new link to the other title.',
        );
        self::assertSame([['2', 'integration']], $this->rows('SELECT tag_id, source_kind FROM media_title_tags WHERE media_title_id = 10'));
    }

    /**
     * Save's inline drain sends the new link's pushes before the older pushes that wait, so the
     * other titles the note counts get the tag at Save. Five hundred older pushes of a lower link
     * number fill the drain's limit, and before this the new link's push to title 11 waited.
     */
    public function testANewLinksPushesGoBeforeOlderQueuedPushes(): void
    {
        $this->secondPlexTitleWithAnime();
        $this->link(1, self::PLEX, 'Dont encode', 1, 'bidirectional');
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1000 UNION ALL SELECT i + 1 FROM n WHERE i < 1499)
             INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             SELECT i, 'Waiting ' || i, 'waiting ' || i, '/media/waiting-' || i, 'series', '{$now}', '{$now}' FROM n",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, available_at, attempts, created_at, updated_at)
             SELECT 1, id, 'add', '2000-01-01', 0, '{$now}', '{$now}' FROM media_titles WHERE id >= 1000",
        ));

        $this->save([], [new AppTagChange(self::PLEX, send: [2])]);

        self::assertContains(
            ['add', 'Anime', [11]],
            array_map(static fn(array $apply): array => [$apply['operation'], $apply['tag'], $apply['title_ids']], $this->gateway->applied),
        );
        self::assertSame([['0']], $this->rows("SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL AND mapping_id <> 1"));
        self::assertSame([['1']], $this->rows('SELECT COUNT(*) FROM tag_owed_pushes WHERE mapping_id = 1'), 'The new link took one of the 500 places.');
    }

    /**
     * Each section's note says Save adds its new link's tag to this title and 500 others, so a
     * Save that makes two links sends up to 500 pushes of each, where one shared limit of 500
     * gave the first link all of them and the second none. Both tags are on 600 other titles in
     * Plex here.
     */
    public function testASaveThatMakesTwoLinksSendsEachOfThemToAsManyTitlesAsItsNoteSays(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1000 UNION ALL SELECT i + 1 FROM n WHERE i < 1599)
             INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             SELECT i, 'Tagged ' || i, 'tagged ' || i, '/media/tagged-' || i, 'series', '{$now}', '{$now}' FROM n",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
             SELECT id, 2, 'plex', 'rk-' || id, '1', 'series', '[]', '{$now}', '{$now}' FROM media_titles WHERE id >= 1000",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
             SELECT media_titles.id, tag.id, 'manual', 'manual', '{$now}', '{$now}' FROM media_titles, (SELECT 1 AS id UNION ALL SELECT 2) AS tag WHERE media_titles.id >= 1000",
        ));

        $this->save([], [new AppTagChange(self::PLEX, send: [1, 2])]);

        $sent = [];
        foreach ($this->gateway->applied as $apply) {
            if ($apply['operation'] === 'add') {
                $sent[$apply['tag']] = array_unique([...($sent[$apply['tag']] ?? []), ...array_filter($apply['title_ids'], static fn(int $id): bool => $id >= 1000)]);
            }
        }
        $counts = array_map(count(...), $sent) + ['Anime' => 0, 'Dont encode' => 0];
        ksort($counts);
        self::assertSame(['Anime' => 500, 'Dont encode' => 500], $counts);
    }

    /** A tag sent to Plex that already links there is added by its link, and no link is made. */
    public function testATagSentToPlexThatLinksThereIsAddedByItsLinkOnly(): void
    {
        $this->link(5, self::PLEX, 'anime', 2, 'bidirectional');

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::PLEX, send: [2])]));

        self::assertSame([AppTagWriteStatus::Kept, 'anime'], [$write->status, $write->tagKey]);
        self::assertSame([['5']], $this->rows('SELECT id FROM tag_mappings'));
    }

    /** A tag sent to Sonarr is added by the catalog tag of its dashed name and linked to that tag's number. */
    public function testATagSentToSonarrIsLinkedToTheCatalogTagOfItsName(): void
    {
        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, send: [2])]));

        self::assertSame([AppTagWriteStatus::Kept, '44'], [$write->status, $write->tagKey]);
        self::assertSame([['2', '44', 'anime', 'bidirectional']], $this->rows('SELECT tag_id, remote_key, remote_name, direction FROM tag_mappings'));
        self::assertSame('[33,44]', $this->tagsJson(self::SONARR));
    }

    /** A send to an app tag another tag here links to is refused before anything is written. */
    public function testASendToAnAppTagAnotherTagLinksToIsRefused(): void
    {
        $this->link(5, self::PLEX, 'Anime', 1, 'inbound');

        $saved = $this->service->save(self::TITLE, [], [new AppTagChange(self::PLEX, send: [2])]);

        self::assertSame(
            [false, 'Anime is not sent to Plex, because the label Anime there is linked to the tag Dont encode here. Pick Dont encode instead.'],
            [$saved->isSuccess(), $saved->getMessage()],
        );
        self::assertSame([], $this->gateway->applied);
    }

    /** A created name that is a tag here, active or archived, is refused, because Save would make that tag again. */
    public function testACreatedNameThatIsATagHereIsRefused(): void
    {
        $saved = $this->service->save(self::TITLE, [], [new AppTagChange(self::PLEX, create: ['  ANIME '])]);
        self::assertSame([false, 'Anime is a tag here already. Pick it in the Plex section to send it there.'], [$saved->isSuccess(), $saved->getMessage()]);

        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1 WHERE id = 2'));
        $archived = $this->service->save(self::TITLE, [], [new AppTagChange(self::PLEX, create: ['anime'])]);
        self::assertSame([false, 'Restore the tag Anime before you create it in Plex.'], [$archived->isSuccess(), $archived->getMessage()]);
        self::assertSame([], $this->gateway->applied);
    }

    public function testRemovingAnAppTagRemovesTheManualAndRuleOwnersALinkWouldPushBack(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'bidirectional');
        $this->manual(1);
        $ruleId = $this->localRule(1);
        $this->owner(1, 'rule', (string) $ruleId);
        $this->owner(1, 'integration', 'mapping:1');

        $write = $this->onlyWrite($this->save([1], [new AppTagChange(self::SONARR, remove: ['33'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame([], $this->owners());
        self::assertSame(1, $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definition_titles WHERE definition_id = {$ruleId} AND media_title_id = 10 AND kind = 'exclusion'",
        ));
        self::assertSame([], $this->pushes(), 'The queued repeat of a kept removal is superseded.');
        self::assertCount(1, $this->gateway->applied);
    }

    public function testAPullLinkIsWrittenAndKeepsTheOwnersHere(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'inbound');
        $this->manual(1);
        $this->owner(1, 'integration', 'mapping:1');

        $write = $this->onlyWrite($this->save([1], [new AppTagChange(self::SONARR, remove: ['33'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame('[]', $this->tagsJson(self::SONARR));
        self::assertSame([['tag_id' => 1, 'source_kind' => 'manual']], $this->owners(), 'The pull dropped its own row and left the manual one.');
    }

    public function testAKeptAddOnAnOutboundLinkGainsAManualOwnerSoTheLinkKeepsIt(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'outbound');

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, add: ['44'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame('[33,44]', $this->tagsJson(self::SONARR));
        self::assertSame([['tag_id' => 2, 'source_kind' => 'manual']], $this->owners());
        self::assertSame([], $this->pushes());
        self::assertCount(1, $this->gateway->applied);
    }

    public function testAKeptAddOnAHiddenOutboundLinkGainsNoOwnerHere(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'outbound');
        $this->hide(1);

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, add: ['44'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame('[33,44]', $this->tagsJson(self::SONARR));
        self::assertSame([], $this->owners(), 'A hidden link pushes nothing, so the add needs no owner here.');
        self::assertSame([], $this->pushes());
    }

    public function testRemovingAnAppTagKeepsTheOwnersOfALinkHiddenOnTheTitle(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'bidirectional');
        $this->hide(1);
        $this->manual(1);
        $ruleId = $this->localRule(1);
        $this->owner(1, 'rule', (string) $ruleId);

        $write = $this->onlyWrite($this->save([1], [new AppTagChange(self::SONARR, remove: ['33'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame('[]', $this->tagsJson(self::SONARR));
        self::assertSame([['tag_id' => 1, 'source_kind' => 'manual'], ['tag_id' => 1, 'source_kind' => 'rule']], $this->owners());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM tag_definition_titles WHERE definition_id = {$ruleId} AND kind = 'exclusion'"));
        self::assertSame([], $this->pushes(), 'The hidden pair owes nothing, so its owners here send nothing back.');
    }

    public function testAnotherOwnerThatSendsTheTagBackMarksTheWriteUndoneByALink(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'outbound');
        $this->link(2, self::PLEX, 'Kids', 1, 'inbound');
        $this->owner(1, 'integration', 'mapping:2');

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, remove: ['33'])]));

        self::assertSame(AppTagWriteStatus::UndoneByLink, $write->status);
        self::assertSame(
            [['operation' => 'remove', 'tag' => '33'], ['operation' => 'add', 'tag' => '33']],
            array_map(static fn(array $call): array => ['operation' => $call['operation'], 'tag' => $call['tag']], $this->gateway->applied),
        );
    }

    public function testAQueuedPushThatTheDirectWriteSupersedesIsDeleted(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'bidirectional');
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, attempts, last_error, available_at, created_at, updated_at)
             VALUES (1, 10, 'remove', 0, NULL, '2026-10-22 12:00:00', '2026-10-22 12:00:00', '2026-10-22 12:00:00')",
        ));

        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::SONARR, add: ['44'])]));

        self::assertSame(AppTagWriteStatus::Kept, $write->status);
        self::assertSame([], $this->pushes());
        self::assertSame([['tag_id' => 2, 'source_kind' => 'integration']], $this->owners());
        self::assertCount(1, $this->gateway->applied, 'The stale removal never reaches the app.');
    }

    public function testAPlexLabelIsRemovedByName(): void
    {
        $write = $this->onlyWrite($this->save([], [new AppTagChange(self::PLEX, remove: ['Kids'])]));

        self::assertSame([AppTagWriteStatus::Kept, 'Kids'], [$write->status, $write->tagKey]);
        self::assertSame('[]', $this->db->querySingle('SELECT labels_json FROM mediaserver_titles WHERE connection_id = 2'));
    }

    public function testRemovesGoBeforeAdds(): void
    {
        $this->save([], [new AppTagChange(self::SONARR, add: ['44'], remove: ['33'])]);

        self::assertSame(['remove', 'add'], array_column($this->gateway->applied, 'operation'));
    }

    public function testAConnectionThatDoesNotHoldTheTitleRefusesTheWholeSave(): void
    {
        $this->db->exec('DELETE FROM mediamanager_titles WHERE connection_id = 3');

        $saved = $this->service->save(self::TITLE, [1], [
            new AppTagChange(self::SONARR, remove: ['33']),
            new AppTagChange(self::RADARR, add: ['7']),
        ]);

        self::assertSame([false, 'Radarr does not hold this title.'], [$saved->isSuccess(), $saved->getMessage()]);
        self::assertSame([], $this->gateway->applied);
        self::assertSame([], $this->owners());
    }

    public function testAServarrTagNamedByLabelIsRefused(): void
    {
        $saved = $this->service->save(self::TITLE, [], [new AppTagChange(self::SONARR, add: ['anime'])]);

        self::assertSame([false, 'Sonarr names its tags by number.'], [$saved->isSuccess(), $saved->getMessage()]);
    }

    /**
     * @param list<int> $manualTagIds
     * @param list<AppTagChange> $changes
     */
    private function save(array $manualTagIds, array $changes): TitleAppTagEditOutcome
    {
        $saved = $this->service->save(self::TITLE, $manualTagIds, $changes);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    /** Title 11, a second series Plex holds, which has the tag Anime here. */
    private function secondPlexTitleWithAnime(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (11, 'Other Show', 'other show', '/media/other-show', 'series', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
             VALUES (11, 2, 'plex', 'rk-11', '1', 'series', '[]', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (11, 2, 'person', '', '{$now}')",
        ));
    }

    /** @return list<list<string>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = array_map(static fn(mixed $value): string => RowCast::string($value), $row);
        }

        return $rows;
    }

    private function onlyWrite(TitleAppTagEditOutcome $outcome): AppTagWrite
    {
        self::assertCount(1, $outcome->writes);

        return $outcome->writes[0];
    }

    private function tagsJson(int $connectionId): string
    {
        return RowCast::string($this->db->querySingle("SELECT tags_json FROM mediamanager_titles WHERE connection_id = {$connectionId}"));
    }

    /** @return list<array{tag_id: int, source_kind: string}> */
    private function owners(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT tag_id, source_kind FROM media_title_tags WHERE media_title_id = 10 ORDER BY tag_id, source_kind');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = ['tag_id' => RowCast::int($row['tag_id'] ?? null), 'source_kind' => RowCast::string($row['source_kind'] ?? null)];
        }

        return $rows;
    }

    /** @return list<array{operation: string, attempts: int}> */
    private function pushes(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT send_operation, attempts FROM tag_mapping_titles WHERE send_state IS NOT NULL AND media_title_id = 10 ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = ['operation' => RowCast::string($row['operation'] ?? null), 'attempts' => RowCast::int($row['attempts'] ?? null)];
        }

        return $rows;
    }

    private function link(int $id, int $connectionId, string $remoteKey, int $tagId, string $direction): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (%d, '%s', %d, '%s', '', %d, 1, '%s', '%s')",
            $id,
            $direction,
            $connectionId,
            $remoteKey,
            $tagId,
            self::NOW,
            self::NOW,
        )));
    }

    private function hide(int $mappingId): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (%d, 10, '%s')",
            $mappingId,
            self::NOW,
        )));
    }

    private function manual(int $tagId): void
    {
        $this->owner($tagId, 'manual', 'manual');
    }

    private function owner(int $tagId, string $kind, string $key): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, %d, '%s', '%s', '%s')",
            $tagId,
            $kind,
            $key,
            self::NOW,
            self::NOW,
        )));
    }

    private function localRule(int $tagId): int
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_definitions (kind, name, name_normalized, enabled, config_json, created_at, updated_at)
             VALUES ('rule', 'Encoded titles', 'encoded titles', 1,
                     '{\"assignment_mode\":\"add_only\",\"file_match_mode\":\"any_file\",\"conditions\":[]}', '%s', '%s')",
            self::NOW,
            self::NOW,
        )));
        $ruleId = (int) $this->db->lastInsertRowID();
        self::assertTrue($this->db->exec("INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES ({$ruleId}, {$tagId})"));

        return $ruleId;
    }

    private function autoTagRule(int $connectionId, string $name, bool $removesAutomatically, string $tagIdsJson): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (%d, %d, '%s', %d, '%s')",
            $connectionId,
            ++$this->autoTagRules,
            $name,
            $removesAutomatically ? 1 : 0,
            $tagIdsJson,
        )));
    }

    private function seed(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'dont-encode', 'Dont encode', 'dont encode', '', '{$now}', '{$now}'),
                    (2, 'anime', 'Anime', 'anime', '', '{$now}', '{$now}')",
        ));
        // Each config_key matches StubConnectionRegistry's connection id for the type.
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}'),
                    (2, 'plex', 'Plex', 'plex', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}'),
                    (3, 'radarr', 'Radarr', 'radarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (10, 'Some Show', 'some show', '/media/some-show', 'series', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (10, 1, 101, '[33]', '{$now}', '{$now}', 'sonarr'),
                    (10, 3, 301, '[7]', '{$now}', '{$now}', 'radarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
             VALUES (10, 2, 'plex', 'rk-10', '1', 'series', '[\"Kids\"]', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
             VALUES (1, 'sonarr', '33', 'dont-dl-x265'), (1, 'sonarr', '44', 'anime')",
        ));
    }
}
