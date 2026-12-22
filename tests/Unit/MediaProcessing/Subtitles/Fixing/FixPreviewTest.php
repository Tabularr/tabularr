<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SrtReaderEdgeCases;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Fix preview against the Fix Subtitle Files task on the same text and options.
 *
 * The task runs for real with its output held for review, so it writes the fixed bytes to a
 * staged copy and leaves the source alone. The preview's After text must equal those bytes,
 * and every changed group must name a reason.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixPreviewTest extends TestCase
{
    use BuildsHardLinkGuard;
    use CreatesTemporaryDirectories;

    /** The CLI's defaults, which run every step these tests name a reason for. */
    private const array ONE_LINE = [...FixBuiltInPresets::ONE_LINE_RESHAPE, 'clean_first' => false];

    /** An ad the cleaner removes, and a cue that keeps the subtitle from being all ads. */
    private const string AD_CUE = "1\n00:00:00,500 --> 00:00:02,000\nSubtitles by www.OpenSubtitles.org\n\n";

    private string $dir = '';
    private FixPreviewFactory $fixture;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('fix-preview');
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $this->fixture = new FixPreviewFactory($config, self::createStub(DisplayUtils::class));
    }

    /**
     * View and Edit Subtitles fixes a staged output and a trash copy by the format before the ending
     * their waiting or trashed name adds, a WebVTT file read as an SRT copy of its cues.
     */
    public function testAStagedOrTrashedFileIsFixedAsItsOwnFormat(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello there.\n";
        foreach ([
            ['/media/Show/.tmp/.Show.a1b2c3d4.en.srt.tabularr-part', "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n"],
            ['/media/Show/.tmp/.Show.a1b2c3d4.en.vtt.tabularr-part', $vtt],
            ['/media/.trash/Show/Show.en.vtt.trashed', $vtt],
        ] as [$name, $text]) {
            self::assertSame(1, $this->preview($text, $name, self::ONE_LINE)['before']->count(), $name);
        }
    }

    /**
     * With Clean First on, the clean reads the WebVTT file's SRT copy under the file's own name with
     * `srt` in place of `vtt`, so a staged or trashed WebVTT file is cleaned as an SRT file, not refused
     * for the ending its name adds.
     */
    public function testAStagedOrTrashedWebVttFileIsCleanedFirst(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello there.\n\n00:00:03.000 --> 00:00:04.000\nSubtitles by www.OpenSubtitles.org\n";
        foreach (['/media/Show/.tmp/.Show.a1b2c3d4.en.vtt.tabularr-part', '/media/.trash/Show/Show.en.vtt.trashed'] as $name) {
            $result = $this->fixture->preview->fromText($vtt, $name, [...self::ONE_LINE, 'clean_first' => true]);

            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
        }
    }

    /**
     * A preview for an MP4 track removes the overlaps Fix Embedded Subtitles removes there: the
     * sound description moved to the top joins its dialogue, and the row names the step.
     */
    public function testAPreviewWithoutOverlapsMergesTheCuesAndNamesTheStep(): void
    {
        $text = "1\n00:00:14,623 --> 00:00:16,625\nIN NINE YEARS OF MIKING YOU.\n[phone rings]\n\n"
            . "2\n00:00:16,668 --> 00:00:18,515\nI'LL GET IT.\n\n";

        $overlapping = $this->fixture->preview->fromText($text, 'Show_track0_[en].srt', FixBuiltInPresets::ONE_LINE_RESHAPE)->getValue();
        $result = $this->fixture->preview->fromText($text, 'Show_track0_[en].srt', FixBuiltInPresets::ONE_LINE_RESHAPE, true);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $preview = $result->getValue();

        self::assertCount(3, $overlapping['after']->cues, 'without the flag the description is its own cue');
        self::assertCount(2, $preview['after']->cues);
        self::assertSame("[phone rings]\nIN NINE YEARS OF MIKING YOU.", $preview['after']->cues[0]->text);
        $group = $preview['groups'][0];
        self::assertContains(FixReason::OverlapsRemoved, $group->reasons);
        self::assertSame([FixChangeKind::Rewritten], $group->kinds, 'one cue went in and one came out, with its lines reordered');
    }

    /** Two source cues on screen together become one row, which the preview counts as merged. */
    public function testOverlapRemovalOfTwoSourceCuesIsAMerge(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:03,000\nDialogue here.\n\n"
            . "2\n00:00:01,000 --> 00:00:03,000\n{\\an8}[Phone rings]\n\n"
            . "3\n00:00:05,000 --> 00:00:07,000\nNext.\n\n";

        $preview = $this->fixture->preview->fromText($text, 'Show_track0_[en].srt', [], true)->getValue();

        $group = $preview['groups'][0];
        self::assertSame([0, 1], $group->before);
        self::assertSame([0], $group->after);
        self::assertSame([FixReason::OverlapsRemoved], $group->reasons);
        self::assertSame([FixChangeKind::Merged], $group->kinds);
    }

    /** @return iterable<string, array{string, array<string, bool>}> */
    public static function fixturesAndProfiles(): iterable
    {
        $profiles = [
            'defaults' => ['clean_first' => false],
            'shorten-long-duration' => ['clean_first' => false, 'shorten_long_duration' => true],
            'only-merge-duplicate' => ['clean_first' => false, 'only_merge_duplicate' => true],
            'everything-on' => [
                'clean_first' => false,
                'equals_to_notes' => true,
                'remove_chinese_characters' => true,
                'parenthesis_to_sdh' => true,
                'italics_to_sdh' => true,
                'remove_translator_notes' => true,
                'shorten_long_duration' => true,
            ],
            'cleaned' => ['clean_first' => true],
            // The reshaping steps the standard defaults leave off.
            'prefer-one-line' => [...array_filter(FixBuiltInPresets::ONE_LINE_RESHAPE, 'is_bool'), 'clean_first' => false],
        ];
        foreach (SubFixerGoldenTest::fixtures() as $fixture) {
            foreach ($profiles as $name => $options) {
                yield $fixture . ' ' . $name => [$fixture, $options];
            }
        }
    }

    /** @param array<string, bool> $options */
    #[DataProvider('fixturesAndProfiles')]
    public function testAfterTextEqualsTheBytesTheTaskWrites(string $fixture, array $options): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath($fixture));

        $preview = $this->preview($source, $fixture, $options);
        $staged = $this->runTask($source, $fixture, $options);

        if ($staged === null) {
            self::assertFalse($preview['wouldWrite'], 'The task found nothing to write for ' . $fixture);
            self::assertSame([], array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->changed), 'A file the task leaves as it is shows no change.');
        } else {
            self::assertTrue($preview['wouldWrite']);
            self::assertSame($staged, $preview['afterText'], 'The preview differs from the bytes the task wrote for ' . $fixture);
        }
    }

    /** @param array<string, bool> $options */
    #[DataProvider('fixturesAndProfiles')]
    public function testEveryChangeNamesAReasonAndEveryCueBelongsToOneGroup(string $fixture, array $options): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath($fixture));

        $preview = $this->preview($source, $fixture, $options);

        self::assertCoversEveryCue($preview['groups'], $preview['before'], $preview['after']);
        $changed = 0;
        foreach ($preview['groups'] as $group) {
            if (!$group->changed) {
                self::assertCount(1, $group->before);
                self::assertCount(1, $group->after);
                self::assertSame([], $group->reasons);
                continue;
            }
            $changed++;
            self::assertNotSame([], $group->reasons, 'A changed group has no reason: ' . json_encode([$group->before, $group->after]));
            self::assertNotContains(FixReason::Unparsed, $group->reasons, 'SubFixer reads every fixture cue.');
            self::assertNotSame([], $group->kinds);
        }
        if ($changed > 0) {
            self::assertTrue($preview['wouldWrite']);
        }
    }

    /**
     * The cue table and SubFixer both read `# … #` as written, so the cue is matched by its
     * text, and the conversion to notes is SubFixer's own change.
     */
    public function testAHashWrappedCueIsMatchedByItsText(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('02-music.srt'));

        $preview = $this->preview($source, '02-music.srt', ['clean_first' => false, 'other_lyric_markers' => true]);

        self::assertSame(0, $preview['timeAligned']);
        $whistle = array_values(array_filter(
            $preview['groups'],
            static fn(FixPreviewGroup $group): bool => $group->before === [6],
        ));
        self::assertCount(1, $whistle);
        self::assertSame([6], $whistle[0]->after);
        self::assertContains(FixReason::OtherLyricMarkers, $whistle[0]->reasons);
    }

    /** A lyric moved to the top and lowered again names neither placement step. */
    public function testAStepALaterStepUndidIsNotAReason(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('02-music.srt'));

        $preview = $this->preview($source, '02-music.srt', self::ONE_LINE);

        $first = $preview['groups'][0];
        self::assertSame([0], $first->before);
        self::assertStringNotContainsString('{\an8}', $preview['after']->cues[0]->markup);
        self::assertNotContains(FixReason::LyricsMovedUp, $first->reasons);
        self::assertNotContains(FixReason::UncrowdedLowered, $first->reasons);
        self::assertContains(FixReason::LyricsSeparated, $first->reasons);
    }

    /** The adjacent ad and the adjacent cue with an ad-like score are both removed as cleaned. */
    public function testACleanedAdIsAGroupWithNoAfterCue(): void
    {
        $source = self::AD_CUE . self::renumbered((string) file_get_contents(SubFixerGoldenTest::inputPath('05-too-fast.srt')), 1);

        $preview = $this->preview($source, 'episode.srt', ['clean_first' => true]);
        $staged = $this->runTask($source, 'episode.srt', ['clean_first' => true]);

        self::assertSame($staged, $preview['afterText']);
        $first = $preview['groups'][0];
        self::assertSame([0], $first->before);
        self::assertSame([], $first->after);
        self::assertSame([FixReason::Cleaned], $first->reasons);
        self::assertSame([FixChangeKind::Cleaned], $first->kinds);
        self::assertSame(1, $preview['kindCounts']['cleaned'] ?? 0);
    }

    public function testALongLineSplitsIntoTwoAfterCuesFromOneBeforeCue(): void
    {
        $long = "I've read every page of that log since I was nine years old, and there is no entry forty-one, there never was.";
        $source = "1\n00:15:20,000 --> 00:15:26,400\n" . $long . "\n\n"
            . "2\n00:15:40,500 --> 00:15:43,000\nWho's there?\n\n";

        $preview = $this->preview($source, 'episode.srt', self::ONE_LINE);

        $split = $preview['groups'][0];
        self::assertSame([0], $split->before);
        self::assertCount(2, $split->after);
        self::assertContains(FixReason::LongLinesSplit, $split->reasons);
        self::assertContains(FixChangeKind::Split, $split->kinds);
    }

    /** Merge fast lines joins two cues and Split Long Cues puts them back as they were. */
    public function testAMergeALaterSplitUndidIsNoChange(): void
    {
        $source = "1\n00:06:18,856 --> 00:06:21,772\nAND THE RADIO STAYS OFF IN THE OFFICE.\n\n"
            . "2\n00:06:21,816 --> 00:06:24,182\nYOU NEVER SEE THIS ONE\nAT ALL BECAUSE WE'RE AT HOME,\n\n"
            . "3\n00:06:24,207 --> 00:06:26,230\nNOT A LOUDER STADIUM ROCK AND ROLL GIG, SO--\n\n"
            . "4\n00:06:26,255 --> 00:06:28,500\nRIGHT.\n\n";

        $preview = $this->preview($source, 'episode.srt', self::ONE_LINE);

        $pair = array_values(array_filter(
            $preview['groups'],
            static fn(FixPreviewGroup $group): bool => $group->before === [1, 2],
        ));
        self::assertCount(1, $pair);
        self::assertSame([1, 2], $pair[0]->after);
        self::assertFalse($pair[0]->changed);
        self::assertSame([], $pair[0]->reasons);
    }

    public function testTwoFastLinesMergeIntoOneAfterCue(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('05-too-fast.srt'));

        $preview = $this->preview($source, '05-too-fast.srt', self::ONE_LINE);

        $merge = array_values(array_filter(
            $preview['groups'],
            static fn(FixPreviewGroup $group): bool => $group->before === [2, 3],
        ));
        self::assertCount(1, $merge);
        self::assertSame([2], $merge[0]->after);
        self::assertContains(FixReason::FastLinesMerged, $merge[0]->reasons);
        self::assertContains(FixChangeKind::Merged, $merge[0]->kinds);
        self::assertSame(
            "- That is what I keep telling everyone.\n- Take your time. Nobody is rushing you.",
            $preview['after']->cues[2]->markup,
        );
    }

    public function testThreeRepeatedCuesMergeIntoOne(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('05-too-fast.srt'));

        $preview = $this->preview($source, '05-too-fast.srt', self::ONE_LINE);

        $merge = array_values(array_filter(
            $preview['groups'],
            static fn(FixPreviewGroup $group): bool => $group->before === [4, 5, 6],
        ));
        self::assertCount(1, $merge);
        self::assertSame([3], $merge[0]->after);
        self::assertSame([FixReason::DuplicatesMerged], $merge[0]->reasons);
    }

    public function testAnSdhSeparationNamesBothOptionsThatShapedIt(): void
    {
        $source = "1\n00:15:31,200 --> 00:15:34,000\n[door creaks] Who's there?\n\n"
            . "2\n00:15:40,500 --> 00:15:43,000\nNobody at all.\n\n";

        $preview = $this->preview($source, 'episode.srt', self::ONE_LINE);

        $group = $preview['groups'][0];
        self::assertSame([0], $group->before);
        self::assertCount(2, $group->after);
        self::assertContains(FixReason::SdhSeparated, $group->reasons);
        self::assertContains(FixReason::SdhMovedUp, $group->reasons);
        self::assertStringStartsWith('{\an8}[', $preview['after']->cues[$group->after[0]]->markup);
    }

    /**
     * The task refuses to write a subtitle the fix leaves with no cue, as Restyle Punctuation and
     * Capitals leaves a cue of a smiley alone.
     */
    public function testASubtitleTheTaskRefusesPreviewsAsRefused(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\n:)\n";

        $preview = $this->preview($source, 'episode.srt', ['clean_first' => false, 'restyle_text' => true]);

        self::assertSame(FixPreview::REFUSED_EMPTY, $preview['refused']);
        self::assertFalse($preview['wouldWrite']);
        self::assertSame($source, $preview['afterText']);
        self::assertSame([], $preview['groups']);
        self::assertSame($preview['before'], $preview['after']);
    }

    /** A fix that keeps less than half the cues of a longer subtitle is refused, and names the count. */
    public function testAFixThatCollapsesTheSubtitlePreviewsAsRefused(): void
    {
        $source = self::cues(5, 'Line %d') . self::cues(7, ':)', 6);

        $preview = $this->preview($source, 'episode.srt', ['clean_first' => false, 'restyle_text' => true]);

        self::assertSame('The fix would keep 5 of 12 cues.', $preview['refused']);
        self::assertFalse($preview['wouldWrite']);
        self::assertSame($source, $preview['afterText']);
    }

    /** $count cues numbered from $first, a minute apart, each $text with its number put in for `%d`. */
    private static function cues(int $count, string $text, int $first = 1): string
    {
        $out = '';
        for ($n = $first; $n < $first + $count; $n++) {
            $out .= sprintf("%d
00:%02d:01,000 --> 00:%02d:02,500
%s

", $n, $n, $n, str_replace('%d', (string) $n, $text));
        }

        return $out;
    }

    /** A subtitle of one cue is fixed like any other, such as a forced subtitle of one sign. */
    public function testASubtitleOfOneCueIsFixed(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:01,300\nOnly one line.\n";

        $preview = $this->preview($source, 'episode.en.forced.srt', ['clean_first' => false, 'extend_short_lines' => true]);

        self::assertSame('', $preview['refused']);
        self::assertTrue($preview['wouldWrite']);
        self::assertStringContainsString("00:00:01,000 --> 00:00:02,000\nOnly one line.", $preview['afterText']);
    }

    /**
     * The defaults leave correct text as it was written: the curly quotes, the spaced ellipsis,
     * the doubled spaces, and the lowercase start of a sentence all stay. Restyle Punctuation
     * and Capitals rewrites them, and names itself as the reason.
     */
    public function testTheDefaultsLeaveTheTextAsWrittenAndTheRestyleRewritesIt(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:04,000\n\u{201C}Hello there\u{201D} . . .  he said.\n\n"
            . "2\n00:00:05,000 --> 00:00:08,000\nwell,  that is it.\n\n";

        $defaults = $this->preview($source, 'episode.en.srt', ['clean_first' => false]);
        $restyled = $this->preview($source, 'episode.en.srt', ['clean_first' => false, 'restyle_text' => true]);

        self::assertSame($source, $defaults['afterText']);
        self::assertFalse($defaults['wouldWrite']);
        self::assertNotSame($source, $restyled['afterText']);
        self::assertContains(FixReason::TextRestyled, array_merge(...array_map(static fn(FixPreviewGroup $group): array => $group->reasons, $restyled['groups'])));
    }

    /**
     * Repair Text Errors keeps the closing bracket of a sound description that has a stray
     * opening bracket typed before it, as cue 407 of the Last Hit subtitle a user fixed had,
     * and takes the stray bracket away, under the defaults where Restyle Punctuation and Capitals
     * is off and nothing balances a bracket afterwards.
     */
    public function testRepairTextErrorsKeepsTheClosingBracketAStrayOpeningBracketStandsBefore(): void
    {
        $source = "407\n00:21:44,227 --> 00:21:46,900\n[tense orchestral music[]\n\n"
            . "408\n00:21:47,500 --> 00:21:49,800\nYou'll never walk away from this.\n\n";

        $preview = $this->preview($source, 'Last Hit (2026).en.sdh.srt', ['clean_first' => false]);

        self::assertStringContainsString("00:21:44,227 --> 00:21:46,900\n[tense orchestral music]\n", $preview['afterText']);
        self::assertContains(FixReason::TextNormalized, array_merge(...array_map(static fn(FixPreviewGroup $group): array => $group->reasons, $preview['groups'])));
    }

    /**
     * Removing a smiley never takes the closing parenthesis of a sound description with it, as
     * the smiley rule of Restyle Punctuation and Capitals would in (laughs :).
     */
    public function testTheSmileyRuleNeverLeavesAParenthesisOpen(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nThat's great (laughs :)\n\n"
            . "2\n00:00:04,000 --> 00:00:06,000\nThat's great :)\n\n";

        $preview = $this->preview($source, 'episode.en.srt', ['clean_first' => false, 'restyle_text' => true]);

        self::assertStringContainsString("That's great (laughs :)\n", $preview['afterText']);
        self::assertStringContainsString("00:00:04,000 --> 00:00:06,000\nThat's great\n", $preview['afterText']);
    }

    /** The language gate skips the clean alone, and the fix still runs. */
    public function testASkippedCleanStillFixes(): void
    {
        $source = self::AD_CUE . self::renumbered((string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt')), 1);

        $options = ['clean_first' => true, 'restyle_text' => true];
        $preview = $this->preview($source, 'episode.fr.srt', $options);

        self::assertNotSame('', $preview['cleanSkipped']);
        self::assertTrue($preview['wouldWrite']);
        self::assertStringContainsString('OpenSubtitles', $preview['afterText']);
        self::assertSame($this->runTask($source, 'episode.fr.srt', $options), $preview['afterText']);
    }

    /**
     * A cue the clean only corrected keeps its Before cue, and its group names the clean. A
     * lone `¶` becomes `♪`, which SubFixer then removes as empty, so that group has a Before
     * cue and no After cue.
     */
    public function testACorrectedCueKeepsItsBeforeCueAndNamesTheClean(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\n¶ Row, row, row your boat ¶\n\n"
            . "2\n00:00:04,000 --> 00:00:06,000\n¶\n\n"
            . "3\n00:00:07,000 --> 00:00:09,000\nA normal dialogue line.\n\n"
            . "4\n00:00:10,000 --> 00:00:12,000\nAnother normal dialogue line.\n\n";

        // Merge and Split Cues removes the cue of a lone note sign, which it keeps while it is off.
        $options = ['clean_first' => true, 'modify_lines' => true];
        $preview = $this->preview($source, 'episode.en.srt', $options);

        self::assertSame($this->runTask($source, 'episode.en.srt', $options), $preview['afterText']);
        self::assertCoversEveryCue($preview['groups'], $preview['before'], $preview['after']);
        foreach ($preview['groups'] as $group) {
            self::assertNotSame([[], []], [$group->before, $group->after], 'Every group holds a cue.');
        }
        $byBefore = [];
        foreach ($preview['groups'] as $group) {
            foreach ($group->before as $offset) {
                $byBefore[$offset] = $group;
            }
        }
        self::assertSame([0], $byBefore[0]->after);
        self::assertStringContainsString('♪', $preview['after']->cues[0]->text);
        self::assertContains(FixReason::Cleaned, $byBefore[0]->reasons);
        self::assertContains(FixChangeKind::Rewritten, $byBefore[0]->kinds);
        self::assertNotContains(FixChangeKind::Cleaned, $byBefore[0]->kinds);
        self::assertSame([], $byBefore[1]->after);
        self::assertContains(FixReason::Cleaned, $byBefore[1]->reasons);
        self::assertContains(FixReason::EmptyRemoved, $byBefore[1]->reasons);
        self::assertNotContains(FixReason::Unparsed, $byBefore[1]->reasons);
    }

    /**
     * The clean removes a malformed timing line from a cue before the fix measures its lines, so
     * Fix Subtitles proposes no wrap for it and names the clean as its one reason.
     */
    public function testAMalformedTimingLineIsCleanedAndNotWrapped(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nWhere were you last night?\n\n"
            . "2\n00:00:04,000 --> 00:00:07,000\nWe waited by the river ? 412 00:31: 00:31:07,250 ?And then the boat came back for us ?\n\n"
            . "3\n00:00:08,000 --> 00:00:10,000\nI was at home.\n\n";

        $preview = $this->preview($source, 'episode.en.srt', ['clean_first' => true, 'break_long_lines' => true]);

        self::assertSame('We waited by the river ? ?And then the boat came back for us ?', $preview['after']->cues[1]->text);
        $changed = array_values(array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->changed));
        self::assertCount(1, $changed);
        self::assertSame([1], $changed[0]->before);
        self::assertSame([FixReason::Cleaned], $changed[0]->reasons);
    }

    /** Both parsers read a time with no hours, as WebVTT writes it, so the cue is matched by its text. */
    public function testACueWithNoHoursIsReadByBothParsers(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nThe first line.\n\n"
            . "2\n00:05,000 --> 00:07,000\nA time with no hours.\n\n"
            . "3\n00:00:10,000 --> 00:00:12,000\nThe last line.\n\n";

        $preview = $this->preview($source, 'episode.srt', ['clean_first' => false]);

        self::assertSame(3, $preview['before']->count());
        self::assertSame(3, $preview['after']->count());
        self::assertSame('A time with no hours.', $preview['after']->cues[1]->text);
        self::assertSame(5000, $preview['after']->cues[1]->startMs);
        self::assertSame(0, $preview['timeAligned']);
        self::assertSame([], self::unreadGroups($preview['groups']));
    }

    /**
     * A Before cue no parsed cue matches is listed as unreadable. A cue of no length whose
     * blank row the cue table drops has neither the same text nor any overlap to match by.
     */
    public function testABeforeCueNoParsedCueMatchesIsListedAsUnreadable(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nThe first line.\n\n"
            . "2\n00:00:05,000 --> 00:00:05,000\nOne row.\n\nAnother row.\n\n"
            . "3\n00:00:10,000 --> 00:00:12,000\nThe last line.\n\n";

        $preview = $this->preview($source, 'episode.srt', ['clean_first' => false]);

        $unread = self::unreadGroups($preview['groups']);
        self::assertCount(1, $unread);
        self::assertSame([1], $unread[0]->before);
        self::assertSame([], $unread[0]->after);
        self::assertSame([FixChangeKind::Removed], $unread[0]->kinds);
    }

    /** @return array<string, array{string, bool}> */
    public static function readerEdgeCasesWithAndWithoutTheClean(): array
    {
        $cases = [];
        foreach (SrtReaderEdgeCases::cases() as $name => [$source]) {
            $cases[$name . ', clean off'] = [$source, false];
            $cases[$name . ', clean on'] = [$source, true];
        }

        return $cases;
    }

    /**
     * The preview's After text is the task's output on every reader edge case, in UTF-8 where the
     * task writes a UTF-16 or UTF-32 file back in its own encoding, and no cue is unreadable.
     */
    #[DataProvider('readerEdgeCasesWithAndWithoutTheClean')]
    public function testAReaderEdgeCasePreviewsAsTheTaskWritesIt(string $source, bool $clean): void
    {
        $preview = $this->preview($source, 'episode.srt', ['clean_first' => $clean]);
        $staged = $this->runTask($source, 'episode.srt', ['clean_first' => $clean]);

        if ($staged === null) {
            self::assertFalse($preview['wouldWrite']);
            self::assertSame([], array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->changed), 'A file the task leaves as it is shows no change.');
        } else {
            self::assertSame($staged, SubtitleLayout::of($source)->bytesFor($preview['afterText']));
        }
        self::assertSame([], self::unreadGroups($preview['groups']));
    }

    /**
     * @param list<FixPreviewGroup> $groups
     * @return list<FixPreviewGroup>
     */
    private static function unreadGroups(array $groups): array
    {
        return array_values(array_filter(
            $groups,
            static fn(FixPreviewGroup $group): bool => in_array(FixReason::Unparsed, $group->reasons, true),
        ));
    }

    /** A legacy byte beside UTF-8 text is converted the same way by both parsers and the task. */
    public function testAMixedEncodingSubtitleMatchesTheTaskAndAlignsByText(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nCaf\xE9 is open until nine tonight.\n\n"
            . "2\n00:00:04,000 --> 00:00:06,000\nThe cr\u{E8}me br\u{FB}l\u{E9}e is gone.\n\n"
            . "3\n00:00:07,000 --> 00:00:09,000\nNa\xEFve question, I know.\n\n";

        foreach ([true, false] as $clean) {
            $preview = $this->preview($source, 'episode.srt', ['clean_first' => $clean]);

            self::assertSame($this->runTask($source, 'episode.srt', ['clean_first' => $clean]), $preview['afterText']);
            self::assertSame(0, $preview['timeAligned']);
            self::assertTrue(mb_check_encoding($preview['afterText'], 'UTF-8'));
        }
    }

    /**
     * A fix changes only what it repairs, so a file that opened with a byte order mark and used
     * Windows line endings keeps both, in the preview and in the bytes the task writes.
     */
    public function testAFixKeepsTheByteOrderMarkAndTheLineEndingsOfTheOriginal(): void
    {
        $source = "\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:05,000\r\n"
            . "The young men and women who fall there are called fragments, and are assaulted by grotesque black knights.\r\n\r\n"
            . "2\r\n00:00:06,000 --> 00:00:08,000\r\nWe have to go.\r\n\r\n";

        foreach ([true, false] as $clean) {
            $preview = $this->preview($source, 'episode.en.srt', ['clean_first' => $clean]);
            $staged = $this->runTask($source, 'episode.en.srt', ['clean_first' => $clean]);

            self::assertTrue($preview['wouldWrite']);
            self::assertNotNull($staged);
            self::assertSame($staged, $preview['afterText']);
            self::assertStringStartsWith("\xEF\xBB\xBF1\r\n", $staged);
            self::assertSame(substr_count($staged, "\n"), substr_count($staged, "\r\n"), 'Every line ends as the original\'s did.');
            self::assertStringContainsString("called fragments,\r\nand are assaulted", $staged);
        }
    }

    /**
     * A fix writes a UTF-16 or UTF-32 file back in its own encoding, so a fix that changes no cue
     * of one leaves it as it is, as it leaves the same text in UTF-8, although the blank lines and
     * cue numbers the fixer writes differ from the file's.
     */
    public function testAFixThatChangesNoCueLeavesAUnicodeFileAsItLeavesItsUtf8Twin(): void
    {
        $text = "7\n00:00:01,000 --> 00:00:03,000\nWhere did he go?\n\n\n\n9\n00:00:04,000 --> 00:00:06,000\nI do not know.\n\n";
        foreach ([false, true] as $clean) {
            self::assertNull($this->runTask($text, 'episode.en.srt', ['clean_first' => $clean]), 'The fix changes no cue of the UTF-8 file.');

            foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF", 'UTF-32LE' => "\xFF\xFE\x00\x00", 'UTF-16LE with no mark' => ''] as $name => $mark) {
                $source = $mark . mb_convert_encoding($text, explode(' ', $name)[0], 'UTF-8');
                $label = $name . ($clean ? ', clean on' : ', clean off');

                self::assertNull($this->runTask($source, 'episode.en.srt', ['clean_first' => $clean]), $label);
                self::assertFalse($this->preview($source, 'episode.en.srt', ['clean_first' => $clean])['wouldWrite'], $label);
            }
        }
    }

    public function testAFileThatIsNotSrtIsRefused(): void
    {
        $result = $this->fixture->preview->fromText("[Script Info]\n", 'episode.ass', []);

        self::assertTrue($result->isFailure());
        self::assertSame(FixPreview::NOT_SRT_OR_WEBVTT, $result->getMessage());
    }

    /**
     * A WebVTT file of the task's own kind: a header line with words after it, a NOTE and a STYLE
     * block above the first cue, identifiers, cue settings, a voice tag, a character reference, a
     * NOTE between two cues, a long line, a cue of a moment, and the same line twice.
     */
    private const string WEBVTT = "WEBVTT - Harbor test\n\n"
        . "NOTE Written for this test.\n\n"
        . "STYLE\n::cue { color: yellow }\n\n"
        . "1\n00:00:01.000 --> 00:00:03.500 align:start line:10%\n"
        . "The keeper lit the lamp at the top of the stair before the fog came in from the quay.\n\n"
        . "00:00:04.000 --> 00:00:04.300\nok\n\n"
        . "bell\n00:00:05.000 --> 00:00:07.000 position:20%\n<v Joe>Rope &amp; bell</v>\n\n"
        . "NOTE Between the cues.\n\n"
        . "00:00:08.000 --> 00:00:10.000\nthe boats came in\n\n"
        . "00:00:10.000 --> 00:00:12.000\nthe boats came in\n\n"
        . "00:00:13.000 --> 00:00:15.000 align:end\n- Where?\n- At the quay.\n";

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function webVttFilesAndOptions(): iterable
    {
        $layouts = [
            'as written' => self::WEBVTT,
            'a byte order mark and Windows line endings' => "\u{FEFF}" . str_replace("\n", "\r\n", self::WEBVTT),
            'no header' => substr(self::WEBVTT, strlen("WEBVTT - Harbor test\n\n")),
            'nothing to fix' => "WEBVTT\n\n00:00:01.000 --> 00:00:03.000 align:start\nHello there.\n\n00:00:05.000 --> 00:00:07.000\nGood night.\n",
        ];
        $profiles = [
            'defaults' => ['clean_first' => false],
            'one line' => self::ONE_LINE,
            'cleaned' => ['clean_first' => true],
            'everything on' => ['clean_first' => true, 'shorten_long_duration' => true, 'parenthesis_to_sdh' => true, 'remove_translator_notes' => true],
        ];
        foreach ($layouts as $layout => $text) {
            foreach ($profiles as $profile => $options) {
                yield $layout . ', ' . $profile => [$text, $options];
            }
        }
    }

    /**
     * The Fix step previews a WebVTT file as Fix Subtitle Files fixes it: the cues as an SRT copy,
     * written back as WebVTT with the header, the notes, and the cue settings the task keeps, in the
     * file's own byte order mark and line endings.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('webVttFilesAndOptions')]
    public function testAWebVttFilePreviewsAsTheTaskWritesIt(string $source, array $options): void
    {
        $preview = $this->preview($source, 'harbor.en.vtt', $options);
        $staged = $this->runTask($source, 'harbor.en.vtt', $options);

        if ($staged === null) {
            self::assertFalse($preview['wouldWrite'], 'The task found nothing to write.');
            self::assertSame([], array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->changed), 'A file the task leaves as it is shows no change.');

            return;
        }
        self::assertTrue($preview['wouldWrite']);
        self::assertSame($staged, $preview['afterText']);
        self::assertStringStartsWith(str_starts_with($source, "\u{FEFF}") ? "\u{FEFF}WEBVTT" : 'WEBVTT', $preview['afterText']);
        self::assertCoversEveryCue($preview['groups'], $preview['before'], $preview['after']);
    }

    /** A cue a person edited in a WebVTT file keeps the person's text, and the task writes what the preview shows. */
    public function testAnEditedCueOfAWebVttFileIsWrittenAsThePreviewShowsIt(): void
    {
        $before = $this->preview(self::WEBVTT, 'harbor.en.vtt', self::ONE_LINE)['before'];
        $edited = CueHolds::identity($before->cues[2]);
        $holds = new CueHolds([$edited => 'Rope & bell, said Joe']);

        $result = $this->fixture->preview->fromText(self::WEBVTT, 'harbor.en.vtt', self::ONE_LINE, false, $holds);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $preview = $result->getValue();

        self::assertStringContainsString("bell\n00:00:05.000 --> 00:00:07.000 position:20%\nRope &amp; bell, said Joe\n", $preview['afterText']);
        self::assertSame($this->runTask(self::WEBVTT, 'harbor.en.vtt', self::ONE_LINE, $holds), $preview['afterText']);
    }

    /**
     * A merge a person left out runs again without it: its cues come back as the source wrote
     * them, every other change stays, and the task writes what the preview shows.
     */
    public function testAMergeLeftOutComesBackAsTheSourceWroteIt(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('05-too-fast.srt'));
        $before = $this->preview($source, '05-too-fast.srt', self::ONE_LINE)['before'];
        $merged = [CueHolds::identity($before->cues[2]), CueHolds::identity($before->cues[3])];

        $result = $this->fixture->preview->fromText($source, '05-too-fast.srt', self::ONE_LINE, false, new CueHolds([], [$merged]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $preview = $result->getValue();

        $pair = array_values(array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->before === [2, 3]));
        self::assertCount(1, $pair, 'the two cues the merge took are one row');
        self::assertFalse($pair[0]->changed, 'a change left out is no change');
        self::assertCount(2, $pair[0]->after);
        self::assertSame('That is what I keep telling everyone.', $preview['after']->cues[$pair[0]->after[0]]->markup);
        self::assertSame(2600, $preview['after']->cues[$pair[0]->after[0]]->startMs);
        $repeats = array_values(array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->before === [4, 5, 6]));
        self::assertContains(FixReason::DuplicatesMerged, $repeats[0]->reasons, 'the other changes stay');
        self::assertCoversEveryCue($preview['groups'], $preview['before'], $preview['after']);
        self::assertSame($this->runTask($source, '05-too-fast.srt', self::ONE_LINE, new CueHolds([], [$merged])), $preview['afterText']);
    }

    /**
     * A cue a person edited keeps the person's text and times whatever the options, and a cue the
     * fix lengthened into it ends where the edited cue starts.
     */
    public function testAnEditedCueKeepsThePersonsTextAndItsNeighborEndsBeforeIt(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:01,300\nHi.\n\n"
            . "2\n00:00:01,500 --> 00:00:03,000\nan ad line\nand the dialogue\n\n"
            . "3\n00:00:09,000 --> 00:00:10,000\nLater.\n\n";
        $edited = CueHolds::identity($this->preview($source, 'episode.srt', [])['before']->cues[1]);
        $options = ['clean_first' => false, 'extend_short_lines' => true, 'modify_lines' => true, 'merge_too_fast' => true];

        $result = $this->fixture->preview->fromText($source, 'episode.srt', $options, false, new CueHolds([$edited => 'and the dialogue']));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $preview = $result->getValue();

        $cues = $preview['after']->cues;
        $kept = array_values(array_filter($cues, static fn($cue): bool => $cue->markup === 'and the dialogue'));
        self::assertCount(1, $kept);
        self::assertSame([1500, 3000], [$kept[0]->startMs, $kept[0]->endMs]);
        foreach ($cues as $cue) {
            if ($cue->startMs < 1500) {
                self::assertLessThanOrEqual(1500, $cue->endMs, 'a fixed cue never runs into a cue the person settled');
            }
        }
        $row = array_values(array_filter($preview['groups'], static fn(FixPreviewGroup $group): bool => $group->before === [1]));
        self::assertTrue($row[0]->changed);
        self::assertSame([], $row[0]->reasons, 'no rule of Fix made the edit');
        self::assertSame($this->runTask($source, 'episode.srt', $options, new CueHolds([$edited => 'and the dialogue'])), $preview['afterText']);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{before: CueList, after: CueList, afterText: string, wouldWrite: bool, refused: string, cleanSkipped: string, groups: list<FixPreviewGroup>, kindCounts: array<string, int>, timeAligned: int}
     */
    private function preview(string $source, string $name, array $options): array
    {
        $result = $this->fixture->preview->fromText($source, $name, $options);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * Run Fix Subtitle Files on a copy with its output held for review, and return the staged
     * bytes, or null when the task found nothing to write.
     *
     * @param array<string, mixed> $options
     */
    private function runTask(string $source, string $name, array $options, ?CueHolds $holds = null): ?string
    {
        $work = $this->dir . '/' . uniqid('task-', true);
        mkdir($work . '/trash', 0777, true);
        $path = $work . '/' . $name;
        file_put_contents($path, $source);
        $staged = $work . '/staged.srt';
        $admission = SubtitleFilePlanAdmissionFactory::withoutPlan();
        if ($holds !== null) {
            clearstatcache();
            $admission = SubtitleFilePlanAdmissionFactory::forPlan(SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [[
                'video_id' => 1,
                'path' => $path,
                'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)],
                'cue_edits' => $holds->edits,
                'undone_changes' => $holds->undone,
            ]]])->getValue());
        }

        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getTrashDir')->willReturn($work . '/trash');
        $logger = self::createStub(LoggerInterface::class);
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $tempPaths = self::createStub(OutputTempPathProvider::class);
        // A WebVTT file is fixed through an SRT copy of its cues, which has a path of its own.
        $tempPaths->method('forSource')->willReturnCallback(static fn(string $source, ?string $extension = null): Result => Result::successWithString($extension === 'srt' ? $work . '/working.srt' : $staged));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $task = new FixSubtitleFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            new TaskRunFileFactory(),
            $this->fixture->runner,
            new SubFixerTaskOptionsMapper(),
            $taskRunOptions,
            $installer,
            new FlatTrashPathProvider(static fn(): string => $work . '/trash'),
            FileTransferFactory::sameDevice(),
            $tempPaths,
            $this->fixture->cleaner,
            $admission,
            $this->unlinkedFileGuard(),
            $this->fixture->preview,
        );

        $result = $task->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccessOrNoOp(), $result->getMessage());
        self::assertSame($source, file_get_contents($path), 'A held run leaves the source alone.');
        if (!$result->isSuccess()) {
            return null;
        }
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        if (!is_file($staged)) {
            self::assertSame([], $outcome->stagedFiles, 'A run that stages nothing leaves no staged file.');

            return null;
        }

        return (string) file_get_contents($staged);
    }

    /**
     * @param list<FixPreviewGroup> $groups
     */
    private static function assertCoversEveryCue(array $groups, CueList $before, CueList $after): void
    {
        $seenBefore = array_merge(...array_map(static fn(FixPreviewGroup $group): array => $group->before, $groups));
        $seenAfter = array_merge(...array_map(static fn(FixPreviewGroup $group): array => $group->after, $groups));
        sort($seenBefore);
        sort($seenAfter);

        self::assertSame(array_keys($before->cues), $seenBefore);
        self::assertSame(array_keys($after->cues), $seenAfter);
    }

    /** Shift the cue numbers of an SRT text by `$by`, so a cue can be put in front. */
    private static function renumbered(string $srt, int $by): string
    {
        return (string) preg_replace_callback(
            '/^(\d+)(\r?\n\d{2}:)/m',
            static fn(array $match): string => ((int) $match[1] + $by) . $match[2],
            $srt,
        );
    }
}
