<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SubtitleRegexCleanerTest extends TestCase
{
    private SubtitleRegexCleaner $cleaner;

    protected function setUp(): void
    {
        $this->cleaner = new SubtitleRegexCleaner();
    }

    // Error cases

    public function testRunRegexCleanerReturnsFailureForEmptyLines(): void
    {
        $file = $this->createFileMock([], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($this->defaultRegex()));

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testRunRegexCleanerReturnsFailureForEmptyRegex(): void
    {
        $line = $this->createLine('Hello', 0.0, 1.0);
        $file = $this->createFileMock([$line], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections([]));

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    // First line flagging

    public function testFlagsFirstLineWhenStartTimeUnder2(): void
    {
        $line = $this->createLine('Hello world', 0.5, 1.5);
        $file = $this->createFileMock([$line], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($this->defaultRegex()));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $line->getCleanerData()->getRegexMatches());
    }

    public function testDoesNotFlagFirstLineWhenStartTimeAtOrAbove2(): void
    {
        $line = $this->createLine('Hello world', 2.0, 3.0);
        $file = $this->createFileMock([$line], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($this->defaultRegex()));

        $this->assertTrue($result->isSuccess());
        // 0 matches becomes -1 (distinguishes "clean" from "not evaluated")
        $this->assertSame(-1, $line->getCleanerData()->getRegexMatches());
    }

    /**
     * The two tests above pin the default 2-second grace. These prove the window moves.
     * It is the same suspicion the detector then weighs, so widening it makes an early
     * opening line that much easier to condemn.
     */
    public function testAWiderGraceFlagsAnOpeningLineTheDefaultLetsThrough(): void
    {
        $line = $this->createLine('Hello world', 4.0, 5.0);
        $file = $this->createFileMock([$line], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($this->defaultRegex()), new SubtitleCleaningOptions(openingGraceSeconds: 5.0));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $line->getCleanerData()->getRegexMatches());
    }

    public function testAZeroGraceJudgesTheOpeningLineLikeAnyOther(): void
    {
        $line = $this->createLine('Hello world', 0.5, 1.5);
        $file = $this->createFileMock([$line], 'srt');

        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($this->defaultRegex()), new SubtitleCleaningOptions(openingGraceSeconds: 0.0));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(-1, $line->getCleanerData()->getRegexMatches(), 'no free point, so a clean opening line scores clean');
    }

    // Purge regex (punishment × 3)

    public function testPurgeRegexAppliesTriplePunishment(): void
    {
        $line = $this->createLine('Buy now at spam.com', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam\\.com/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        // Punishment 3 × 1 unique match = 3
        $this->assertSame(3, $line->getCleanerData()->getRegexMatches());
    }

    public function testPurgeRegexWithMultipleUniqueMatches(): void
    {
        $line = $this->createLine('spam eggs bacon spam', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam/ui', '/eggs/ui', '/bacon/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        // 3 unique matches × 3 punishment = 9
        $this->assertSame(9, $line->getCleanerData()->getRegexMatches());
    }

    public function testPurgeRegexDeduplicatesMatches(): void
    {
        // "spam" appears twice but should only count once
        $line = $this->createLine('spam spam spam', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $line->getCleanerData()->getRegexMatches());
    }

    public function testDisablingWebsiteRemovalChangesOnlyItsMatchingCue(): void
    {
        $loaded = SubtitleRegexProfile::fromFile(__DIR__ . '/../../../../../' . SubtitleRegexProfile::SHIPPED);
        self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
        $profile = $loaded->getValue();
        $texts = ['Visit https://example.com', 'FilthyRichFutures', 'Hello there.'];
        $scores = [];

        foreach ([true, false] as $enabled) {
            $lines = array_map(fn(string $text): SubtitleLine => $this->createLine($text, 5.0, 6.0), $texts);
            $file = $this->createFileMock($lines, 'srt');
            $options = SubtitleCleaningOptions::fromValues(['remove_websites' => $enabled]);
            self::assertTrue($this->cleaner->runRegexCleaner($file, $profile, $options)->isSuccess());
            $scores[] = array_map(static fn(SubtitleLine $line): int => $line->getCleanerData()->getRegexMatches(), $lines);
        }

        self::assertGreaterThan($scores[1][0], $scores[0][0]);
        self::assertSame(array_slice($scores[0], 1), array_slice($scores[1], 1));
    }

    // Warning regex (punishment × 1)

    public function testWarningRegexAppliesSinglePunishment(): void
    {
        $line = $this->createLine('Visit our website', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => [], 'WARNING_REGEX' => ['/website/ui'], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $line->getCleanerData()->getRegexMatches());
    }

    // Always-warn regex

    public function testAlwaysWarnRegexDoesNotAffectRegexMatches(): void
    {
        $line = $this->createLine('Some content here', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => [], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => ['/content/ui'], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        // regexMatches stays at 0 then becomes -1 (no PURGE/WARNING hits)
        $this->assertSame(-1, $line->getCleanerData()->getRegexMatches());
        $this->assertSame(1, $line->getCleanerData()->getAlwaysWarnRegexMatches());
    }

    // Whitelist regex

    public function testWhitelistRegexDoesNotAffectRegexMatches(): void
    {
        $line = $this->createLine('Normal dialogue', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => [], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => ['/dialogue/ui']];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        // regexMatches stays at 0 then becomes -1 (no PURGE/WARNING hits)
        $this->assertSame(-1, $line->getCleanerData()->getRegexMatches());
        $this->assertSame(1, $line->getCleanerData()->getWhitelistRegexMatches());
    }

    // Zero matches becomes -1

    public function testZeroMatchesIsSetToNegativeOne(): void
    {
        $line = $this->createLine('Clean text', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/nonexistent/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(-1, $line->getCleanerData()->getRegexMatches());
    }

    // ASS extension strips ASS tags

    public function testAssExtensionStripsAssTagsBeforeMatching(): void
    {
        // In ASS mode, {\an8} is stripped before regex matching
        $line = $this->createLine('{\\an8}spam content', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'ass');

        $regex = ['PURGE_REGEX' => ['/spam/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $line->getCleanerData()->getRegexMatches());
    }

    // Multi-line handling

    public function testProcessesMultipleLinesIndependently(): void
    {
        $line1 = $this->createLine('spam ad', 5.0, 6.0);
        $line2 = $this->createLine('clean text', 7.0, 8.0);
        $file = $this->createFileMock([$line1, $line2], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $line1->getCleanerData()->getRegexMatches());
        $this->assertSame(-1, $line2->getCleanerData()->getRegexMatches());
    }

    // Newline collapsing

    public function testCollapsesNewlinesForMatching(): void
    {
        // "spam\ncontent" should be matched as "spam content"
        $line = $this->createLine("spam\ncontent", 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam content/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $line->getCleanerData()->getRegexMatches());
    }

    // Helpers

    private function createLine(string $text, float $startTime, float $endTime): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime($startTime);
        $line->setEndTime($endTime);
        return $line;
    }

    /**
     * @param SubtitleLine[] $lines
     * @return SubtitleFile&MockObject
     */
    private function createFileMock(array $lines, string $extension): SubtitleFile
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getLines')->willReturn($lines);
        $file->method('getExtension')->willReturn($extension);
        return $file;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function defaultRegex(): array
    {
        return [
            'PURGE_REGEX'       => [],
            'WARNING_REGEX'     => [],
            'ALWAYS_WARN_REGEX' => [],
            'WHITELIST_REGEX'   => [],
        ];
    }

    /**
     * De-duplication is case-INSENSITIVE: one advertiser's name in three casings inside one
     * cue is one match, and the purge score is `punishment x count`.
     *
     * `testPurgeRegexDeduplicatesMatches` above repeats one casing, which the
     * `strtolower()`-less mutant also collapses. The regex is matched case-insensitively,
     * so the three hits are byte-identical. Mixed casing is what separates them.
     */
    public function testRepeatedMatchesInDifferentCasesCountOnce(): void
    {
        $line = $this->createLine('Spam spam SPAM', 5.0, 6.0);
        $file = $this->createFileMock([$line], 'srt');

        $regex = ['PURGE_REGEX' => ['/spam/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($file, SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $line->getCleanerData()->getRegexMatches());
    }

    /**
     * ASS override tags are stripped before matching, and ONLY for `.ass`, in an SRT cue
     * braces are text.
     *
     * `testAssExtensionStripsAssTagsBeforeMatching` puts the pattern in the TEXT, so it
     * matches whether or not the tag was stripped; putting the pattern INSIDE the tag is
     * what makes the assertion about the stripping.
     */
    public function testAssTagContentsAreInvisibleToTheRegexButSrtBracesAreNot(): void
    {
        $regex = ['PURGE_REGEX' => ['/an8/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];

        $assLine = $this->createLine('{\\an8}clean content', 5.0, 6.0);
        /** @phpstan-ignore argument.type */
        $ass = $this->cleaner->runRegexCleaner($this->createFileMock([$assLine], 'ass'), SubtitleRegexProfile::fromSections($regex));
        $this->assertTrue($ass->isSuccess());
        $this->assertSame(-1, $assLine->getCleanerData()->getRegexMatches());

        $srtLine = $this->createLine('{\\an8}clean content', 5.0, 6.0);
        /** @phpstan-ignore argument.type */
        $srt = $this->cleaner->runRegexCleaner($this->createFileMock([$srtLine], 'srt'), SubtitleRegexProfile::fromSections($regex));
        $this->assertTrue($srt->isSuccess());
        $this->assertSame(3, $srtLine->getCleanerData()->getRegexMatches());
    }

    /**
     * A cue wrapped mid-word is rejoined WITHOUT a space, so a pattern spelling the whole
     * hyphenated word still matches; an ordinary wrap keeps its space.
     */
    public function testAHyphenatedWrapIsRejoinedWithoutASpace(): void
    {
        $hyphenated = $this->createLine("sub-\ntitles dot com", 5.0, 6.0);
        $regex = ['PURGE_REGEX' => ['/sub-titles/ui'], 'WARNING_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WHITELIST_REGEX' => []];
        /** @phpstan-ignore argument.type */
        $result = $this->cleaner->runRegexCleaner($this->createFileMock([$hyphenated], 'srt'), SubtitleRegexProfile::fromSections($regex));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $hyphenated->getCleanerData()->getRegexMatches());
    }
}
