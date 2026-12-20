<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\MediaManagerTitleEditService;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRefusal;
use App\MediaManager\Models\MediaManagerTitleSaveResult;
use App\MediaManager\Models\MediaManagerTitleState;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\FakeTitleEditor;
use Tests\Support\MediaManager\TitleEditServiceFactory;

/**
 * Drives Edit Title through a fake editor over the production schema, so the satellite update,
 * the tag mirror and the scoped pull settle against real rows.
 */
final class MediaManagerTitleEditServiceTest extends TestCase
{
    private const string NOW = '2026-10-25 12:00:00';
    private const int TITLE = 10;
    private const int SONARR = 1;
    private const int RADARR = 3;
    private const int LIDARR = 4;

    private SqliteConnection $db;
    private FakeTitleEditor $editor;
    private MediaManagerTitleEditService $service;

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

        $this->editor = new FakeTitleEditor();
        $this->service = TitleEditServiceFactory::create(
            $mainDatabase,
            $logger,
            new MediaManagerTitleEditors(['sonarr' => $this->editor, 'radarr' => $this->editor]),
            self::createStub(VersionedCache::class),
        );
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAPlainChangeUpdatesTheSatelliteColumnsAndLeavesTheTags(): void
    {
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::accepted(
            'Sonarr Main',
            ['monitored', 'qualityProfileId'],
            [],
            [],
            [],
            new MediaManagerTitleState(false, 'Ultra-HD', 'French', 'dvd', 'DVD order', 'daily', ['33']),
        ));

        $result = $this->save(self::SONARR, ['monitored' => false, 'qualityProfileId' => '7']);

