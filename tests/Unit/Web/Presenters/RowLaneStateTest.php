<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Presenters\RowLaneState;
use PHPUnit\Framework\TestCase;

/**
 * The lane states are one list in PHP, JS and CSS, in the order the lane ranks them.
 *
 * A state added to one language and not the others either draws with no hover text or
 * explains a state the lane never shows, so the three lists are compared here.
 */
final class RowLaneStateTest extends TestCase
{
    private const string SCRIPT = 'web/assets/js/app/row-status.js';

    private const string STYLESHEET = 'web/assets/css/app/row-status.css';

    /** @return list<string> */
    private static function phpStates(): array
    {
        return array_map(static fn(RowLaneState $state): string => $state->value, RowLaneState::cases());
    }

    private static function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4) . '/' . $relative);
        self::assertIsString($contents, $relative . ' is readable.');

        return $contents;
    }

    public function testTheScriptListsTheSameStatesInTheSameOrder(): void
    {
        $script = self::read(self::SCRIPT);
        $found = preg_match('/const LANE_STATES = Object\.freeze\(\[([^\]]*)\]\);/', $script, $match);
        self::assertSame(1, $found);
        self::assertArrayHasKey(1, $match);
        preg_match_all('/"([a-z-]+)"/', $match[1], $names);

        self::assertSame(self::phpStates(), $names[1]);
    }

    /** The stylesheet runs lowest first, so the highest state that applies is the one drawn. */
    public function testTheStylesheetDrawsEveryStateLowestFirst(): void
    {
        preg_match_all('#/\* lane: ([a-z-]+) \*/#', self::read(self::STYLESHEET), $names);

        self::assertSame(array_reverse(self::phpStates()), $names[1]);
    }

    /** A row the browser redraws keeps the text the server wrote. */
    public function testTheScriptWritesTheServerTextOfEveryServerState(): void
    {
        $script = self::read(self::SCRIPT);
        foreach (RowLaneState::cases() as $state) {
            $text = $state->serverHoverText();
            if ($text !== null) {
                self::assertStringContainsString('"' . $text . '"', $script, $state->value);
            }
        }
    }

    public function testTheHoverTextListsServerStatesOnePerLineInLaneOrder(): void
    {
        self::assertSame(
            'Awaiting scan. The file is on disk and not in the library yet.',
            RowLaneState::hoverText([RowLaneState::Updated, RowLaneState::AwaitingScan]),
        );
        self::assertSame(
            "Missing from disk. The file is not at its path.\n"
            . 'Changed since the scan. The file on disk differs from what the scan recorded.',
            RowLaneState::hoverText([RowLaneState::Stale, RowLaneState::Missing]),
        );
        self::assertSame(
            "Awaiting scan. The file is on disk and not in the library yet.\nMatches the filter.\n"
            . 'Changed since the scan. The file on disk differs from what the scan recorded.',
            RowLaneState::hoverText([RowLaneState::Stale, RowLaneState::Match, RowLaneState::AwaitingScan]),
        );
        self::assertSame('', RowLaneState::hoverText([RowLaneState::Failed]));
        self::assertSame('', RowLaneState::hoverText([]));
    }

    /** A row the filter does not match says why it is in the table, by the table's mode. */
    public function testANonMatchIsExplainedByTheAdditionalFiles(): void
    {
        self::assertSame(RowLaneState::SAME_TITLE_TEXT, RowLaneState::nonMatchText(false, AdditionalFiles::WholeTitle));
        self::assertSame(RowLaneState::SAME_FOLDER_TEXT, RowLaneState::nonMatchText(false, AdditionalFiles::WholeFolder));
        self::assertSame(RowLaneState::STOPPED_MATCHING_TEXT, RowLaneState::nonMatchText(false, AdditionalFiles::MatchingFiles));
        self::assertNull(RowLaneState::nonMatchText(true, AdditionalFiles::WholeTitle));
        self::assertNull(RowLaneState::nonMatchText(null, AdditionalFiles::WholeTitle));
    }

    /** A row the browser redraws explains a non-match with the words the server wrote. */
    public function testTheScriptCarriesTheNonMatchTexts(): void
    {
        $script = self::read(self::SCRIPT);
        foreach ([RowLaneState::SAME_FOLDER_TEXT, RowLaneState::SAME_TITLE_TEXT, RowLaneState::STOPPED_MATCHING_TEXT] as $text) {
            self::assertStringContainsString('"' . $text . '"', $script);
        }
    }
}
