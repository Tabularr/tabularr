<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\SettingsBundleService;
use App\Config\SettingsRegistry;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bundle's four pure surfaces: the group vocabulary, the portability rule, the
 * one-line summary and the post-import report.
 *
 * These are all static and all read by more than one caller. The export picker, the import
 * picker, the report modal and the JSON API each depend on one of them. And they were the
 * part of {@see SettingsBundleService} a mutation baseline found unheld: the sentence
 * builder's every count, plural and separator survived, as did every `?? 0` in the report
 * and every prefix in the portability rule.
 *
 * The sentences matter because they are the only account a user gets of what an import did.
 * "Imported 1 settings, 2 library" is not a cosmetic defect in a screen whose whole purpose
 * is to say what landed.
 */
final class SettingsBundleServiceVocabularyTest extends TestCase
{
    // describeSummary. The headline sentence


    /**
     * Each noun is pluralized on its own count, and the irregular one is spelled out
     * rather than suffixed: "2 librarys" is what a bare `. 's'` produces here.
     *
     * @param array<string, mixed> $summary
     */
    #[DataProvider('summariesAndTheirSentences')]
    public function testTheHeadlineNamesEveryGroupThatLandedSomething(array $summary, string $expected): void
    {
        self::assertSame($expected, SettingsBundleService::describeSummary($summary));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function summariesAndTheirSentences(): array
    {
        return [
            'nothing landed'            => [[], 'Nothing was imported, because the file carries nothing Tabularr reads.'],
            'every row held back'       => [
                ['triggers' => 0, 'skipped' => ['Trigger "Sonarr" was skipped. Its preset does not exist here.']],
                'Nothing was imported. Import Notes says why.',
            ],
            'every count zero'          => [
                ['settings' => 0, 'task_presets' => 0, 'schedules' => 0, 'ui_presets' => 0, 'tags' => ''],
                'Nothing was imported, because the file carries nothing Tabularr reads.',
            ],
            'one of each, singular'     => [
                ['settings' => 1, 'task_presets' => 1, 'schedules' => 1, 'ui_presets' => 1],
                'Imported 1 setting, 1 task preset, 1 schedule, 1 saved preset.',
            ],
            'two of each, plural'       => [
                ['settings' => 2, 'task_presets' => 2, 'schedules' => 2, 'ui_presets' => 2],
                'Imported 2 settings, 2 task presets, 2 schedules, 2 saved presets.',
            ],
            'a zero group is left out'  => [
                ['settings' => 3, 'task_presets' => 0, 'schedules' => 1, 'ui_presets' => 0],
                'Imported 3 settings, 1 schedule.',
            ],
            'a negative count is not a landing' => [
                ['settings' => -1, 'task_presets' => 0, 'schedules' => 0, 'ui_presets' => 0],
                'Nothing was imported, because the file carries nothing Tabularr reads.',
            ],
            'tags are named, not counted' => [
                ['settings' => 0, 'tags' => 'Imported 3 tag(s).'],
                'Imported title tags.',
            ],
            'one library reads singular' => [
                ['config' => ['libraries' => 1, 'connections' => 1]],
                'Imported 1 library, 1 connection.',
            ],
            'many libraries are libraries, not librarys' => [
                ['config' => ['libraries' => 4, 'connections' => 2]],
                'Imported 4 libraries, 2 connections.',
            ],
            'app config is named, not counted' => [
                ['config' => ['global' => 7]],
                'Imported Tabularr preferences.',
            ],
            'app config at zero is silent' => [
                ['config' => ['libraries' => 1, 'global' => 0]],
                'Imported 1 library.',
            ],
            'the full sentence, in order' => [
                [
                    'settings' => 65, 'task_presets' => 3, 'schedules' => 2, 'triggers' => 1, 'ui_presets' => 9,
                    'tags' => 'Imported 3 tag(s).',
                    'config' => ['libraries' => 4, 'connections' => 2, 'global' => 7],
                ],
                'Imported 65 settings, 3 task presets, 2 schedules, 1 trigger, 9 saved presets, title tags, '
                . '4 libraries, 2 connections, Tabularr preferences.',
            ],
        ];
    }

    /**
     * The same array reaches here from the JSON API, where every value is whatever the
     * client sent. A count that is not an integer must read as none rather than fatal.
     */
    public function testANonNumericCountIsReadAsNoneRatherThanFataling(): void
    {
        self::assertSame(
            'Nothing was imported, because the file carries nothing Tabularr reads.',
            SettingsBundleService::describeSummary(['settings' => 'lots', 'config' => 'not an array']),
        );
    }


    // outcomeOf. The report the modal renders


    /**
     * Each row reads its OWN key. Every count below is a different number, so a report that
     * reads the wrong key cannot coincide with the right answer. Which is the whole risk in
     * a nine-row table built from one flat array.
     */
    public function testEveryReportRowReadsItsOwnKey(): void
    {
        $outcome = SettingsBundleService::outcomeOf([
            'settings'     => 11,
            'paths'        => 12,
            'task_presets' => 22,
            'schedules'    => 33,
            'triggers'     => 88,
            'notifications' => 99,
            'ui_presets'   => 44,
            'config'       => ['libraries' => 55, 'connections' => 66, 'global' => 77],
        ], []);

        $counts = [];
        foreach ($outcome->counts as $row) {
            $counts[$row['label']] = $row['count'];
        }

        self::assertSame([
            'Settings'        => 11,
            'Favorites & Recent Paths' => 12,
            'Task Presets'    => 22,
            'Schedules'       => 33,
            'Triggers'        => 88,
            'Notifications'   => 99,
            'Saved Presets'   => 44,
            'Libraries'       => 55,
            'Connections'     => 66,
            'Tabularr Preferences' => 77,
        ], $counts);
    }

    /** A summary with no counts at all still renders ten zero rows, in order. */
    public function testAnEmptySummaryStillRendersEveryRowAtZero(): void
    {
        $outcome = SettingsBundleService::outcomeOf([], []);

        self::assertSame([
            ['label' => 'Settings', 'count' => 0],
            ['label' => 'Favorites & Recent Paths', 'count' => 0],
            ['label' => 'Task Presets', 'count' => 0],
            ['label' => 'Schedules', 'count' => 0],
            ['label' => 'Triggers', 'count' => 0],
            ['label' => 'Notifications', 'count' => 0],
            ['label' => 'Saved Presets', 'count' => 0],
            ['label' => 'Libraries', 'count' => 0],
            ['label' => 'Connections', 'count' => 0],
            ['label' => 'Tabularr Preferences', 'count' => 0],
        ], $outcome->counts);
    }

    /**
     * The version a bundle omits is 1, not 0. Version 1 is the format that predates the
     * field, so a missing one means "the oldest we read", and 0 is not a format at all.
     */
    public function testAPayloadWithNoVersionIsReadAsTheOldestFormat(): void
    {
        self::assertSame(1, SettingsBundleService::outcomeOf([], [])->version);
        self::assertSame(2, SettingsBundleService::outcomeOf([], ['version' => 2])->version);
    }

    /** Three separate string lists, each read from its own place, none confusable with another. */
    public function testTheThreeNoteListsComeFromTheirOwnKeys(): void
    {
        $outcome = SettingsBundleService::outcomeOf([
            'skipped' => ['a note'],
            'config'  => ['missing_paths' => ['/media/gone'], 'keys_needed' => ['Sonarr Main']],
        ], []);

        self::assertSame(['a note'], $outcome->notes);
        self::assertSame(['/media/gone'], $outcome->missingPaths);
        self::assertSame(['Sonarr Main'], $outcome->keysNeeded);
    }

    /** Every one of those lists degrades to empty rather than fataling on a shape it did not expect. */
    public function testAMalformedNoteListDegradesToEmpty(): void
    {
        $outcome = SettingsBundleService::outcomeOf([
            'skipped' => 'not a list',
            'config'  => ['missing_paths' => 42, 'keys_needed' => null],
        ], []);

        self::assertSame([], $outcome->notes);
        self::assertSame([], $outcome->missingPaths);
        self::assertSame([], $outcome->keysNeeded);
    }


    // The group vocabulary


    /** Every group in the vocabulary has an on-screen name, and an unknown key is its own. */
    public function testEveryGroupHasALabelAndAnUnknownKeyIsItsOwnLabel(): void
    {
        foreach (SettingsBundleService::GROUPS as $group) {
            $label = SettingsBundleService::groupLabel($group);
            self::assertNotSame($group, $label, $group . ' has no on-screen name');
            self::assertNotSame('', $label);
        }

        self::assertSame('a_group_from_a_newer_build', SettingsBundleService::groupLabel('a_group_from_a_newer_build'));
    }

    /**
     * The default export scope is the registry's list narrowed to this class's vocabulary,
     * in the vocabulary's own order. The picker renders it in that order, and a registry
     * entry naming a group that no longer exists must drop out rather than reach a checkbox.
     */
    public function testTheDefaultGroupsAreTheRegistrysListInTheVocabularysOrder(): void
    {
        $defaults = SettingsBundleService::defaultGroups();

        self::assertSame(array_values($defaults), $defaults, 'must be a list, not a filtered map');
        self::assertSame(
            array_values(array_filter(
                SettingsBundleService::GROUPS,
                static fn(string $g): bool => in_array($g, SettingsRegistry::SETTINGS_BUNDLE_DEFAULT_GROUPS, true),
            )),
            $defaults,
        );
        foreach ($defaults as $group) {
            self::assertContains($group, SettingsBundleService::GROUPS);
            self::assertContains($group, SettingsRegistry::SETTINGS_BUNDLE_DEFAULT_GROUPS);
        }
    }


    // isNonPortableSettingKey. What never travels


    /**
     * Each family is a separate mechanism, and each is asserted with its own key plus a
     * near-miss that must travel. The near-misses are the point: `updates.feed_url` and
     * `updates.state.last_check` differ by one segment, and the first is configuration the
     * user set while the second is a moment this machine lived through.
     */
    #[DataProvider('portabilityCases')]
    public function testASettingKeyIsJudgedPortableByItsOwnFamily(string $key, bool $nonPortable): void
    {
        self::assertSame($nonPortable, SettingsBundleService::isNonPortableSettingKey($key));
    }

    /** @return array<string, array{string, bool}> */
    public static function portabilityCases(): array
    {
        return [
            'a migration marker'            => ['migration.v21_backfill_done', true],
            'a repair marker'               => ['repair.orphan_sweep_done', true],
            'an update-state key'           => [UpdateStateRepository::KEY_PREFIX . 'last_check', true],
            'a config-sync ledger'          => ['config_sync.libraries_hash', true],
            'an infix migration marker'     => ['servarr.migration.v3_done', true],
            'the last started version'      => ['app.last_seen_version', true],
            'the missing files guard'       => ['library.missing_files_guard', true],
            'the starter presets marker'    => ['media_table.starter_presets_pending', true],
            'the starter rule copies version' => ['title_tags.starter_copies_version', true],

            'the update feed url travels'   => ['updates.feed_url', false],
            'the accepted update feeds stay' => ['updates.state.accepted_feeds', true],
            'a refused update feed stays'   => ['updates.state.feed_refusal', true],
            'the update channel travels'    => ['updates.channel', false],
            'an ordinary preference travels' => ['ui.theme', false],
            'a near-miss prefix travels'    => ['migrations_are_fine', false],
            'a near-miss infix travels'     => ['servarr.migrations.count', false],
            'the empty key travels'         => ['', false],
        ];
    }

    /**
     * The library selection never travels. Ids are renumbered on the receiving machine, so
     * a carried one selects some other library. Both spellings are withheld: the current
     * multi-value key and the pre-multi-value singular still present in older databases.
     */
    public function testBothSpellingsOfTheLibrarySelectionAreWithheld(): void
    {
        $settingKey = MediaControlRegistry::descriptor('library')['settingKey'] ?? null;
        self::assertIsString($settingKey, 'the library control must declare a setting key');
        self::assertStringEndsWith('s', $settingKey, 'the singular below is derived by trimming that suffix');

        self::assertTrue(SettingsBundleService::isNonPortableSettingKey($settingKey), 'the plural key');
        self::assertTrue(SettingsBundleService::isNonPortableSettingKey(rtrim($settingKey, 's')), 'the older singular key');
    }
}
