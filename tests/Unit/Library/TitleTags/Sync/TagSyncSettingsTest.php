<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Sync\TagFilterSet;
use App\Library\TitleTags\Sync\TagRemoteDeleteAction;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncScope;
use App\Library\TitleTags\Sync\TagSyncSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The settings model reads its defaults from the registry and its values from one row. */
final class TagSyncSettingsTest extends TestCase
{
    public function testDefaultsAreOffPullWithTheAppAndEveryCleanupOptionOff(): void
    {
        $settings = TagSyncSettings::defaults(7);

        self::assertSame(7, $settings->connectionId);
        self::assertSame(TagSyncMode::Off, $settings->mode);
        self::assertSame(TagSyncDirection::Pull, $settings->direction);
        self::assertSame(TagSyncSchedule::WithApp, $settings->schedule);
        self::assertSame(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES, $settings->intervalMinutes);
        self::assertSame(360, $settings->intervalMinutes);
        self::assertSame(TagSyncScope::All, $settings->scope);
        self::assertSame([], $settings->filters->filters());
        self::assertFalse($settings->cleanSeparators);
        self::assertFalse($settings->smartCase);
        self::assertTrue($settings->keepShortUpper);
        self::assertFalse($settings->randomColors);
        self::assertFalse($settings->randomIcons);
        self::assertTrue($settings->linkSameNames);
        self::assertSame(TagRemoteDeleteAction::Archive, $settings->remoteDelete);
        self::assertNull($settings->lastRunAt);
        self::assertNull($settings->lastError);
        self::assertFalse($settings->saved);
    }

    public function testFromRowDecodesEveryColumn(): void
    {
        $filters = TagFilterSet::fromArray([['field' => 'name', 'operator' => 'starts_with', 'value' => '-']]);
        self::assertTrue($filters->isSuccess());

        $settings = TagSyncSettings::fromRow([
            'connection_id' => 3,
            'sync_kind' => 'automatic',
            'direction_kind' => 'both',
            'schedule_kind' => 'own',
            'scope_kind' => 'except',
            'filters_json' => 'ignored, the caller parses it',
            'clean_separators' => 1,
            'smart_case' => 1,
            'keep_short_upper' => 0,
            'random_colors' => 1,
            'random_icons' => 1,
            'link_same_names' => 0,
            'remote_delete_kind' => 'delete',
            'last_run_at' => '2026-09-27 10:00:00',
            'last_error' => 'Sonarr did not answer.',
        ], $filters->getValue());

        self::assertSame(3, $settings->connectionId);
        self::assertSame(TagSyncMode::Automatic, $settings->mode);
        self::assertSame(TagSyncDirection::Both, $settings->direction);
        self::assertSame(TagSyncSchedule::Own, $settings->schedule);
        // The interval lives on the schedule row, which the settings service reads.
        self::assertSame(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES, $settings->intervalMinutes);
        self::assertSame(TagSyncScope::Except, $settings->scope);
        self::assertSame($filters->getValue(), $settings->filters);
        self::assertTrue($settings->cleanSeparators);
        self::assertTrue($settings->smartCase);
        self::assertFalse($settings->keepShortUpper);
        self::assertTrue($settings->randomColors);
        self::assertTrue($settings->randomIcons);
        self::assertFalse($settings->linkSameNames);
        self::assertSame(TagRemoteDeleteAction::Delete, $settings->remoteDelete);
        self::assertSame('2026-09-27 10:00:00', $settings->lastRunAt);
        self::assertSame('Sonarr did not answer.', $settings->lastError);
        self::assertTrue($settings->saved);
    }

