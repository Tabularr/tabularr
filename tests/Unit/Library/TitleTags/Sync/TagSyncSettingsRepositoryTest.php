<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Sync\TagFilterSet;
use App\Library\TitleTags\Sync\TagRemoteDeleteAction;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncScope;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use PHPUnit\Framework\TestCase;

/** One settings row per connection, listed with the connections a tag sync serves. */
final class TagSyncSettingsRepositoryTest extends TestCase
{
    private const array TYPES = ['sonarr', 'radarr', 'lidarr', 'plex'];

    private SqliteConnection $db;
    private TagSyncSettingsRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->repository = new TagSyncSettingsRepository($mainDatabase, $logger, new SqliteRunnerFactory());

        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at) VALUES
                (1, 'plex-main', 'Plex Main', 'plex', 1, NULL),
                (2, 'sonarr-main', 'Sonarr Main', 'sonarr', 1, NULL),
                (3, 'radarr-main', 'Radarr Main', 'radarr', 1, NULL),
                (4, 'sonarr-anime', 'Sonarr Anime', 'sonarr', 1, NULL),
                (5, 'tdarr', 'Tdarr', 'tdarr', 1, NULL),
                (6, 'sonarr-off', 'Sonarr Old', 'sonarr', 0, NULL),
                (7, 'radarr-gone', 'Radarr Gone', 'radarr', 1, '2026-09-01 00:00:00')",
        ));
    }

    public function testListNamesEveryEnabledConnectionOfTheTypesInTypeOrderThenName(): void
    {
        $listed = $this->repository->listConnections(self::TYPES);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        self::assertSame(
            [[4, 'Sonarr Anime', 'sonarr'], [2, 'Sonarr Main', 'sonarr'], [3, 'Radarr Main', 'radarr'], [1, 'Plex Main', 'plex']],
            array_map(
                static fn(TagSyncConnection $connection): array => [$connection->connectionId, $connection->name, $connection->type],
                $listed->getValue(),
            ),
        );
        foreach ($listed->getValue() as $connection) {
            self::assertEquals(TagSyncSettings::defaults($connection->connectionId), $connection->settings);
        }
    }

    public function testNoTypesListsNothing(): void
    {
        $listed = $this->repository->listConnections([]);
        self::assertTrue($listed->isSuccess());
        self::assertSame([], $listed->getValue());
    }

    public function testFindAnswersNullForAConnectionTheSyncDoesNotServe(): void
    {
        foreach ([5, 6, 7, 99] as $connectionId) {
            $found = $this->repository->findConnection($connectionId, self::TYPES);
            self::assertTrue($found->isSuccess());
            self::assertNull($found->getValue(), 'Connection ' . $connectionId);
        }
    }

    public function testFindIncludesADisabledConnectionOnlyWhenAsked(): void
    {
        $default = $this->repository->findConnection(6, self::TYPES);
        self::assertTrue($default->isSuccess());
        self::assertNull($default->getValue());

        $disabled = $this->repository->findConnection(6, self::TYPES, includeDisabled: true);
        self::assertTrue($disabled->isSuccess());
        self::assertSame('Sonarr Old', $disabled->getValue()?->name);

        foreach ([5, 7] as $connectionId) {
            $found = $this->repository->findConnection($connectionId, self::TYPES, includeDisabled: true);
            self::assertTrue($found->isSuccess());
            self::assertNull($found->getValue(), 'Connection ' . $connectionId);
        }
    }

    public function testSaveWritesEveryColumnAndReadsBack(): void
    {
        $saved = $this->repository->save($this->changed(2, TagSyncMode::Automatic));
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $settings = $this->settingsOf(2);
        self::assertTrue($settings->saved);
        self::assertSame(TagSyncMode::Automatic, $settings->mode);
        self::assertSame(TagSyncDirection::Both, $settings->direction);
        self::assertSame(TagSyncSchedule::Own, $settings->schedule);
        // The interval is the schedule row's, which the settings service reads.
        self::assertSame(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES, $settings->intervalMinutes);
        self::assertSame(TagSyncScope::Except, $settings->scope);
        self::assertSame(
            [['field' => 'name', 'operator' => 'starts_with', 'value' => '-'], ['field' => 'titles', 'operator' => 'less_than', 'value' => 2]],
            $settings->filters->toArray(),
        );
        self::assertTrue($settings->cleanSeparators);
        self::assertTrue($settings->smartCase);
        self::assertFalse($settings->keepShortUpper);
        self::assertTrue($settings->randomColors);
        self::assertTrue($settings->randomIcons);
        self::assertFalse($settings->linkSameNames);
        self::assertSame(TagRemoteDeleteAction::Keep, $settings->remoteDelete);
    }

    public function testASecondSaveKeepsCreatedAtAndTheLastRun(): void
    {
        self::assertTrue($this->repository->save($this->changed(2, TagSyncMode::Review))->isSuccess());
        self::assertTrue($this->db->exec(
            "UPDATE tag_sync_connections
                SET created_at = '2026-01-01 00:00:00', last_run_at = '2026-09-27 04:00:00', last_error = 'Timed out.'
              WHERE connection_id = 2",
        ));

        self::assertTrue($this->repository->save($this->changed(2, TagSyncMode::Automatic))->isSuccess());

        $row = $this->db->querySingle('SELECT created_at, last_run_at, last_error, sync_kind FROM tag_sync_connections WHERE connection_id = 2', true);
        self::assertIsArray($row);
        self::assertSame('2026-01-01 00:00:00', $row['created_at']);
        self::assertSame('2026-09-27 04:00:00', $row['last_run_at']);
        self::assertSame('Timed out.', $row['last_error']);
        self::assertSame('automatic', $row['sync_kind']);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
        self::assertSame('Timed out.', $this->settingsOf(2)->lastError);
    }

    public function testARunOnAConnectionWithNoSettingsSavesTheDefaultsWithTheRun(): void
    {
        $recorded = $this->repository->recordRun(4, 'Sonarr did not answer.');

        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
        $settings = $this->settingsOf(4);
        self::assertTrue($settings->saved);
        self::assertTrue($settings->sameSettingsAs(TagSyncSettings::defaults(4)));
        self::assertSame('Sonarr did not answer.', $settings->lastError);
        self::assertNotNull($settings->lastRunAt);
    }

    public function testARunKeepsTheSavedSettingsAndClearsTheLastError(): void
    {
        self::assertTrue($this->repository->save($this->changed(2, TagSyncMode::Automatic))->isSuccess());
        self::assertTrue($this->repository->recordRun(2, 'Timed out.')->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tag_sync_connections SET updated_at = '2026-01-01 00:00:00' WHERE connection_id = 2"));

        self::assertTrue($this->repository->recordRun(2, null)->isSuccess());

        $settings = $this->settingsOf(2);
        self::assertSame(TagSyncMode::Automatic, $settings->mode);
        self::assertSame(TagSyncScope::Except, $settings->scope);
        self::assertNull($settings->lastError);
        self::assertSame('2026-01-01 00:00:00', $this->db->querySingle('SELECT updated_at FROM tag_sync_connections WHERE connection_id = 2'));
    }

    public function testTwoConnectionsOfOneTypeKeepTheirOwnSettings(): void
    {
        self::assertTrue($this->repository->save($this->changed(2, TagSyncMode::Automatic))->isSuccess());

        self::assertSame(TagSyncMode::Automatic, $this->settingsOf(2)->mode);
        self::assertEquals(TagSyncSettings::defaults(4), $this->settingsOf(4));
    }

    public function testAStoredFilterThatNoLongerValidatesFailsNamingTheConnection(): void
    {
        self::assertTrue($this->repository->save($this->changed(3, TagSyncMode::Review))->isSuccess());
        self::assertTrue($this->db->exec(
            "UPDATE tag_sync_connections SET filters_json = '[{\"field\":\"name\",\"operator\":\"matches\",\"value\":\"(\"}]'
              WHERE connection_id = 3",
        ));

        $found = $this->repository->findConnection(3, self::TYPES);
        self::assertTrue($found->isFailure());
        self::assertStringContainsString('connection 3', $found->getMessage());
        self::assertStringContainsString('Filter 1', $found->getMessage());
    }

    /** Refused settings and run writes return database failures without storing a row. */
    public function testWriteFailuresKeepTheirFailureOutcome(): void
    {
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_settings BEFORE INSERT ON tag_sync_connections
            BEGIN SELECT RAISE(ABORT, 'settings refused'); END"));
        $saved = $this->repository->save($this->changed(2, TagSyncMode::Automatic));
        $recorded = $this->repository->recordRun(4, null);
        self::assertTrue($saved->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $saved->getSubtype());
        self::assertTrue($recorded->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $recorded->getSubtype());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    private function settingsOf(int $connectionId): TagSyncSettings
    {
        $found = $this->repository->findConnection($connectionId, self::TYPES);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $connection = $found->getValue();
        self::assertNotNull($connection);

        return $connection->settings;
    }

    private function changed(int $connectionId, TagSyncMode $mode): TagSyncSettings
    {
        $filters = TagFilterSet::fromArray([
            ['field' => 'name', 'operator' => 'starts_with', 'value' => '-'],
            ['field' => 'titles', 'operator' => 'less_than', 'value' => '2'],
        ]);
        self::assertTrue($filters->isSuccess());

        return TagSyncSettings::defaults($connectionId)->withSettings(
            mode: $mode,
            direction: TagSyncDirection::Both,
            schedule: TagSyncSchedule::Own,
            intervalMinutes: 45,
            scope: TagSyncScope::Except,
            filters: $filters->getValue(),
            cleanSeparators: true,
            smartCase: true,
            keepShortUpper: false,
            randomColors: true,
            randomIcons: true,
            linkSameNames: false,
            remoteDelete: TagRemoteDeleteAction::Keep,
        );
    }
}
