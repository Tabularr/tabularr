<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\SettingsRegistry;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The registry is the one declared home for every app default. These pin the two
 * behaviors read sites lean on: the default-helpers hand back the declared value, and
 * an *unregistered* key is a hard programmer-error tripwire. Never a silent ''/0/false,
 * which is the exact drift disease the registry exists to prevent.
 */
final class SettingsRegistryTest extends TestCase
{
    public function testEveryStreamingServiceCodeHasOneName(): void
    {
        self::assertSame(SettingsRegistry::RELEASE_STREAMING_SERVICES, array_keys(SettingsRegistry::RELEASE_STREAMING_SERVICE_NAMES));
        self::assertSame('Prime Video', SettingsRegistry::RELEASE_STREAMING_SERVICE_NAMES['amzn']);
    }

    public function testDefaultHelpersReturnTheDeclaredValues(): void
    {
        // A string, an int-with-bounds, and a bool. One of each shape.
        self::assertSame('light', SettingsRegistry::defaultFor('general.theme'));
        self::assertSame(360, SettingsRegistry::defaultInt('ui.library_stats_ttl_minutes'));
        self::assertTrue(SettingsRegistry::defaultBool('tasks.prune.enabled'));
        self::assertSame(['min' => 1, 'max' => 10080], SettingsRegistry::intBounds('ui.library_stats_ttl_minutes'));
    }

    /** The media panel's band options start as the full band showing everything, with copy buttons on hover. */
    /**
     * New Subtitles lists new subtitles from the start, and lists no subtitle track inside a
     * video, because a downloaded video's tracks nearly always match it, while the subtitle files
     * downloaded from subtitle sites are what needs a check.
     */
    public function testNewSubtitlesListsNewSubtitlesButNoEmbeddedTrackByDefault(): void
    {
        self::assertTrue(SettingsRegistry::defaultBool(SubtitleChecks::ENABLED_SETTING));
        self::assertFalse(SettingsRegistry::defaultBool(SubtitleChecks::LIST_EMBEDDED_SETTING));
        self::assertArrayNotHasKey('new_subtitles.embedded_as_checked', SettingsRegistry::SETTING_DEFAULTS);
    }

    public function testTheMediaPanelBandOptionsDefaultToTheFullBand(): void
    {
        self::assertSame('full', SettingsRegistry::defaultFor('ui.media_panel_band'));
        self::assertSame('short', SettingsRegistry::defaultFor('ui.media_panel_location'));
        foreach (['ratings', 'title_tags', 'tab_summaries', 'connections', 'ids'] as $option) {
            self::assertTrue(SettingsRegistry::defaultBool('ui.media_panel_' . $option), $option);
        }
        self::assertFalse(SettingsRegistry::defaultBool('ui.media_panel_copy_buttons'));
        self::assertFalse(SettingsRegistry::defaultBool('ui.media_panel_sheet_keep_open'));
        self::assertSame(SettingsRegistry::STORE_DB, SettingsRegistry::storeFor('ui.media_panel_band'));
    }

    /**
     * Each comparison family starts with its default columns, every one a column the table knows.
     */
    public function testTheComparisonColumnsDefaultToThePlansChoice(): void
    {
        self::assertSame(
            ['aired', 'runtime', 'size', 'video', 'audio', 'subtitles', 'release_group'],
            \App\Web\Presenters\MediaComparisonTable::chosenColumns(SettingsRegistry::defaultFor('ui.media_panel_episode_columns')),
        );
        self::assertSame(
            ['size', 'video', 'audio', 'subtitles', 'release_group', 'modified'],
            \App\Web\Presenters\MediaComparisonTable::chosenColumns(SettingsRegistry::defaultFor('ui.media_panel_selection_columns')),
        );
    }

    public function testFileUseCheckDefaultsKeepGeneralChecksOnAndEncoderConventionOff(): void
    {
        self::assertTrue(SettingsRegistry::defaultBool('tasks.file_use.mtime_enabled'));
        self::assertTrue(SettingsRegistry::defaultBool('tasks.file_use.completeness_enabled'));
        self::assertFalse(SettingsRegistry::defaultBool('tasks.file_use.encoder_sibling_enabled'));
        self::assertSame('.', SettingsRegistry::defaultFor('tasks.file_use.encoder_sibling_prefix'));
        self::assertSame('queued', SettingsRegistry::defaultFor('tasks.file_use.processing_scope'));
    }