        self::assertSame([[self::SONARR, 'sonarr', '101']], $this->editor->refs);
        self::assertSame(['monitored' => false, 'qualityProfileId' => '7'], $this->editor->patches[0]->values);
        self::assertSame([], $result->tagChanges);
        self::assertTrue($result->outcome->keptEverything());
        self::assertSame(
            ['monitored' => 0, 'quality_profile' => 'Ultra-HD', 'metadata_language' => 'French', 'episode_order' => 'dvd', 'episode_order_name' => 'DVD order', 'tags_json' => '[33]'],
            $this->satellite(self::SONARR),
        );
    }

    public function testEveryRowOfTheRemoteItemTakesTheAnsweredValues(): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (11, 'Some Show', 'some show', '/media/some-show-2', 'series', '%s', '%s')",
            self::NOW,
            self::NOW,
        ));
        $this->db->exec(sprintf(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, monitored, tags_json, created_at, updated_at, service)
             VALUES (11, 1, '101', 1, '[33]', '%s', '%s', 'sonarr')",
            self::NOW,
            self::NOW,
        ));
        $this->editor->answer = $this->sonarrAccepted(new MediaManagerTitleState(false, 'HD', null, null, null, 'daily', ['33']));

        $this->save(self::SONARR, ['monitored' => false]);

        self::assertSame(0, $this->db->querySingle('SELECT monitored FROM mediamanager_titles WHERE media_title_id = 11'));
    }

    public function testARefusedFieldReportsTheAppsValueAndTheSatelliteTakesIt(): void
    {
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::accepted(
            'Radarr',
            [],
            [new MediaManagerTitleRefusal('qualityProfileId', 'Quality profile', '4', 'HD-1080p')],
            [],
            [],
            new MediaManagerTitleState(true, 'HD-1080p', null, null, null, 'daily', ['7']),
        ));

        $result = $this->save(self::RADARR, ['qualityProfileId' => '9']);

        self::assertFalse($result->outcome->keptEverything());
        self::assertSame(
            [['key' => 'qualityProfileId', 'label' => 'Quality profile', 'value' => '4', 'value_label' => 'HD-1080p']],
            $result->toArray()['refused'],
        );
        self::assertSame('HD-1080p', $this->satellite(self::RADARR)['quality_profile']);
    }

    public function testARuleAddedTagIsMirroredPulledAndNamesItsRules(): void
    {
        $this->link(1, self::SONARR, '44', 2, 'inbound');
        $this->autoTagRule(self::SONARR, 1, 'Anime Titles', false, '[44]');
        $this->autoTagRule(self::SONARR, 2, 'Strict anime', true, '[44,45]');
        $this->autoTagRule(self::SONARR, 3, 'Other', true, '[45]');
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::accepted(
            'Sonarr Main',
            ['seriesType'],
            [],
            [new MediaManagerTitleFieldOption('44', 'anime')],
            [],
            new MediaManagerTitleState(true, 'HD', null, null, null, 'daily', ['33', '44']),
        ));

        $result = $this->save(self::SONARR, ['seriesType' => 'anime']);

        self::assertSame(
            [['id' => '44', 'label' => 'anime', 'change' => 'added', 'rules' => ['Anime Titles', 'Strict anime']]],
            $result->toArray()['tag_changes'],
        );
        self::assertSame('[33,44]', $this->satellite(self::SONARR)['tags_json']);
        self::assertSame([['tag_id' => 2, 'source_kind' => 'connection']], $this->owners(), 'The answer is a read of Sonarr, which turned the linked tag on.');
    }

    public function testARuleRemovedTagNamesOnlyTheRulesThatRemoveTagsAndIsReadAsRemovedThere(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'inbound');
        $this->owner(1, 'connection', '1');
        // Sonarr's last read held the tag on the series.
        self::assertTrue($this->db->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at) VALUES (1, 10, 1, '" . self::NOW . "')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (1, 10, '101', '" . self::NOW . "')"));
        $this->autoTagRule(self::SONARR, 1, 'Keeps it', false, '[33]');
        $this->autoTagRule(self::SONARR, 2, 'Takes it off', true, '[33]');
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::accepted(
            'Sonarr Main',
            ['qualityProfileId'],
            [],
            [],
            [new MediaManagerTitleFieldOption('33', 'dont-dl-x265')],
            new MediaManagerTitleState(true, 'HD', null, null, null, 'daily', []),
        ));

        $result = $this->save(self::SONARR, ['qualityProfileId' => '2']);

        self::assertSame(
            [['id' => '33', 'label' => 'dont-dl-x265', 'change' => 'removed', 'rules' => ['Takes it off']]],
            $result->toArray()['tag_changes'],
        );
        self::assertSame('[]', $this->satellite(self::SONARR)['tags_json']);
        self::assertSame([], $this->owners());
    }

    public function testATagChangedInTheAppSinceTheLastSyncIsMirroredWithNoRuleLine(): void
    {
        $this->editor->answer = $this->sonarrAccepted(new MediaManagerTitleState(true, 'HD', null, null, null, 'daily', ['33', '50']));

        $result = $this->save(self::SONARR, ['monitored' => true]);

        self::assertSame([], $result->tagChanges);
        self::assertSame('[33,50]', $this->satellite(self::SONARR)['tags_json']);
    }

    public function testAFailedWriteChangesNothingHere(): void
    {
        $this->link(1, self::SONARR, '33', 1, 'inbound');
        $this->owner(1, 'connection', '1');
        $before = $this->satellite(self::SONARR);
        $this->editor->answer = Result::dependencyFailure('Sonarr Main could not be reached.');

        $saved = $this->service->save(self::TITLE, self::SONARR, new MediaManagerTitlePatch(['monitored' => false]));

        self::assertTrue($saved->isFailure());
        self::assertSame('Sonarr Main could not be reached.', $saved->getMessage());
        self::assertSame($before, $this->satellite(self::SONARR));
        self::assertSame([['tag_id' => 1, 'source_kind' => 'connection']], $this->owners());
    }

    public function testARefusedSaveCarriesTheFieldErrorsAndChangesNothingHere(): void
    {
        $before = $this->satellite(self::SONARR);
        $this->editor->answer = Result::successWithObject(MediaManagerTitleEditOutcome::rejected(
            'Sonarr Main',
            ['qualityProfileId' => ['Quality Profile does not exist']],
        ));

        $result = $this->save(self::SONARR, ['qualityProfileId' => '99']);

        self::assertFalse($result->outcome->isAccepted());
        self::assertSame(['qualityProfileId' => ['Quality Profile does not exist']], $result->toArray()['field_errors']);
        self::assertSame($before, $this->satellite(self::SONARR));
    }

    public function testAConnectionThatIsOffOrHasNoEditorIsRefusedBeforeTheEditor(): void
    {
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 3');

        $off = $this->service->save(self::TITLE, self::RADARR, new MediaManagerTitlePatch(['monitored' => false]));
        $lidarr = $this->service->form(self::TITLE, self::LIDARR);
        $missing = $this->service->form(99, self::SONARR);

        self::assertTrue($off->isFailure());
        self::assertSame('The connection is off or does not hold this title.', $off->getMessage());
        self::assertTrue($lidarr->isFailure());
        self::assertSame(NameMark::fromStars('Lidarr has no *Edit Title*.'), $lidarr->getMessage());
        self::assertTrue($missing->isFailure());
        self::assertSame([], $this->editor->refs);
    }

    public function testTheFormIsTheEditorsFormForTheTitlesItem(): void
    {
        $form = $this->service->form(self::TITLE, self::RADARR);

        self::assertTrue($form->isSuccess());
        self::assertSame('Fake', $form->getValue()->connectionName);
        self::assertSame([[self::RADARR, 'radarr', '301']], $this->editor->refs);
    }

    public function testConnectionsListTheEditableHoldersByNameAndLeaveOutTheRest(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (5, 'sonarr-4k', 'sonarr 4K', 'sonarr', 1, NULL, 'localhost', 1, 'test', '2026-10-25', '2026-10-25'),
                    (6, 'sonarr-off', 'Sonarr Off', 'sonarr', 0, NULL, 'localhost', 1, 'test', '2026-10-25', '2026-10-25'),
                    (7, 'sonarr-new', 'Sonarr New', 'sonarr', 1, NULL, 'localhost', 1, 'test', '2026-10-25', '2026-10-25')");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES (10, 5, '501', '2026-10-25', '2026-10-25', 'sonarr'),
                    (10, 6, '601', '2026-10-25', '2026-10-25', 'sonarr'),
                    (10, 7, NULL, '2026-10-25', '2026-10-25', 'sonarr')");

        $connections = $this->service->connections(self::TITLE);

        self::assertTrue($connections->isSuccess());
        self::assertSame(
            [
                ['connection_id' => 3, 'name' => 'Radarr', 'type' => 'radarr'],
                ['connection_id' => 5, 'name' => 'sonarr 4K', 'type' => 'sonarr'],
                ['connection_id' => 1, 'name' => 'Sonarr Main', 'type' => 'sonarr'],
            ],
            array_map(static fn($connection): array => $connection->toArray(), $connections->getValue()),
            'Lidarr has no editor, an off connection and a row with no remote id offer nothing.',
        );
        self::assertSame([], $this->service->connections(0)->getValue());
        self::assertSame([], $this->service->connections(99)->getValue());
    }

    public function testAutoTagRulesAreFoundPerConnection(): void
    {
        $this->autoTagRule(self::SONARR, 1, 'Anime Titles', false, '[44]');

        self::assertTrue($this->service->hasAutoTagRules(self::SONARR)->getValue());
        self::assertFalse($this->service->hasAutoTagRules(self::RADARR)->getValue());
    }

    /** @param array<string, bool|string> $values */
    private function save(int $connectionId, array $values): MediaManagerTitleSaveResult
    {
        $saved = $this->service->save(self::TITLE, $connectionId, new MediaManagerTitlePatch($values));
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    /** @return Result<MediaManagerTitleEditOutcome> */
    private function sonarrAccepted(MediaManagerTitleState $state): Result
    {
        return Result::successWithObject(MediaManagerTitleEditOutcome::accepted('Sonarr Main', ['monitored'], [], [], [], $state));
    }

    /** @return array<string, mixed> */
    private function satellite(int $connectionId): array
    {
        $result = $this->db->query(
            'SELECT monitored, quality_profile, metadata_language, episode_order, episode_order_name, tags_json
               FROM mediamanager_titles WHERE media_title_id = 10 AND connection_id = ' . $connectionId,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return $row;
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

    private function owner(int $tagId, string $kind, string $key): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, %d, '%s', '%s', '%s')",
            $tagId,
            $kind,
            $key,
            self::NOW,
        )));
    }

    private function autoTagRule(int $connectionId, int $remoteRuleId, string $name, bool $removesAutomatically, string $tagIdsJson): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (%d, %d, '%s', %d, '%s')",
            $connectionId,
            $remoteRuleId,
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
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr Main', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}'),
                    (3, 'radarr', 'Radarr', 'radarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}'),
                    (4, 'lidarr', 'Lidarr', 'lidarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (10, 'Some Show', 'some show', '/media/some-show', 'series', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, monitored, quality_profile, tags_json, created_at, updated_at, service)
             VALUES (10, 1, '101', 1, 'HD', '[33]', '{$now}', '{$now}', 'sonarr'),
                    (10, 3, '301', 1, 'Any', '[7]', '{$now}', '{$now}', 'radarr'),
                    (10, 4, '401', 1, 'Lossless', '[]', '{$now}', '{$now}', 'lidarr')",
        ));
    }
}
