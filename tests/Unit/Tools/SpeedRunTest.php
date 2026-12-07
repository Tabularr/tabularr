<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use SpeedRunCompare;
use SpeedRunFigures;

require_once __DIR__ . '/../../../tools/speed-run-core.php';

/**
 * The pure half of `tools/speed-run.php`, which turns timed samples into a run's figures and names
 * each request that got slower than the run before it.
 */
final class SpeedRunTest extends TestCase
{
    public function testARunKeepsTheFirstSampleAsColdAndTheMedianOfTheRestAsWarm(): void
    {
        $figures = SpeedRunFigures::of(['media page' => [900.0, 120.0, 100.0, 140.0]]);

        self::assertSame(['media page' => ['cold_ms' => 900.0, 'warm_ms' => 120.0, 'samples' => 4]], $figures);
    }

    public function testARequestMoreThanATenthSlowerIsNotNamedButOneMoreThanAFifthIs(): void
    {
        $before = ['a' => ['cold_ms' => 100.0, 'warm_ms' => 100.0], 'b' => ['cold_ms' => 100.0, 'warm_ms' => 100.0]];
        $after = ['a' => ['cold_ms' => 100.0, 'warm_ms' => 115.0], 'b' => ['cold_ms' => 100.0, 'warm_ms' => 121.0]];

        $slower = SpeedRunCompare::slower($before, $after);

        self::assertSame(['b'], array_column($slower, 'request'));
        self::assertSame('warm', $slower[0]['when']);
    }

    public function testAColdTimeThatGotSlowerIsNamedToo(): void
    {
        $slower = SpeedRunCompare::slower(['scan' => ['cold_ms' => 60_000.0, 'warm_ms' => 0.0]], ['scan' => ['cold_ms' => 80_000.0, 'warm_ms' => 0.0]]);

        self::assertSame([['request' => 'scan', 'when' => 'cold', 'before_ms' => 60000.0, 'after_ms' => 80000.0, 'change' => 0.33]], $slower);
    }

    public function testAFewMillisecondsAreNoiseHoweverLargeAShareTheyAre(): void
    {
        self::assertSame([], SpeedRunCompare::slower(['topbar' => ['cold_ms' => 2.0, 'warm_ms' => 2.0]], ['topbar' => ['cold_ms' => 4.0, 'warm_ms' => 4.5]]));
    }

    public function testARequestOnlyOneRunTimedIsNotCompared(): void
    {
        self::assertSame([], SpeedRunCompare::slower(['old' => ['cold_ms' => 1.0, 'warm_ms' => 1.0]], ['new' => ['cold_ms' => 900.0, 'warm_ms' => 900.0]]));
    }

    public function testTheLastSavedRunIsTheNewestFileBeforeThisOne(): void
    {
        $runs = ['speed-run-20261204T120000Z.json', 'speed-run-20261210T090000Z.json', 'notes.txt', 'speed-run-20261201T080000Z.json'];

        self::assertSame('speed-run-20261204T120000Z.json', SpeedRunCompare::previous($runs, 'speed-run-20261210T090000Z.json'));
        self::assertNull(SpeedRunCompare::previous(['speed-run-20261210T090000Z.json'], 'speed-run-20261210T090000Z.json'));
    }

    /**
     * The title page timed is the page of the first title the Media Table lists, read from the
     * first Flat view block in the shape `MediaGridRows` gives it, where a file's row names its
     * title as `title_id` and a file with no title has 0 there.
     */
    public function testTheTitlePageTimedIsTheFirstTitleTheFlatViewBlockLists(): void
    {
        $block = json_encode(['ok' => true, 'data' => ['total_rows' => 3, 'page' => 1, 'rows' => [
            ['id' => 564744, 'kind' => 'file', 'attrs' => ['title_id' => 0, 'filename' => 'notes.txt']],
            ['id' => 564745, 'kind' => 'file', 'attrs' => ['title_id' => 31207, 'filename' => 'S01E01.mkv']],
            ['id' => 564746, 'kind' => 'file', 'attrs' => ['title_id' => 1, 'filename' => 'track.flac']],
        ]]], JSON_THROW_ON_ERROR);

        self::assertSame('31207', \SpeedRunTitle::first($block));
    }

    /**
     * A block that lists no title, or an answer that is no block, gives no title rather than a
     * made-up one, because a run that timed some other title would compare with nothing.
     */
    public function testABlockThatListsNoTitleGivesNoTitle(): void
    {
        $noTitle = json_encode(['ok' => true, 'data' => ['rows' => [['id' => 7, 'kind' => 'file', 'attrs' => ['title_id' => 0]]]]], JSON_THROW_ON_ERROR);

        self::assertNull(\SpeedRunTitle::first($noTitle));
        self::assertNull(\SpeedRunTitle::first('<html>Sign in</html>'));
    }

    /**
     * A page is asked for as a browser opens it, because the app counts a Folder view before it
     * answers a request that accepts JSON, which timed the grid's count as the page's own wait.
     */
    public function testAPageIsAskedForAsABrowserOpensItAndABlockAsTheGridAsks(): void
    {
        foreach (['/media', '/media?view=folder', '/metadata-matches', '/media/title/12'] as $page) {
            $headers = \SpeedRunHeaders::of((string) parse_url($page, PHP_URL_PATH));
            self::assertStringNotContainsString('application/json', $headers, $page);
            self::assertStringNotContainsString('X-Requested-With', $headers, $page);
        }
        foreach (['/ui/media/rows', '/ui/media/search', '/partials/topbar-alerts'] as $script) {
            self::assertStringContainsString('application/json', \SpeedRunHeaders::of($script), $script);
        }
    }
}
