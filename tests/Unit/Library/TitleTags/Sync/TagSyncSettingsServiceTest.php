<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\TitleTags\Sync\TagRemoteDeleteAction;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncScope;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSettingsRefusal;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\Tasks\TaskKeys;

/** Each connection's tag sync settings read with defaults and save only when valid. */
final class TagSyncSettingsServiceTest extends TestCase
{
    private const int MINIMUM_INTERVAL = 15;

    private SqliteConnection $db;
    private TagSyncSettingsService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([
            ['schedules.minimum_interval_minutes', self::MINIMUM_INTERVAL],
        ]);
        $this->service = new TagSyncSettingsService(
            new TagSyncSettingsRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            $config,
            new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, new SqliteRunnerFactory(), $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in()),
            new \App\Library\TitleTags\TitleTagIntegrationService(
                $mainDatabase,
                $logger,
                new SqliteRunnerFactory(),
                new \App\Library\Files\MediaWriteTransaction($mainDatabase, $logger, new SqliteRunnerFactory()),
                new \App\Library\TitleTags\State\TitleTagSends($mainDatabase, $logger, new SqliteRunnerFactory()),
                RemoteTagPushFixture::registry(),
            ),
        );

        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type) VALUES
                (1, 'sonarr-main', 'Sonarr Main', 'sonarr'),
                (2, 'sonarr-anime', 'Sonarr Anime', 'sonarr'),
                (3, 'radarr-main', 'Radarr Main', 'radarr'),
                (4, 'lidarr', 'Lidarr', 'lidarr'),
                (5, 'plex-main', 'Plex Main', 'plex'),
                (6, 'plex-music', 'Plex Music', 'plex'),
                (7, 'tdarr', 'Tdarr', 'tdarr'),
                (8, 'jellyfin', 'Jellyfin', 'jellyfin')",
        ));
    }

    public function testACandidateIsValidatedAsASaveAndWrittenNowhere(): void
    {
        $candidate = $this->service->candidate(3, ['mode' => 'automatic', 'smart_case' => true]);

        self::assertTrue($candidate->isSuccess(), $candidate->getMessage());
        self::assertSame(TagSyncMode::Automatic, $candidate->getValue()->mode);
        self::assertTrue($candidate->getValue()->smartCase);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
        $missingFilters = $this->service->candidate(3, ['scope' => 'only']);
        self::assertTrue($missingFilters->isFailure(), 'Only matching needs a filter');
        self::assertSame(TagSyncSettingsRefusal::MissingFilters, $missingFilters->getFailureReason());
        self::assertTrue($this->service->candidate(7, ['mode' => 'review'])->isFailure(), 'Tdarr is no tag connection');
    }

    public function testSpecificAppearancePersistsAndOtherSourcesClearIt(): void
    {
        $saved = $this->service->save(1, [
            'color_source' => 'custom', 'color' => '#12ab34',
            'icon_source' => 'custom', 'icon' => 'fa-star',
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $settings = $this->service->connection(1)->getValue()->settings;
        self::assertSame('#12ab34', $settings->color);
        self::assertSame('fa-star', $settings->icon);
        self::assertSame('#12ab34', $settings->withIntervalMinutes(180)->color);
        self::assertFalse($settings->sameSettingsAs(TagSyncSettings::defaults(1)));
        $partial = $this->service->save(1, ['smart_case' => true]);
        self::assertTrue($partial->isSuccess(), $partial->getMessage());
        self::assertSame('#12ab34', $partial->getValue()->color);
        $other = $this->service->save(1, [
            'color_source' => 'random', 'color' => '#12ab34',
            'icon_source' => 'group', 'icon' => 'fa-star',
        ]);
        self::assertTrue($other->isSuccess(), $other->getMessage());
        self::assertNull($other->getValue()->color);
        self::assertNull($other->getValue()->icon);
        self::assertTrue($other->getValue()->randomColors);
        self::assertTrue($other->getValue()->groupIcons);
    }

    public function testSpecificAppearanceRejectsEmptyInvalidAndConflictingValues(): void
    {
        foreach ([
            ['color_source' => 'custom'],
            ['icon_source' => 'custom', 'icon' => ''],
            ['color_source' => 'custom', 'color' => 'invalid'],
            ['icon_source' => 'custom', 'icon' => '<i>'],
            ['random_colors' => true, 'color' => 'style-red'],
            ['group_icons' => true, 'icon' => 'fa-star'],
        ] as $input) {
            self::assertTrue($this->service->save(1, $input)->isFailure());
        }
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    public function testGroupAppearanceSourcesReplaceRandomSourcesIndependently(): void
    {
        $random = $this->service->save(1, ['color_source' => 'random', 'icon_source' => 'random']);
        self::assertTrue($random->isSuccess(), $random->getMessage());

        $group = $this->service->save(1, ['color_source' => 'group']);
        self::assertTrue($group->isSuccess(), $group->getMessage());
        self::assertTrue($group->getValue()->groupColors);
        self::assertFalse($group->getValue()->randomColors);
        self::assertTrue($group->getValue()->randomIcons);

        $none = $this->service->save(1, ['icon_source' => 'none']);
        self::assertTrue($none->isSuccess(), $none->getMessage());
        self::assertFalse($none->getValue()->groupIcons);
        self::assertFalse($none->getValue()->randomIcons);
        self::assertTrue($this->service->candidate(1, ['icon_source' => 'unknown'])->isFailure());
    }

    public function testConnectionNamesTheConnectionAndItsType(): void
    {
        $connection = $this->service->connection(5);

        self::assertTrue($connection->isSuccess(), $connection->getMessage());
        self::assertSame('Plex Main', $connection->getValue()->name);
        self::assertSame('plex', $connection->getValue()->type);
        self::assertTrue($this->service->connection(8)->isFailure());
    }

    public function testAConnectionWithNoRowReadsAsOffWithEveryCleanupOptionOff(): void
    {
        $read = $this->service->settingsFor(3);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $settings = $read->getValue();

        self::assertFalse($settings->saved);
        self::assertSame(TagSyncMode::Off, $settings->mode);
        self::assertFalse($settings->cleanSeparators);
        self::assertFalse($settings->smartCase);
        self::assertFalse($settings->randomColors);
        self::assertFalse($settings->randomIcons);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    public function testConnectionsListEveryInstanceOfTheFourAppsWithItsMode(): void
    {
        self::assertTrue($this->service->save(6, ['mode' => 'review'])->isSuccess());

        $listed = $this->service->connections();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        self::assertSame(
            [
                [3, 'radarr', 'off'], [2, 'sonarr', 'off'], [1, 'sonarr', 'off'], [4, 'lidarr', 'off'],
                [5, 'plex', 'off'], [6, 'plex', 'review'],
            ],
            array_map(
                static fn(TagSyncConnection $connection): array => [
                    $connection->connectionId, $connection->type, $connection->settings->mode->value,
                ],
                $listed->getValue(),
            ),
        );
    }

    public function testSaveAppliesEveryKeyAndReturnsTheSavedSettings(): void
    {
        $saved = $this->service->save(3, [
            'mode' => 'automatic',
            'direction' => 'both',
            'schedule' => 'own',
            'interval_minutes' => '360',
            'scope' => 'except',
            'filters' => [
                ['field' => 'name', 'operator' => 'starts_with', 'value' => '-'],
                ['field' => 'titles', 'operator' => 'less_than', 'value' => '1'],
            ],
            'clean_separators' => '1',
            'smart_case' => 'on',
            'keep_short_upper' => '0',
            'random_colors' => true,
            'random_icons' => 1,
            'link_same_names' => 'off',
            'remote_delete' => 'keep',
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $settings = $saved->getValue();

        self::assertTrue($settings->saved);
        self::assertSame(TagSyncMode::Automatic, $settings->mode);
        self::assertSame(TagSyncDirection::Both, $settings->direction);
        self::assertSame(TagSyncSchedule::Own, $settings->schedule);
        self::assertSame(360, $settings->intervalMinutes);
        self::assertSame(TagSyncScope::Except, $settings->scope);
        self::assertCount(2, $settings->filters->filters());
        self::assertTrue($settings->cleanSeparators);
        self::assertTrue($settings->smartCase);
        self::assertFalse($settings->keepShortUpper);
        self::assertTrue($settings->randomColors);
        self::assertTrue($settings->randomIcons);
        self::assertFalse($settings->linkSameNames);
        self::assertSame(TagRemoteDeleteAction::Keep, $settings->remoteDelete);
        self::assertEquals($settings, $this->settingsOf(3));
    }

    public function testAKeyLeftOutKeepsItsCurrentValue(): void
    {
        self::assertTrue($this->service->save(1, ['smart_case' => true, 'scope' => 'except', 'filters' => [
            ['field' => 'name', 'operator' => 'is', 'value' => 'nf'],
        ]])->isSuccess());

        $saved = $this->service->save(1, ['mode' => 'review']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        self::assertSame(TagSyncMode::Review, $saved->getValue()->mode);
        self::assertTrue($saved->getValue()->smartCase);
        self::assertSame(TagSyncScope::Except, $saved->getValue()->scope);
        self::assertSame([['field' => 'name', 'operator' => 'is', 'value' => 'nf']], $saved->getValue()->filters->toArray());
    }

    public function testAnInvalidFilterIsRefusedNamingItAndNothingIsWritten(): void
    {
        $saved = $this->service->save(1, ['mode' => 'automatic', 'scope' => 'except', 'filters' => [
            ['field' => 'name', 'operator' => 'contains', 'value' => 'dl'],
            ['field' => 'name', 'operator' => 'matches', 'value' => '(unclosed'],
        ]]);

        self::assertTrue($saved->isFailure());
        self::assertSame('Filter 2 has an invalid regular expression.', $saved->getMessage());
        self::assertSame(LogLevel::Notice, $saved->getLogLevel());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('refusedInput')]
    public function testInvalidInputIsRefusedWithItsMessage(array $input, string $message): void
    {
        $saved = $this->service->save(1, $input);

        self::assertTrue($saved->isFailure());
        self::assertSame($message, $saved->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedInput(): iterable
    {
        yield 'unknown key' => [['mode' => 'review', 'titlecase' => '1'], 'Unknown tag sync setting: titlecase.'];
        yield 'mode' => [['mode' => 'on'], NameMark::fromStars('Choose *Off*, *Review*, or *Automatic* for the mode.')];
        yield 'direction' => [['direction' => 'push'], NameMark::fromStars('Choose Pull or *Both Ways* for the direction.')];
        yield 'schedule' => [['schedule' => 'daily'], 'Choose the sync of the connection or Own Schedule for the schedule.'];
        yield 'interval zero' => [['interval_minutes' => 0], 'The interval must be a whole number of minutes above 0.'];
        yield 'interval text' => [['interval_minutes' => '6h'], 'The interval must be a whole number of minutes above 0.'];
        yield 'interval fraction' => [['interval_minutes' => 1.5], 'The interval must be a whole number of minutes above 0.'];
        yield 'scope' => [['scope' => 'none'], NameMark::fromStars('Choose *All*, All Except, or Only Matching for the tags.')];
        yield 'filters not a list' => [['filters' => 'starts with -'], 'Filters must be a list.'];
        yield 'filter field' => [
            ['filters' => [['field' => 'group', 'operator' => 'is', 'value' => 'x']]],
            'Filter 1 has an unsupported field or operator.',
        ];
        yield 'switch' => [['random_icons' => 'maybe'], 'Random icons must be on or off.'];
        yield 'switch array' => [['smart_case' => []], 'Smart Case must be on or off.'];
        yield 'remote delete' => [['remote_delete' => 'purge'], NameMark::fromStars('Choose *Archive*, *Keep*, or *Delete* for a tag deleted in the linked connection.')];
        yield 'only with no filters' => [['scope' => 'only'], 'Only Matching needs at least one filter.'];
        yield 'own schedule below the minimum' => [
            ['schedule' => 'own', 'interval_minutes' => 10],
            'A schedule runs no more often than every 15 minutes. Raise the interval, or lower the minimum interval on ' . NameMark::of(SettingsPath::SystemSchedules->value) . '.',
        ];
    }

    public function testAnIntervalBelowTheMinimumIsAcceptedWhileTheSyncRunsWithTheApp(): void
    {
        $saved = $this->service->save(1, ['schedule' => 'with_app', 'interval_minutes' => 5]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        // With the app there is no schedule row to hold an interval.
        self::assertSame(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES, $saved->getValue()->intervalMinutes);
        self::assertSame([], $this->scheduleRows());
    }

    public function testAnOwnScheduleIsARowOnTheSchedulesPage(): void
    {
        $saved = $this->service->save(3, ['mode' => 'automatic', 'schedule' => 'own', 'interval_minutes' => 360]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(
            [['title-tag-sync:3', 'Sync Title Tags: Radarr Main', 'system', TaskKeys::of(SyncTitleTagsSystemTask::class), '{"connection_ids":[3]}', 6, 'hours', 1]],
            $this->scheduleRows(),
        );
        self::assertSame(360, $saved->getValue()->intervalMinutes);
    }

    public function testTwoInstancesOfOneAppHaveASchedulesEach(): void
    {
        self::assertTrue($this->service->save(1, ['schedule' => 'own', 'interval_minutes' => 60])->isSuccess());
        self::assertTrue($this->service->save(2, ['schedule' => 'own', 'interval_minutes' => 1440])->isSuccess());

        self::assertSame(
            [['title-tag-sync:1', 1, 'hours'], ['title-tag-sync:2', 1, 'days']],
            array_map(static fn(array $row): array => [$row[0], $row[5], $row[6]], $this->scheduleRows()),
        );
        $listed = $this->service->connections();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $intervals = [];
        foreach ($listed->getValue() as $connection) {
            $intervals[$connection->connectionId] = $connection->settings->intervalMinutes;
        }
        self::assertSame(60, $intervals[1]);
        self::assertSame(1440, $intervals[2]);
    }

    public function testGoingBackToTheAppsSyncDeletesTheRow(): void
    {
        self::assertTrue($this->service->save(3, ['schedule' => 'own', 'interval_minutes' => 120])->isSuccess());

        $saved = $this->service->save(3, ['schedule' => 'with_app']);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([], $this->scheduleRows());
    }

    public function testAnIntervalSetOnTheSchedulesPageIsTheOneTheSettingsRead(): void
    {
        self::assertTrue($this->service->save(3, ['schedule' => 'own', 'interval_minutes' => 360])->isSuccess());
        self::assertTrue($this->db->exec(
            "UPDATE schedules SET interval_value = 2, interval_unit = 'days', anchor_time = '03:30'
              WHERE system_key = 'title-tag-sync:3'",
        ));

        $read = $this->service->settingsFor(3);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(2880, $read->getValue()->intervalMinutes);

        // A save that leaves the interval as it reads keeps the anchor the Schedules page set.
        self::assertTrue($this->service->save(3, ['mode' => 'review'])->isSuccess());
        self::assertSame('03:30', $this->db->querySingle("SELECT anchor_time FROM schedules WHERE system_key = 'title-tag-sync:3'"));

        self::assertTrue($this->service->save(3, ['interval_minutes' => 90])->isSuccess());
        self::assertSame(
            [90, 'minutes'],
            array_values((array) $this->db->querySingle("SELECT interval_value, interval_unit FROM schedules WHERE system_key = 'title-tag-sync:3'", true)),
        );
    }

    /** Saved form values trim whitespace and accept the minimum own schedule interval. */
    public function testTrimmedFormValuesAcceptTheMinimumInterval(): void
    {
        $saved = $this->service->save(1, ['mode' => ' review ', 'schedule' => ' own ', 'interval_minutes' => ' 15 ']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(TagSyncMode::Review, $saved->getValue()->mode);
        self::assertSame(15, $saved->getValue()->intervalMinutes);
        $candidate = $this->service->candidate(2, ['interval_minutes' => 1]);
        self::assertTrue($candidate->isSuccess(), $candidate->getMessage());
        self::assertSame(1, $candidate->getValue()->intervalMinutes);
        self::assertTrue($this->service->candidate(2, ['interval_minutes' => true])->isFailure());
    }

    /** Each appearance source has its own mutual exclusion check. */
    public function testConflictingAppearanceSwitchesAreRefusedIndependently(): void
    {
        foreach ([['random_colors' => true, 'group_colors' => true], ['random_icons' => true, 'group_icons' => true]] as $input) {
            $refused = $this->service->candidate(1, $input);
            self::assertTrue($refused->isFailure());
            self::assertSame(NameMark::fromStars('Choose either *Random* or *Follow Group* for each appearance setting.'), $refused->getMessage());
        }
    }

    /** @return list<list<scalar|null>> */
    private function scheduleRows(): array
    {
        $result = $this->db->query(
            "SELECT system_key, schedule_name, kind, task_key, options_json, interval_value, interval_unit, enabled
               FROM schedules WHERE system_key LIKE 'title-tag-sync:%' ORDER BY system_key",
        );
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            /** @var list<scalar|null> $row */
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }

    public function testAConnectionTheSyncDoesNotServeIsRefused(): void
    {
        foreach ([7, 8, 99] as $connectionId) {
            $saved = $this->service->save($connectionId, ['mode' => 'automatic']);
            self::assertTrue($saved->isFailure());
            self::assertSame(
                'Connection ' . $connectionId . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.',
                $saved->getMessage(),
            );
            self::assertTrue($this->service->settingsFor($connectionId)->isFailure());
        }
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    public function testAnImportSavesTheSettingsOfADisabledConnection(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled) VALUES (9, 'sonarr-new', 'Sonarr New', 'sonarr', 0)",
        ));
        self::assertTrue($this->service->save(9, ['mode' => 'automatic'])->isFailure());

        $refused = $this->service->saveImported(9, ['mode' => 'sometimes']);
        self::assertTrue($refused->isFailure());
        self::assertSame(NameMark::fromStars('Choose *Off*, *Review*, or *Automatic* for the mode.'), $refused->getMessage());

        $saved = $this->service->saveImported(9, ['mode' => 'automatic', 'smart_case' => 1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(TagSyncMode::Automatic, $saved->getValue()->mode);
        self::assertTrue($saved->getValue()->smartCase);
        self::assertTrue($saved->getValue()->saved);
        self::assertTrue($this->service->saveImported(7, ['mode' => 'automatic'])->isFailure(), 'Tdarr syncs no tags');
    }

    public function testTwoSonarrConnectionsKeepTheirOwnSettings(): void
    {
        self::assertTrue($this->service->save(1, ['mode' => 'automatic', 'scope' => 'only', 'filters' => [
            ['field' => 'name', 'operator' => 'ends_with', 'value' => '-anime'],
        ]])->isSuccess());
        self::assertTrue($this->service->save(2, ['mode' => 'review', 'random_colors' => '1'])->isSuccess());

        $main = $this->settingsOf(1);
        $anime = $this->settingsOf(2);
        self::assertSame(TagSyncMode::Automatic, $main->mode);
        self::assertSame(TagSyncScope::Only, $main->scope);
        self::assertFalse($main->randomColors);
        self::assertSame(TagSyncMode::Review, $anime->mode);
        self::assertSame(TagSyncScope::All, $anime->scope);
        self::assertSame([], $anime->filters->toArray());
        self::assertTrue($anime->randomColors);
    }

    private function settingsOf(int $connectionId): TagSyncSettings
    {
        $read = $this->service->settingsFor($connectionId);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }
}
