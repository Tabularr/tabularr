<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * The Long lines check of New Subtitles counts a cue only when one of its lines is longer than
 * the wrap length of Fix Subtitles, with the real fixer. A cue whose lines fit keeps its line
 * breaks and does not count, because a check that counted every cue the fixer would balance
 * would raise the alert on nearly every subtitle. The Text errors check counts a cue only when
 * it holds a mistake no correct subtitle holds, so a subtitle from a disc or a streaming service
 * raises none.
 */
final class SubtitleFixChecksTest extends TestCase
{
    private const string LONG = 'This single line of dialogue runs on far past any length that a subtitle line should ever have on a screen.';

    private function checks(): SubtitleFixChecks
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));

        return new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview);
    }

    /** @param list<string> $texts the text of each cue, ten seconds apart */
    private static function srt(array $texts): string
    {
        $srt = '';
        foreach ($texts as $i => $text) {
            $start = 10 + $i * 10;
            $srt .= ($i + 1) . "\n" . sprintf('00:%02d:%02d,000 --> 00:%02d:%02d,000', intdiv($start, 60), $start % 60, intdiv($start + 3, 60), ($start + 3) % 60) . "\n" . $text . "\n\n";
        }

        return $srt;
    }

    /**
     * Fix opened from Text errors repairs the text errors of a subtitle that also has timing
     * mistakes and a long line, and changes nothing else, so every change of its After is a text
     * repair. The task defaults retime the same subtitle.
     */
    public function testFixFromTextErrorsChangesOnlyTheTextErrors(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        $text = "1\n00:00:10,000 --> 00:00:14,000\nFish &amp; chips.\n\n"
            . "2\n00:00:12,000 --> 00:00:15,000\nThey overlap the cue before.\n\n"
            . "3\n00:00:20,000 --> 00:00:20,100\nThis one is far too short.\n\n"
            . "4\n00:00:30,000 --> 00:00:34,000\n" . self::LONG . "\n\n"
            . "5\n00:00:40,000 --> 00:00:44,000\n- Who is it?\n- {Heyman] Speed.\n\n";

        $standard = $preview->fromText($text, 'show.en.srt', FixBuiltInPresets::STANDARD)->getValue();
        self::assertNotSame([], array_filter($standard['groups'], static fn($group): bool => in_array(FixReason::TimingRepaired, $group->reasons, true)));

        $data = $preview->fromText($text, 'show.en.srt', SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::TextErrors))->getValue();
        $reasons = [];
        foreach ($data['groups'] as $group) {
            foreach ($group->reasons as $reason) {
                $reasons[$reason->value] = $reason;
            }
        }
        self::assertSame([FixReason::TextNormalized], array_values($reasons));
        self::assertSame(
            ['Fish & chips.', 'They overlap the cue before.', 'This one is far too short.', self::LONG, "- Who is it?\n- [Heyman] Speed."],
            array_map(static fn($cue): string => $cue->markup, array_values($data['after']->cues)),
        );
        self::assertSame(
            array_map(static fn($cue): array => [$cue->startMs, $cue->endMs], array_values($data['before']->cues)),
            array_map(static fn($cue): array => [$cue->startMs, $cue->endMs], array_values($data['after']->cues)),
        );
    }

    /** Only Text errors opens Fix with options of its own, and every other way into Fix keeps its preset. */
    public function testTextErrorsAndLongLinesNameTheOptionsFixOpensWith(): void
    {
        self::assertSame([], SubtitleFixChecks::fixOptionsFor(null));
        self::assertNotSame([], SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::TextErrors));
        $long = SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::LongLines);
        self::assertSame(['break_long_lines', 'keep_line_breaks'], array_keys(array_filter($long, static fn(mixed $on): bool => $on === true)));
        self::assertSame(array_keys(SubFixerTaskOptionsMapper::TASK_DEFAULTS), array_keys($long));
    }

    /**
     * Long lines opens Fix with Wrap Long Lines alone, so a long line is wrapped and nothing else
     * changes: no text repair, no retiming, and no other cue.
     */
    public function testFixFromLongLinesOnlyWrapsTheLongLines(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        $text = "1\n00:00:10,000 --> 00:00:14,000\nFish &amp; chips.\n\n"
            . "2\n00:00:12,000 --> 00:00:15,000\nThey overlap the cue before.\n\n"
            . "3\n00:00:30,000 --> 00:00:34,000\n" . self::LONG . "\n\n";

        $data = $preview->fromText($text, 'show.en.srt', SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::LongLines))->getValue();
        $reasons = [];
        foreach ($data['groups'] as $group) {
            foreach ($group->reasons as $reason) {
                $reasons[$reason->value] = $reason;
            }
        }

        self::assertSame([FixReason::LongLinesWrapped], array_values($reasons));
        $after = array_map(static fn($cue): string => $cue->markup, array_values($data['after']->cues));
        self::assertSame(['Fish &amp; chips.', 'They overlap the cue before.'], array_slice($after, 0, 2));
        self::assertStringContainsString("\n", $after[2]);
        self::assertSame(
            array_map(static fn($cue): array => [$cue->startMs, $cue->endMs], array_values($data['before']->cues)),
            array_map(static fn($cue): array => [$cue->startMs, $cue->endMs], array_values($data['after']->cues)),
        );
    }

    public function testACueWithALineLongerThanTheWrapLengthCounts(): void
    {
        $findings = $this->checks()->findings(self::srt(['Where were you last night?', self::LONG, "I was at home.\nYou know that.", self::LONG . ' And then some.']), 'srt');

        self::assertCount(1, $findings);
        self::assertSame(SubtitleContentCheck::LongLines, $findings[0]->check);
        self::assertSame(2, $findings[0]->count);
        self::assertSame(SubtitleContentFinding::of(SubtitleContentCheck::LongLines, 2, self::LONG)->example, $findings[0]->example);
        self::assertLessThanOrEqual(SubtitleContentFinding::EXAMPLE_LENGTH, mb_strlen($findings[0]->example));
    }

    /** Cues whose lines fit keep their breaks, uneven or not, so the fixer changes none of them and the check finds nothing. */
    public function testCuesWhoseLinesFitRaiseNoFinding(): void
    {
        $texts = ['Where were you last night?', "I was at home.\nYou know that, you were there with me.", "No.\nI really was not there with you.", '- Are you sure?' . "\n" . '- Yes.'];

        self::assertSame([], $this->checks()->findings(self::srt($texts), 'srt'));
    }

    /**
     * A cue with a mistake no correct subtitle holds, such as an escape code that the fixer
     * repairs or a broken character that the cleaner corrects, is a text error, and a cue that
     * holds both a long line and a text error counts once for each check.
     */
    public function testACueWithAMistakeNoCorrectSubtitleHoldsIsATextError(): void
    {
        $findings = $this->checks()->findings(self::srt(['Tom &amp; Jerry', 'Where were you last night?', 'â™ª Sing along â™ª', self::LONG . ' &amp; more']), 'srt');

        self::assertSame([SubtitleContentCheck::LongLines, SubtitleContentCheck::TextErrors], array_map(static fn(SubtitleContentFinding $finding): SubtitleContentCheck => $finding->check, $findings));
        self::assertSame(1, $findings[0]->count);
        self::assertSame(3, $findings[1]->count);
        self::assertSame('Tom &amp; Jerry', $findings[1]->example);
    }

    /**
     * The music notes that a code page without one turned into question marks are text errors,
     * and the real question marks of the same subtitle are not.
     */
    public function testMusicNotesThatACodePageLostAreTextErrors(): void
    {
        $texts = ['Where were you last night?', '?Boys and things that come dime a dozen ?', '?Hold me close', "Lord, what you're doing to me? ?", '?Dance with me', 'What?!'];

        $findings = $this->checks()->findings(self::srt($texts), 'srt', [], [], 'en');

        self::assertSame([SubtitleContentCheck::TextErrors], array_map(static fn(SubtitleContentFinding $finding): SubtitleContentCheck => $finding->check, $findings));
        self::assertSame(4, $findings[0]->count);
        self::assertSame('?Boys and things that come dime a dozen ?', $findings[0]->example);
    }

    /** A Spanish question that lost its opening mark is no lost note, so it raises no text error. */
    public function testASpanishQuestionThatLostItsOpeningMarkIsNoTextError(): void
    {
        $texts = ['?Qué pasa?', '?Dónde estás?', '?Por qué no vienes?', 'No sé.'];

        self::assertSame([], $this->checks()->findings(self::srt($texts), 'srt', [], [], 'es'));
    }

    /**
     * A malformed timing line inside a cue makes its line longer than the wrap length, but the
     * text corrections remove it before Fix measures the line, so the cue is a text error and
     * not a long line.
     */
    public function testAMalformedTimingLineIsATextErrorAndNoLongLine(): void
    {
        $cue = 'We waited by the river ? 412 00:31: 00:31:07,250 ?And then the boat came back for us ?';
        self::assertGreaterThan(80, mb_strlen($cue));

        $findings = $this->checks()->findings(self::srt(['Where were you last night?', $cue, 'I was at home.']), 'srt');

        self::assertSame([SubtitleContentCheck::TextErrors], array_map(static fn(SubtitleContentFinding $finding): SubtitleContentCheck => $finding->check, $findings));
        self::assertSame(1, $findings[0]->count);
    }

    /**
     * Correct text in the habits of a subtitle from a disc or a streaming service raises no text
     * error, and neither does an ad, which the cleaner's own count reports.
     */
    public function testCorrectTextAndAnAdRaiseNoTextError(): void
    {
        $texts = ['“I’m here,” she said.', '[chuckling] See you.', 'He read, "Dear John,', '...is that true?', 'Subtitles downloaded from www.example-subs.com'];

        self::assertSame([], $this->checks()->findings(self::srt($texts), 'srt'));
    }

    /** The fixer's preview reads SRT alone, and a text it cannot read has no finding, so the reader never fails on it. */
    public function testAnotherFormatOrAnUnreadableTextHasNoFinding(): void
    {
        self::assertSame([], $this->checks()->findings(self::srt([self::LONG]), 'ass'));
        self::assertSame([], $this->checks()->findings('', 'srt'));
        self::assertSame([], $this->checks()->findings("not a subtitle\n", 'srt'));
    }

    public function testTheFormatIsReadInAnyCase(): void
    {
        self::assertCount(1, $this->checks()->findings(self::srt([self::LONG]), 'SRT'));
    }

    /** A finding's sentence gives the count, the example, and the step that changes it, and reads right for one cue. */
    public function testAFindingsSentenceGivesTheCountAndTheExample(): void
    {
        self::assertSame(
            NameMark::fromStars('1 cue holds a line that is longer than the wrap length as Fix measures it, leaving out brackets, quotation marks, and music notes, such as "A long line.". Fix in Edit Subtitles wraps it when *Wrap Long Lines* is on.'),
            (new SubtitleContentFinding(SubtitleContentCheck::LongLines, 1, 'A long line.'))->sentence(),
        );
        self::assertSame(
            NameMark::fromStars('2 cues hold a text error, such as a character that a wrong encoding broke, a letter that OCR misread, an escape code, or the timing line of another cue, as in "Tom &amp; Jerry". Fix in Edit Subtitles repairs them when *Repair Text Errors* and *Subtitle Cleaning* are on.'),
            (new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 2, 'Tom &amp; Jerry'))->sentence(),
        );
        self::assertSame(
            'The cleaner would remove 1,234 cues as advertisements. Clean in Edit Subtitles removes them.',
            (new SubtitleContentFinding(SubtitleContentCheck::Ads, 1234, ''))->sentence(),
        );
    }

    /** A kept row gives back the findings it was saved with, and leaves out what this version cannot read. */
    public function testFindingsRoundTripThroughTheirJson(): void
    {
        $findings = [new SubtitleContentFinding(SubtitleContentCheck::Ads, 2, 'Subtitles by "someone" & co.'), new SubtitleContentFinding(SubtitleContentCheck::LongLines, 7, 'Ça va très bien')];

        self::assertEquals($findings, SubtitleContentFinding::listFromJson(SubtitleContentFinding::toJson($findings)));
        self::assertSame([], SubtitleContentFinding::listFromJson(null));
        self::assertSame([], SubtitleContentFinding::listFromJson('not json'));
        self::assertEquals(
            [new SubtitleContentFinding(SubtitleContentCheck::LongLines, 1, '')],
            SubtitleContentFinding::listFromJson('[{"check":"a_later_check","count":4,"example":"x"},{"check":"long_lines","count":0},{"check":"long_lines","count":1},"text",{"check":"ads","count":"3"}]'),
        );
    }

    /** An example is one line without markup, cut to its length with an ellipsis. */
    public function testAnExampleIsOneLineWithoutMarkup(): void
    {
        self::assertSame('A line and its second line.', SubtitleContentFinding::of(SubtitleContentCheck::Ads, 1, "<i>A line</i>\n  and its   second line.")->example);
        $cut = SubtitleContentFinding::of(SubtitleContentCheck::Ads, 1, str_repeat('word ', 40))->example;
        self::assertSame(SubtitleContentFinding::EXAMPLE_LENGTH, mb_strlen($cut));
        self::assertStringEndsWith('…', $cut);
    }

    /** A span in a label is short: seconds under a minute, minutes and seconds under ten minutes, and whole minutes above. */
    public function testASpanInALabelIsShort(): void
    {
        self::assertSame('41 s', DurationFormatter::alertLabel(41_400));
        self::assertSame('1.4 s', DurationFormatter::alertLabel(-1_400, true));
        self::assertSame('2 s', DurationFormatter::alertLabel(2_000, true));
        self::assertSame('4 min 4 s', DurationFormatter::alertLabel(244_000));
        self::assertSame('5 min', DurationFormatter::alertLabel(300_000));
        self::assertSame('1 min', DurationFormatter::alertLabel(59_970, true));
        self::assertSame('41 min', DurationFormatter::alertLabel(41 * 60_000 + 20_000));
        self::assertSame('10 min', DurationFormatter::alertLabelCoarse(599_000));
        self::assertSame('59.9 s', DurationFormatter::alertLabelCoarse(59_900, true));
    }
}
