<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SubtitleAdDetectorTest extends TestCase
{
    private SubtitleAdDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new SubtitleAdDetector();
    }

    public function testOverridesChangeTheActualPurgeList(): void
    {
        $data = new SubtitleCleanerFileData();
        $ad = $this->createLine('Advertisement', 10.0, 11.0, 3);
        $warning = $this->createLine('Potential ad', 30.0, 31.0, 2);
        $file = $this->createFileMock([$ad, $warning], $data);

        $this->detector->detect($file, null, [
            CleanCueIdentity::forLine($ad) => 'keep',
            CleanCueIdentity::forLine($warning) => 'remove',
        ]);

        self::assertSame([$ad], $data->getWhitelistLines());
        self::assertSame([$warning], $data->getPurgeLines());
        self::assertSame([], $data->getWarnLines());
    }

    /**
     * A cue the patterns removed with a score of exactly the threshold is the cleaner's closest call,
     * which Wait When Unsure holds for a look, while a cue above it, a cue next to an ad, and a cue a
     * person or a string removed are sure.
     */
    public function testOnlyACueThePatternsRemovedAtExactlyTheThresholdIsAThresholdRemoval(): void
    {
        $data = new SubtitleCleanerFileData();
        $atThreshold = $this->createLine('Subtitles by someone', 10.0, 11.0, 3);
        $neighbor = $this->createLine('Thanks for watching', 11.2, 12.0);
        $above = $this->createLine('Visit our site for more', 12.2, 13.0, 5);
        $chosen = $this->createLine('Possibly an ad', 40.0, 41.0, 3);
        $byString = $this->createLine('Removed by its string', 60.0, 61.0, 3);
        $options = new SubtitleCleaningOptions(stringsToRemove: ['Removed by its string']);
        $this->detector->detect($this->createFileMock([$atThreshold, $neighbor, $above, $chosen, $byString], $data), $options, [
            CleanCueIdentity::forLine($chosen) => 'remove',
        ]);

        self::assertSame([$atThreshold, $neighbor, $above, $chosen, $byString], $data->getPurgeLines());
        self::assertSame([$atThreshold], $data->getThresholdRemovals());
    }

    public function testAKeptCueNoLongerCondemnsItsNeighbors(): void
    {
        $opening = $this->createLine('Previously on the show', 10.0, 11.0);
        $ad = $this->createLine('Advertisement', 11.5, 12.5, 3);
        $middle = $this->createLine('Where were we?', 13.0, 14.0);
        $closing = $this->createLine('Advertisement again', 14.5, 15.5, 3);
        $lines = [$opening, $ad, $middle, $closing];

        $untouched = new SubtitleCleanerFileData();
        $this->detector->detect($this->createFileMock($lines, $untouched));
        self::assertSame([$opening, $ad, $middle, $closing], $untouched->getPurgeLines());

        $kept = new SubtitleCleanerFileData();
        $this->detector->detect($this->createFileMock($lines, $kept), null, [
            CleanCueIdentity::forLine($ad) => 'keep',
        ]);

        self::assertSame([$closing], $kept->getPurgeLines());
        self::assertSame([$ad], $kept->getWhitelistLines());
        self::assertSame([], $kept->getWarnLines());
    }

    // Whitelist detection

    public function testDetectAddsWhitelistLinesWhenWhitelistMatchesPresent(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Good content', 1.0, 2.0, 0, 0, 1); // whitelistRegexMatches = 1
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getWhitelistLines());
        $this->assertSame($line, $cleanerData->getWhitelistLines()[0]);
    }

    public function testWhitelistLinesAreNotAlsoClassifiedAsPurge(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        // regexMatches ≥ 3 but also whitelist. Whitelist takes priority
        $line = $this->createLine('Content', 1.0, 2.0, 3, 0, 1);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getWhitelistLines());
        $this->assertCount(0, $cleanerData->getPurgeLines());
    }

    // Purge detection (regexMatches ≥ 3)

    public function testDetectAddsPurgeBlockWhenRegexMatchesAtLeast3(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Buy now!!!', 1.0, 2.0, 3);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getPurgeLines());
    }

    public function testDetectDoesNotPurgeWhenRegexMatchesIs2(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Suspicious', 1.0, 2.0, 2);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(0, $cleanerData->getPurgeLines());
    }

    // Neighbor-based purge

    public function testDetectPurgesFirstLineWhenNextLineHasHighMatchesAndSmallGap(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line0 = $this->createLine('Before ad block', 1.0, 1.5, 0);
        $line1 = $this->createLine('AD TEXT HERE', 1.5001, 3.0, 3); // gap < 1 second
        $file = $this->createFileMock([$line0, $line1], $cleanerData);

        $this->detector->detect($file);

        $this->assertContains($line0, $cleanerData->getPurgeLines());
    }

    public function testDetectDoesNotPurgeFirstLineWhenGapIsLarge(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line0 = $this->createLine('Before ad block', 1.0, 1.5, 0);
        $line1 = $this->createLine('AD TEXT HERE', 3.0, 4.0, 3); // gap > 1
        $file = $this->createFileMock([$line0, $line1], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getPurgeLines()); // only line1
        $this->assertNotContains($line0, $cleanerData->getPurgeLines());
    }

    public function testDetectPurgesLastLineWhenPrevLineHasHighMatchesAndSmallGap(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line0 = $this->createLine('AD', 1.0, 2.0, 3);
        $line1 = $this->createLine('After ad', 2.0001, 3.0, 0); // gap < 1
        $file = $this->createFileMock([$line0, $line1], $cleanerData);

        $this->detector->detect($file);

        $this->assertContains($line1, $cleanerData->getPurgeLines());
    }

    // Surrounded by match ≥ 3

    public function testDetectPurgesLineSurroundedByHighMatchWithSmallGaps(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line0 = $this->createLine('AD before', 1.0, 2.0, 3);
        $line1 = $this->createLine('Middle line', 2.0001, 2.5, 0);
        $line2 = $this->createLine('AD after', 2.5001, 3.5, 3);
        $file = $this->createFileMock([$line0, $line1, $line2], $cleanerData);

        $this->detector->detect($file);

        $this->assertContains($line1, $cleanerData->getPurgeLines());
    }

    public function testDetectWarnsLineSurroundedByHighMatchWithLargeGaps(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line0 = $this->createLine('AD before', 1.0, 2.0, 3);
        $line1 = $this->createLine('Middle', 3.0, 4.0, 0);    // large gap from prev
        $line2 = $this->createLine('AD after', 5.0, 6.0, 3);  // large gap from middle
        $file = $this->createFileMock([$line0, $line1, $line2], $cleanerData);

        $this->detector->detect($file);

        $this->assertContains($line1, $cleanerData->getWarnLines());
        $this->assertNotContains($line1, $cleanerData->getPurgeLines());
    }

    // Warning detection (regexMatches === 2)

    public function testDetectAddsWarnLineWhenRegexMatchesIs2(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Suspicious ad?', 1.0, 2.0, 2);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getWarnLines());
    }

    // Always warn detection

    public function testDetectAddsAlwaysWarnLineWhenAlwaysWarnMatchesPresent(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Content', 1.0, 2.0, 0, 1); // alwaysWarnRegexMatches = 1
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file);

        $this->assertCount(1, $cleanerData->getAlwaysWarnLines());
    }

    // removeAds

    public function testRemoveAdsRemovesPurgeLinesFromFile(): void
    {
        $line1 = $this->createLine('Keep me', 1.0, 2.0, 0);
        $line2 = $this->createLine('Purge me', 2.0, 3.0, 3);
        $line3 = $this->createLine('Keep too', 3.0, 4.0, 0);

        $cleanerData = new SubtitleCleanerFileData();
        $cleanerData->addPurgeBlock($line2);

        $remainingLines = [];
        $file = $this->createFileMockWithRemoveLine(
            [$line1, $line2, $line3],
            $cleanerData,
            $remainingLines,
        );

        $this->detector->removeAds($file);

        // line2 should be removed
        $this->assertCount(2, $remainingLines);
        $this->assertSame($line1, $remainingLines[0]);
        $this->assertSame($line3, $remainingLines[1]);
    }

    public function testRemoveAdsReindexesLines(): void
    {
        $line1 = $this->createLine('A', 1.0, 2.0, 0);
        $line2 = $this->createLine('B', 2.0, 3.0, 3);
        $line3 = $this->createLine('C', 3.0, 4.0, 0);
        $line1->setIndex(1);
        $line2->setIndex(2);
        $line3->setIndex(3);
        $line1->setOriginalIndex(1);
        $line2->setOriginalIndex(2);
        $line3->setOriginalIndex(3);

        $cleanerData = new SubtitleCleanerFileData();
        $cleanerData->addPurgeBlock($line2);

        $remainingLines = [];
        $file = $this->createFileMockWithRemoveLine(
            [$line1, $line2, $line3],
            $cleanerData,
            $remainingLines,
        );

        $this->detector->removeAds($file);

        // After removal, indices are renumbered
        $this->assertSame(1, $line1->getIndex());
        $this->assertSame(2, $line3->getIndex());
        $this->assertSame(3, $line3->getOriginalIndex());
    }

    // Tuned aggressiveness (SubtitleCleaningOptions)

    // Every test above calls detect() with no options and so pins the defaults. These
    // prove the knobs actually move the line between "deleted" and "kept". The whole
    // reason they are exposed.

    public function testALowerThresholdDeletesALineTheDefaultOnlyWarnsAbout(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        // Scores 2: two weak signals. testDetectDoesNotPurgeWhenRegexMatchesIs2 pins
        // that the default leaves this alone.
        $line = $this->createLine('Suspicious', 1.0, 2.0, 2);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(purgeThreshold: 2));

        $this->assertCount(1, $cleanerData->getPurgeLines());
        $this->assertCount(0, $cleanerData->getWarnLines());
    }

    public function testARaisedThresholdSparesALineTheDefaultDeletes(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        // Scores 3. A definite ad regex hit, which the default purges.
        $line = $this->createLine('Buy now!!!', 1.0, 2.0, 3);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(purgeThreshold: 4));

        $this->assertCount(0, $cleanerData->getPurgeLines());
    }

    /** The warn band is "one point short of deletion", so it has to move with the threshold. */
    public function testTheWarnBandTracksTheThresholdRatherThanStayingAt2(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $line = $this->createLine('Suspicious', 1.0, 2.0, 3);
        $file = $this->createFileMock([$line], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(purgeThreshold: 4));

        $this->assertCount(1, $cleanerData->getWarnLines(), 'one short of 4 must warn, as 2 did against 3');
    }

    public function testAZeroGapStopsAnAdBlockDraggingItsNeighborOut(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        // The exact fixture of testDetectPurgesFirstLineWhenNextLineHasHighMatchesAndSmallGap,
        // where the default drags line0 out with the ad that follows it.
        $line0 = $this->createLine('Before ad block', 1.0, 1.5, 0);
        $line1 = $this->createLine('AD TEXT HERE', 1.5001, 3.0, 3);
        $file = $this->createFileMock([$line0, $line1], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(adBlockGapSeconds: 0.0));

        $this->assertNotContains($line0, $cleanerData->getPurgeLines(), 'no gap can be under 0, so only the ad itself goes');
        $this->assertContains($line1, $cleanerData->getPurgeLines());
    }

    public function testAWiderGapReachesANeighborTheDefaultLeaves(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        // The fixture of testDetectDoesNotPurgeFirstLineWhenGapIsLarge: a 1.5s gap, which
        // the default's 1s does not span.
        $line0 = $this->createLine('Before ad block', 1.0, 1.5, 0);
        $line1 = $this->createLine('AD TEXT HERE', 3.0, 4.0, 3);
        $file = $this->createFileMock([$line0, $line1], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(adBlockGapSeconds: 2.0));

        $this->assertContains($line0, $cleanerData->getPurgeLines());
    }

    /**
     * The number inputs carry min=1, but `--option purge_threshold=0` does not go through
     * them. At 0 every line, including one scored -1 for matching nothing, would clear
     * the bar and the file would come back empty.
     */
    public function testAThresholdBelowOneIsClampedRatherThanDeletingEveryLine(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $innocent = $this->createLine('Perfectly ordinary dialogue', 1.0, 2.0, -1);
        $file = $this->createFileMock([$innocent], $cleanerData);

        $this->detector->detect($file, new SubtitleCleaningOptions(purgeThreshold: 0));

        $this->assertCount(0, $cleanerData->getPurgeLines());
    }

    // Every line is classified, not just the first

    /**
     * Each arm of the classifier `continue`s to the next line, and every one of them
     * mutates to `break`. A one-line file cannot tell the two apart, and most cases above
     * are one line. So this drives a file whose FIRST line takes each arm in turn and
     * checks the last line was still reached.
     */
    public function testClassifyingOneLineDoesNotEndTheScan(): void
    {
        $arms = [
            // [first line's matches, alwaysWarn, whitelist]
            'whitelist'   => [0, 0, 1],
            'purge'       => [5, 0, 0],
            'warn band'   => [2, 0, 0],
            'always warn' => [0, 1, 0],
        ];

        foreach ($arms as $name => [$matches, $alwaysWarn, $whitelist]) {
            $cleanerData = new SubtitleCleanerFileData();
            $lines = [
                $this->createLine('first', 0.0, 1.0, $matches, $alwaysWarn, $whitelist),
                $this->createLine('middle', 100.0, 101.0, 0, 0, 0),
                // The last line is the one that must still be reached and classified.
                $this->createLine('last', 200.0, 201.0, 0, 1, 0),
            ];
            $file = $this->createFileMock($lines, $cleanerData);

            $this->detector->detect($file);

            $this->assertSame(
                [$lines[2]],
                array_values(array_filter(
                    $cleanerData->getAlwaysWarnLines(),
                    static fn(SubtitleLine $l): bool => $l->getText() === 'last',
                )),
                'the last line was not reached after the ' . $name . ' arm',
            );
        }
    }

    /**
     * The neighbors are the IMMEDIATE ones: `$index - 1` and `$index + 1`, not two away.
     *
     * Here the line under test is surrounded by clean lines and the ad block sits two
     * positions out on each side. So reaching further turns a kept line into a deleted
     * one, which is the worst outcome this class has.
     */
    public function testTheNeighborsAreTheImmediateLinesOnly(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $lines = [
            $this->createLine('ad', 0.0, 1.0, 5),
            $this->createLine('clean before', 1.1, 2.0, 0),
            $this->createLine('subject', 2.1, 3.0, 0),
            $this->createLine('clean after', 3.1, 4.0, 0),
            $this->createLine('ad', 4.1, 5.0, 5),
        ];
        $file = $this->createFileMock($lines, $cleanerData);

        $this->detector->detect($file);

        $purged = array_map(static fn(SubtitleLine $l): string => $l->getText(), $cleanerData->getPurgeLines());
        $this->assertNotContains('subject', $purged);
        $this->assertNotContains('clean before', $purged);
        $this->assertNotContains('clean after', $purged);
    }

    /**
     * A line is dragged out with an ad block only when BOTH neighbors are ads AND both
     * gaps are tight. One ad neighbor is not enough, and it is not even a warning.
     */
    public function testOneAdNeighborIsNeitherAPurgeNorAWarning(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $lines = [
            $this->createLine('ad', 0.0, 1.0, 5),
            $this->createLine('subject', 1.1, 2.0, 0),
            $this->createLine('clean', 2.1, 3.0, 0),
        ];
        $file = $this->createFileMock($lines, $cleanerData);

        $this->detector->detect($file);

        $this->assertNotContains('subject', $this->textsOf($cleanerData->getPurgeLines()));
        $this->assertNotContains('subject', $this->textsOf($cleanerData->getWarnLines()));
    }

    /**
     * Both gaps have to be tight, not just one. With ads on both sides but only the gap
     * BEFORE tight, the line is warned about rather than deleted. `&&` mutated to `||`
     * deletes it.
     */
    public function testASingleTightGapBetweenTwoAdsIsAWarningNotADeletion(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $lines = [
            $this->createLine('ad', 0.0, 1.0, 5),
            $this->createLine('subject', 1.1, 2.0, 0),
            // 60s after the subject ends: far outside the default gap.
            $this->createLine('ad', 62.0, 63.0, 5),
        ];
        $file = $this->createFileMock($lines, $cleanerData);

        $this->detector->detect($file);

        $this->assertNotContains('subject', $this->textsOf($cleanerData->getPurgeLines()));
        $this->assertContains('subject', $this->textsOf($cleanerData->getWarnLines()));
    }

    /**
     * The gap comparison is strictly less than: a neighbor exactly one gap away is NOT
     * close enough. `<=` at that boundary pulls in the line the setting was chosen to
     * spare.
     */
    public function testAGapExactlyAtTheLimitIsNotCloseEnough(): void
    {
        $options = new SubtitleCleaningOptions(adBlockGapSeconds: 1.0);

        $cleanerData = new SubtitleCleanerFileData();
        $lines = [
            $this->createLine('subject', 0.0, 1.0, 0),
            // Starts exactly 1.0s after the subject ends.
            $this->createLine('ad', 2.0, 3.0, 5),
        ];
        $file = $this->createFileMock($lines, $cleanerData);

        $this->detector->detect($file, $options);

        $this->assertCount(1, $cleanerData->getPurgeLines());
        $this->assertSame('ad', $cleanerData->getPurgeLines()[0]->getText());
    }

    /** The same boundary at the end of the file, where the previous line is the ad. */
    public function testAGapExactlyAtTheLimitSparesTheLastLine(): void
    {
        $options = new SubtitleCleaningOptions(adBlockGapSeconds: 1.0);

        $cleanerData = new SubtitleCleanerFileData();
        $lines = [
            $this->createLine('ad', 0.0, 1.0, 5),
            $this->createLine('subject', 2.0, 3.0, 0),
        ];
        $file = $this->createFileMock($lines, $cleanerData);

        $this->detector->detect($file, $options);

        $this->assertCount(1, $cleanerData->getPurgeLines());
        $this->assertSame('ad', $cleanerData->getPurgeLines()[0]->getText());
    }

    // Helpers

    /**
     * @param list<SubtitleLine> $lines
     * @return list<string>
     */
    private function textsOf(array $lines): array
    {
        return array_map(static fn(SubtitleLine $line): string => $line->getText(), $lines);
    }

    private function createLine(
        string $text,
        float  $startTime,
        float  $endTime,
        int    $regexMatches = 0,
        int    $alwaysWarnRegexMatches = 0,
        int    $whitelistRegexMatches = 0,
    ): SubtitleLine {
        $cleanerData = new SubtitleCleanerLineData();
        $cleanerData->setRegexMatches($regexMatches);
        $cleanerData->setAlwaysWarnRegexMatches($alwaysWarnRegexMatches);
        $cleanerData->setWhitelistRegexMatches($whitelistRegexMatches);

        $line = new SubtitleLine($cleanerData);
        $line->setText($text);
        $line->setStartTime($startTime);
        $line->setEndTime($endTime);
        return $line;
    }

    /**
     * @param SubtitleLine[] $lines
     * @param SubtitleCleanerFileData $cleanerData
     * @return SubtitleFile&MockObject
     */
    private function createFileMock(array $lines, SubtitleCleanerFileData $cleanerData): SubtitleFile
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getLines')->willReturn($lines);
        $file->method('getCleanerData')->willReturn($cleanerData);
        return $file;
    }

    /**
     * Creates a file mock that tracks removed lines via removeLine().
     *
     * @param SubtitleLine[] $lines
     * @param SubtitleCleanerFileData $cleanerData
     * @param SubtitleLine[] $remainingLines (out param)
     * @return SubtitleFile&MockObject
     */
    private function createFileMockWithRemoveLine(
        array                   $lines,
        SubtitleCleanerFileData $cleanerData,
        array                   &$remainingLines,
    ): SubtitleFile {
        // Start with all lines; removeLine will filter them
        $remainingLines = $lines;

        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getLines')->willReturnCallback(function () use (&$remainingLines) {
            return $remainingLines;
        });
        $file->method('getCleanerData')->willReturn($cleanerData);
        $file->method('removeLine')
            ->willReturnCallback(function (SubtitleLine $line) use (&$remainingLines) {
                $remainingLines = array_values(array_filter(
                    $remainingLines,
                    static fn(SubtitleLine $l) => $l !== $line,
                ));
            });

        return $file;
    }
}