    /**
     * Expand All's row limit is one of its steps, whatever was stored. A stored value
     * between two steps takes the lower one, so a hand-typed 30,000 never opens more rows
     * than the stepper shows, and a value below every step takes the lowest.
     */
    public function testTheTreeExpandAllRowLimitSnapsToAStep(): void
    {
        foreach ([0 => 5000, -3 => 5000, 4999 => 5000, 5000 => 5000, 9999 => 5000, 10000 => 10000, 30000 => 25000, 50000 => 50000, 900000 => 50000] as $stored => $limit) {
            self::assertSame($limit, SettingsRegistry::treeExpandAllRows($stored), (string) $stored);
        }
        self::assertSame(SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS[0], SettingsRegistry::defaultInt('ui.tree_expand_all_rows'));
        self::assertSame(
            ['min' => SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS[0], 'max' => SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS[count(SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS) - 1]],
            SettingsRegistry::intBounds('ui.tree_expand_all_rows'),
        );
    }

    public function testIntBoundsAreNullForAnUnboundedRegisteredKey(): void
    {
        self::assertSame(['min' => null, 'max' => null], SettingsRegistry::intBounds('general.theme'));
    }

    public function testStoreForFallsBackToDbForAnUnknownKey(): void
    {
        // storeFor is deliberately lenient. The generic save() route accepts arbitrary
        // keys, so an unclassified key is a preference (db) until proven otherwise.
        self::assertSame(SettingsRegistry::STORE_DB, SettingsRegistry::storeFor('not.a.real.key'));
    }

    /**
 * The four default-helpers must NOT be lenient: a typo'd or undeclared key is a bug,
 * and returning ''/0/false for it would reintroduce the silent-drift class.
 *
 * @return array<string, array{0: callable(string): mixed}>
 */
    public static function defaultHelpers(): array
    {
        return [
            'defaultFor'  => [static fn(string $k) => SettingsRegistry::defaultFor($k)],
            'defaultInt'  => [static fn(string $k) => SettingsRegistry::defaultInt($k)],
            'defaultBool' => [static fn(string $k) => SettingsRegistry::defaultBool($k)],
            'intBounds'   => [static fn(string $k) => SettingsRegistry::intBounds($k)],
        ];
    }

    /**
 * @param callable(string): mixed $helper
 */
    #[DataProvider('defaultHelpers')]
    public function testDefaultHelpersThrowOnAnUnregisteredKey(callable $helper): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No SettingsRegistry entry for "totally.made.up.key"');
        $helper('totally.made.up.key');
    }

    // Boundary cases

    /**
 * Both declared bounds come back, at their declared values. Kills nothing on its own
 *. The `(int)` casts at 3146/3147 are equivalent, because every one of the 64
 * declared bounds is already an int literal. But it is the pin that makes them
 * *stay* equivalent: a bound declared as a string would change what `intBounds()`
 * returns the day the cast is removed.
 */
    public function testIntBoundsReturnsBothDeclaredEdgesAsIntegers(): void
    {
        $bounds = SettingsRegistry::intBounds('tasks.max_parallel_workers');

        self::assertIsInt($bounds['min']);
        self::assertIsInt($bounds['max']);
        self::assertLessThan($bounds['max'], $bounds['min']);
    }

    /**
 * The sentinel is recognized around whitespace. A value hand-typed into the
 * developer save route arrives with whatever padding the field had. Kills
 * `3241:UnwrapTrim`, which makes `" auto "` an ordinary string and so silently turns
 * "derive it for this machine" into a literal nobody coerces.
 */
    public function testTheAutoSentinelIsRecognizedAroundWhitespace(): void
    {
        self::assertTrue(SettingsRegistry::isAutoValue('mediainfo_workers', '  ' . SettingsRegistry::AUTO . '  '));
        self::assertTrue(SettingsRegistry::isAutoValue('mediainfo_workers', SettingsRegistry::AUTO));
        self::assertFalse(SettingsRegistry::isAutoValue('mediainfo_workers', 'auto-ish'));
    }

    public function testAutomaticValuesStayRestrictedToDeclaredKeys(): void
    {
        self::assertFalse(SettingsRegistry::isAutoValue('general.theme', 'auto'));
        self::assertFalse(SettingsRegistry::isAutoValue('missing.setting', 'auto'));
        self::assertTrue(SettingsRegistry::isAutoValue('mediainfo_workers', ' auto '));
        self::assertFalse(SettingsRegistry::isAutoValue('mediainfo_workers', 'AUTO'));
    }
}
