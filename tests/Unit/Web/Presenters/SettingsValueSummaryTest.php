<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Web\Presenters\SettingsValueSummary;
use PHPUnit\Framework\TestCase;

/**
 * The value a global settings search result shows at its right-hand end.
 *
 * The property worth holding is that every answer is a state a reader recognizes. A raw
 * "1" beside a switch, or a blank where a directory is unset, reads as a rendering fault
 * rather than as the setting's value, and both are what the cases below refuse.
 */
final class SettingsValueSummaryTest extends TestCase
{
    public function testASwitchReadsOnOrOff(): void
    {
        self::assertSame('On', SettingsValueSummary::of('ui.table_grid_lines', '1'));
        self::assertSame('Off', SettingsValueSummary::of('ui.table_grid_lines', '0'));
        self::assertSame('On', SettingsValueSummary::of('ui.table_grid_lines', 'true'));
    }

    /** A switch turned off is read back as an empty string, and the page shows it off rather than unset. */
    public function testASwitchStoredEmptyReadsOff(): void
    {
        self::assertSame('Off', SettingsValueSummary::of('episode_guard.not_matched', ''));
        self::assertSame('Off', SettingsValueSummary::of('library.new_paths_read_nfo', ''));
    }

    public function testANumberKeepsTheUnitItsFieldDraws(): void
    {
        self::assertSame('25 paths', SettingsValueSummary::of('path_nav.recent_paths_max', '25', 'paths'));
        self::assertSame('25', SettingsValueSummary::of('path_nav.recent_paths_max', '25'));
    }

    /** A value the app sizes for the machine says so, rather than showing the sentinel. */
    public function testAnAutomaticValueReadsAutomatic(): void
    {
        self::assertSame(
            'Automatic',
            SettingsValueSummary::of('mediainfo_workers', SettingsRegistry::AUTO, 'workers'),
        );
    }

    /** "auto" typed into a setting that does not accept the sentinel stays text. */
    public function testAutoIsTextOnAKeyThatCannotBeAutomatic(): void
    {
        self::assertSame('auto', SettingsValueSummary::of('temp_dir', 'auto'));
    }

    public function testAnEmptyValueReadsNone(): void
    {
        self::assertSame('None', SettingsValueSummary::of('temp_dir', ''));
        self::assertSame('None', SettingsValueSummary::of('temp_dir', '   '));
    }

    public function testALongValueIsClippedToOneLine(): void
    {
        $summary = SettingsValueSummary::of(
            'library.exclude.ignore_patterns',
            "*/sample/*\n*/extras/*\n*/featurettes/*\n*/behind the scenes/*",
        );

        self::assertStringEndsWith('…', $summary);
        self::assertLessThanOrEqual(32, mb_strlen($summary));
        self::assertStringNotContainsString("\n", $summary);
    }

    public function testAShortValueIsShownWhole(): void
    {
        self::assertSame('D:/Media/Temp', SettingsValueSummary::of('temp_dir', 'D:/Media/Temp'));
    }

    public function testClippingPreservesCharactersAndTrimsTheCutEdge(): void
    {
        self::assertSame('On', SettingsValueSummary::of('ui.table_grid_lines', ' YES '));
        self::assertSame(str_repeat('é', 32), SettingsValueSummary::of('temp_dir', str_repeat('é', 32)));
        self::assertSame(str_repeat('é', 31) . '…', SettingsValueSummary::of('temp_dir', str_repeat('é', 34)));
        self::assertSame(str_repeat('a', 30) . '…', SettingsValueSummary::of('temp_dir', str_repeat('a', 30) . ' rest of the path'));
        self::assertSame('two words', SettingsValueSummary::of('temp_dir', ' two   words '));
    }
}