    public function testWithSettingsKeepsTheConnectionAndItsLastRun(): void
    {
        $row = TagSyncSettings::fromRow([
            'connection_id' => 4,
            'sync_kind' => 'off',
            'direction_kind' => 'pull',
            'schedule_kind' => 'with_app',
            'scope_kind' => 'all',
            'clean_separators' => 0,
            'smart_case' => 0,
            'keep_short_upper' => 1,
            'random_colors' => 0,
            'random_icons' => 0,
            'link_same_names' => 1,
            'remote_delete_kind' => 'archive',
            'last_run_at' => '2026-09-26 04:00:00',
            'last_error' => null,
        ], TagFilterSet::empty());

        $changed = $row->withSettings(
            mode: TagSyncMode::Review,
            direction: TagSyncDirection::Both,
            schedule: TagSyncSchedule::Own,
            intervalMinutes: 60,
            scope: TagSyncScope::Only,
            filters: TagFilterSet::empty(),
            cleanSeparators: true,
            smartCase: true,
            keepShortUpper: false,
            randomColors: true,
            randomIcons: true,
            linkSameNames: false,
            remoteDelete: TagRemoteDeleteAction::Keep,
        );

        self::assertSame(4, $changed->connectionId);
        self::assertSame('2026-09-26 04:00:00', $changed->lastRunAt);
        self::assertTrue($changed->saved);
        self::assertSame(TagSyncMode::Review, $changed->mode);
        self::assertSame(60, $changed->intervalMinutes);
        self::assertSame(TagRemoteDeleteAction::Keep, $changed->remoteDelete);
        self::assertSame(TagSyncMode::Off, $row->mode);
    }

    public function testWithIntervalMinutesChangesOnlyTheInterval(): void
    {
        $defaults = TagSyncSettings::defaults(5);

        $changed = $defaults->withIntervalMinutes(45);

        self::assertSame(45, $changed->intervalMinutes);
        self::assertSame(5, $changed->connectionId);
        self::assertFalse($changed->sameSettingsAs($defaults));
        self::assertTrue($changed->withIntervalMinutes($defaults->intervalMinutes)->sameSettingsAs($defaults));
    }

    public function testSameSettingsIgnoresTheConnectionAndTheLastRun(): void
    {
        $saved = TagSyncSettings::fromRow([
            'connection_id' => 9,
            'sync_kind' => 'off',
            'direction_kind' => 'pull',
            'schedule_kind' => 'with_app',
            'scope_kind' => 'all',
            'clean_separators' => 0,
            'smart_case' => 0,
            'keep_short_upper' => 1,
            'random_colors' => 0,
            'random_icons' => 0,
            'link_same_names' => 1,
            'remote_delete_kind' => 'archive',
            'last_run_at' => '2026-09-26 04:00:00',
            'last_error' => 'Sonarr did not answer.',
        ], TagFilterSet::empty());

        self::assertTrue($saved->sameSettingsAs(TagSyncSettings::defaults(3)));
        self::assertFalse($saved->withSettings(
            mode: TagSyncMode::Review,
            direction: $saved->direction,
            schedule: $saved->schedule,
            intervalMinutes: $saved->intervalMinutes,
            scope: $saved->scope,
            filters: $saved->filters,
            cleanSeparators: $saved->cleanSeparators,
            smartCase: $saved->smartCase,
            keepShortUpper: $saved->keepShortUpper,
            randomColors: $saved->randomColors,
            randomIcons: $saved->randomIcons,
            linkSameNames: $saved->linkSameNames,
            remoteDelete: $saved->remoteDelete,
        )->sameSettingsAs(TagSyncSettings::defaults(3)));
    }

    /**
     * Each enum lists exactly the values its column's CHECK constraint allows, so a case
     * the database refuses cannot exist and a stored value always decodes.
     *
     * @param class-string<\BackedEnum> $enum
     */
    #[DataProvider('enumColumns')]
    public function testEnumCasesMatchTheColumnCheckConstraint(string $column, string $enum): void
    {
        $values = array_map(static fn(\BackedEnum $case): string|int => $case->value, $enum::cases());

        self::assertSame(self::checkValues($column), $values);
    }

    /** @return iterable<string, array{string, class-string<\BackedEnum>}> */
    public static function enumColumns(): iterable
    {
        yield 'mode' => ['sync_kind', TagSyncMode::class];
        yield 'direction' => ['direction_kind', TagSyncDirection::class];
        yield 'schedule' => ['schedule_kind', TagSyncSchedule::class];
        yield 'scope' => ['scope_kind', TagSyncScope::class];
        yield 'remote delete' => ['remote_delete_kind', TagRemoteDeleteAction::class];
    }

    /** @return list<string> */
    private static function checkValues(string $column): array
    {
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'tag_sync_connections'");
        self::assertIsString($sql);
        $matched = preg_match('/' . preg_quote($column, '/') . ' IN \(([^)]*)\)/', $sql, $match);
        self::assertSame(1, $matched, $column . ' has a CHECK constraint.');
        preg_match_all("/'([^']*)'/", $match[1], $values);

        return $values[1];
    }
}
