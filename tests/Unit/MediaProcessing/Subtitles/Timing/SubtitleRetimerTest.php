<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleRetimerTest extends TestCase
{
    private const string SRT = "1\r\n00:00:01,000 --> 00:00:03,500\r\n<i>I told you.</i>\r\n\r\n2\r\n00:01:04,250 --> 00:01:06,000 X1:10\r\nRun!\r\n";

    public function testAnOffsetMovesEveryTimeAndKeepsEveryOtherByte(): void
    {
        $retimed = $this->retime(self::SRT, 'srt', 1500);

        self::assertSame(
            "1\r\n00:00:02,500 --> 00:00:05,000\r\n<i>I told you.</i>\r\n\r\n2\r\n00:01:05,750 --> 00:01:07,500 X1:10\r\nRun!\r\n",
            $retimed->text,
        );
        self::assertSame(2, $retimed->cues);
        self::assertSame(0, $retimed->dropped);
    }

    public function testASpeedScalesFromTheStartThenTheOffsetMoves(): void
    {
        $retimed = $this->retime("1\n00:00:25,000 --> 00:00:50,000\nA\n", 'srt', 1000, '25_24');

        // 25 s at 25 to 24 lasts 26.042 s, then one second later.
        self::assertSame("1\n00:00:27,042 --> 00:00:53,083\nA\n", $retimed->text);
    }

    public function testTheFilmRateIsTheExactNtscRate(): void
    {
        $retimed = $this->retime("1\n01:00:00,000 --> 01:00:01,000\nA\n", 'srt', 0, '23.976_25');

        // 3,600 s times 24000/1001/25 is 3,452.547 s.
        self::assertSame("1\n00:57:32,547 --> 00:57:33,506\nA\n", $retimed->text);
    }

    public function testACueEndingBeforeZeroIsRemovedAndTheRestRenumbered(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nSynced by someone\n\n2\n00:00:03,000 --> 00:00:05,000\nHello.\n\n3\n00:00:06,000 --> 00:00:07,000\nBye.\n";

        $retimed = $this->retime($text, 'srt', -3500);

        self::assertSame("1\n00:00:00,000 --> 00:00:01,500\nHello.\n\n2\n00:00:02,500 --> 00:00:03,500\nBye.\n", $retimed->text);
        self::assertSame(3, $retimed->cues);
        self::assertSame(1, $retimed->dropped);
        self::assertSame(1, $retimed->clamped);
    }

    public function testAWebVttCueKeepsItsShortFormAndItsSettings(): void
    {
        $text = "WEBVTT\n\nintro\n00:01.000 --> 00:04.000 line:0 position:20%\nHi\n\n00:59:59.500 --> 01:00:00.500\nLate\n";

        $retimed = $this->retime($text, 'vtt', 1000);

        self::assertSame("WEBVTT\n\nintro\n00:02.000 --> 00:05.000 line:0 position:20%\nHi\n\n01:00:00.500 --> 01:00:01.500\nLate\n", $retimed->text);
    }

    public function testARemovedWebVttCueTakesItsIdentifier(): void
    {
        $retimed = $this->retime("WEBVTT\n\nintro\n00:01.000 --> 00:02.000\nHi\n\n00:05.000 --> 00:06.000\nThere\n", 'vtt', -2000);

        self::assertSame("WEBVTT\n\n00:03.000 --> 00:04.000\nThere\n", $retimed->text);
    }

    public function testARemovedSrtCueLeavesTheNextCueWhenNoBlankLineParts(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nGone\n2\n00:00:05,000 --> 00:00:07,000\nKept\n3\n00:00:08,000 --> 00:00:09,000\nAlso kept\n";

        $retimed = $this->retime($text, 'srt', -2500);

        self::assertSame("1\n00:00:02,500 --> 00:00:04,500\nKept\n2\n00:00:05,500 --> 00:00:06,500\nAlso kept\n", $retimed->text);
        self::assertSame(1, $retimed->dropped);
    }

    public function testARemovedSrtCueWithNoNumberLeavesTheTextAboveIt(): void
    {
        $text = "00:00:06,000 --> 00:00:07,000\nAbove\n00:00:01,000 --> 00:00:02,000\nGone\n00:00:08,000 --> 00:00:09,000\nBelow\n";

        self::assertSame(
            "00:00:03,500 --> 00:00:04,500\nAbove\n00:00:05,500 --> 00:00:06,500\nBelow\n",
            $this->retime($text, 'srt', -2500)->text,
        );
    }

    public function testARemovedSrtCueTakesItsTextAfterABlankLineAndItsNumberBeforeOne(): void
    {
        $text = "1\n\n00:00:01,000 --> 00:00:02,000\nGone\n\nGone too\n\n2\n00:00:05,000 --> 00:00:07,000\nKept\n";

        self::assertSame("1\n00:00:02,500 --> 00:00:04,500\nKept\n", $this->retime($text, 'srt', -2500)->text);
    }

    public function testATimeBehindADirectionMarkMovesToo(): void
    {
        $text = "1\n\u{200E}00:00:01,000 --> 00:00:02,000\nA\n\n2\n00:00:05,000 --> 00:00:07,000\nB\n";

        $retimed = $this->retime($text, 'srt', 500);

        self::assertSame("1\n\u{200E}00:00:01,500 --> 00:00:02,500\nA\n\n2\n00:00:05,500 --> 00:00:07,500\nB\n", $retimed->text);
        self::assertSame(2, $retimed->cues);
    }

    public function testATimingLineJoinedByATildeMovesAndKeepsItsTilde(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nA\n\n2\n00:00:05,000 ~ 00:00:07,000 \nB\n";

        $retimed = $this->retime($text, 'srt', 500);

        self::assertSame("1\n00:00:01,500 --> 00:00:02,500\nA\n\n2\n00:00:05,500 ~ 00:00:07,500 \nB\n", $retimed->text);
        self::assertSame(2, $retimed->cues);
    }

    public function testTwoTimesJoinedByATildeInsideTheTextStayAsTheyAre(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nGo? 00:00:01.500 ~ 00:00:02.000 Now.\nFrom 00:00:01,500 ~ 00:00:02,000\n";

        $retimed = $this->retime($text, 'srt', 500);

        self::assertSame("1\n00:00:01,500 --> 00:00:02,500\nGo? 00:00:01.500 ~ 00:00:02.000 Now.\nFrom 00:00:01,500 ~ 00:00:02,000\n", $retimed->text);
        self::assertSame(1, $retimed->cues);
    }

    public function testATimestampInsideAWebVttCueMovesWithIt(): void
    {
        $text = "WEBVTT\n\nNOTE <00:01.000>\n\n00:01.000 --> 00:04.000\nOne <00:02.000><c>two</c> <00:00:00.500>three\n\n00:05.000 --> 00:06.000\nFour\n";

        self::assertSame(
            "WEBVTT\n\nNOTE <00:01.000>\n\n00:00.000 --> 00:03.000\nOne <00:01.000><c>two</c> <00:00:00.000>three\n\n00:04.000 --> 00:05.000\nFour\n",
            $this->retime($text, 'vtt', -1000)->text,
        );
    }

    public function testARemovedWebVttCueLeavesTheHeaderAndTheNoteAroundIt(): void
    {
        $text = "WEBVTT\n00:01.000 --> 00:02.000\nGone\n\nNOTE kept\n\n00:05.000 --> 00:06.000\nThere\n00:01.000 --> 00:02.000\nGone\n00:07.000 --> 00:08.000\nLast\n";

        self::assertSame(
            "WEBVTT\nNOTE kept\n\n00:03.000 --> 00:04.000\nThere\n00:05.000 --> 00:06.000\nLast\n",
            $this->retime($text, 'vtt', -2000)->text,
        );
    }

    public function testAnAssTemplateCommentAtZeroStaysAtZero(): void
    {
        $head = "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $comment = "Comment: 0,0:00:00.00,0:00:00.00,Default,,0,0,0,template line,{\\fad(200,200)}\n";
        $text = $head . $comment . "Dialogue: 0,0:00:25.00,0:00:50.00,Default,,0,0,0,,A\n";

        self::assertSame($head . $comment . "Dialogue: 0,0:00:24.00,0:00:48.00,Default,,0,0,0,,A\n", $this->retime($text, 'ass', 0, '24_25')->text);
        self::assertSame($head . $comment . "Dialogue: 0,0:00:24.00,0:00:49.00,Default,,0,0,0,,A\n", $this->retime($text, 'ass', -1000)->text);
    }

    /** @return iterable<string, array{string, string}> the override block, and it 4% faster, as 24 to 25 times it */
    public static function overrideLengths(): iterable
    {
        yield 'karaoke' => ['{\k50}La {\K100}la {\kf25}la {\ko75}la', '{\k48}La {\K96}la {\kf24}la {\ko72}la'];
        yield 'karaoke that rounds' => [str_repeat('{\k13}a', 10), '{\k12}a{\k13}a{\k12}a{\k13}a{\k12}a{\k13}a{\k12}a{\k13}a{\k12}a{\k13}a'];
        yield 'an absolute karaoke time' => ['{\kt100\k50}La', '{\kt96\k48}La'];
        yield 'a transform with times' => ['{\t(0,500,\fs40\clip(0,0,100,100))}A', '{\t(0,480,\fs40\clip(0,0,100,100))}A'];
        yield 'a transform with times and an acceleration' => ['{\t( 100, 500 ,0.5,\fs40)}A', '{\t( 96, 480 ,0.5,\fs40)}A'];
        yield 'a transform with an acceleration alone' => ['{\t(2,\fs100)}A', '{\t(2,\fs100)}A'];
        yield 'a transform of the whole line' => ['{\t(\fs100\fad(100,200))}A', '{\t(\fs100\fad(96,192))}A'];
        yield 'a move with times' => ['{\move(100,200,300,400,500,1000)}A', '{\move(100,200,300,400,480,960)}A'];
        yield 'a move of the whole line' => ['{\move(100,200,300,400)}A', '{\move(100,200,300,400)}A'];
        yield 'a fade' => ['{\fad(200,300)\pos(100,200)\fs50}A', '{\fad(192,288)\pos(100,200)\fs50}A'];
        yield 'a long fade' => ['{\fade(255,0,255,0,500,1000,1500)}A', '{\fade(255,0,255,0,480,960,1440)}A'];
        yield 'words that look like tags' => ['\k50 \fad(200,300) (t,100)', '\k50 \fad(200,300) (t,100)'];
        yield 'a tag with no number' => ['{\k\kf\t()\fad($a,$b)}A', '{\k\kf\t()\fad($a,$b)}A'];
    }

    #[DataProvider('overrideLengths')]
    public function testASpeedScalesTheLengthsInsideAnAssEvent(string $block, string $faster): void
    {
        $event = static fn(string $kind, string $start, string $end, string $text): string => "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n{$kind}: 0,{$start},{$end},D,,0,0,0,karaoke,{$text}\n";

        self::assertSame($event('Dialogue', '0:00:24.00', '0:00:48.00', $faster), $this->retime($event('Dialogue', '0:00:25.00', '0:00:50.00', $block), 'ass', 0, '24_25')->text);
        self::assertSame($event('Dialogue', '0:00:26.00', '0:00:51.00', $block), $this->retime($event('Dialogue', '0:00:25.00', '0:00:50.00', $block), 'ass', 1000)->text, 'an offset changes no length');
    }

    public function testAnAssEventKeepsItsFieldsAndTextCommas(): void
    {
        $text = "[Script Info]\nTitle: 0:00:01.00\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:03.50,Default,,0,0,0,,{\\an8}Wait, what?\n"
            . "Comment: 0,0:00:02.00,0:00:04.00,Default,,0,0,0,,note\n";

        $retimed = $this->retime($text, 'ass', 1255);

        self::assertSame(
            "[Script Info]\nTitle: 0:00:01.00\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:02.26,0:00:04.76,Default,,0,0,0,,{\\an8}Wait, what?\n"
            . "Comment: 0,0:00:03.26,0:00:05.26,Default,,0,0,0,,note\n",
            $retimed->text,
        );
        self::assertSame(1, $retimed->cues, 'a comment is not a cue');
    }

    public function testAnSsaFormatLineNamesWhereTheTimesAre(): void
    {
        $text = "[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: Marked=0,0:00:05.00,0:00:06.00,Default,,0000,0000,0000,,Hi\n";

        $retimed = $this->retime($text, 'ssa', -5000);

        self::assertSame("[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: Marked=0,0:00:00.00,0:00:01.00,Default,,0000,0000,0000,,Hi\n", $retimed->text);
    }

    public function testAnAssEventEndingBeforeZeroIsRemoved(): void
    {
        $text = "[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Gone\nDialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Kept\n";

        $retimed = $this->retime($text, 'ass', -3000);

        self::assertSame("[Events]\nDialogue: 0,0:00:02.00,0:00:03.00,Default,,0,0,0,,Kept\n", $retimed->text);
        self::assertSame(1, $retimed->dropped);
    }

    public function testAUtf16TextIsWrittenBackInUtf16WithItsMark(): void
    {
        $text = "\xFF\xFE" . mb_convert_encoding("1\r\n00:00:01,000 --> 00:00:02,000\r\nCafé\r\n", 'UTF-16LE', 'UTF-8');

        $retimed = $this->retime($text, 'srt', 1000);

        self::assertSame("\xFF\xFE" . mb_convert_encoding("1\r\n00:00:02,000 --> 00:00:03,000\r\nCafé\r\n", 'UTF-16LE', 'UTF-8'), $retimed->text);
    }

    public function testAUtf8MarkAndALegacyEncodingStayByteForByte(): void
    {
        $text = "\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,000\nCaf\xE9\n\n2\n00:00:03,000 --> 00:00:04,000\nB\n";

        $retimed = $this->retime($text, 'srt', -2000);

        self::assertSame("\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,000\nB\n", $retimed->text, 'the renumbered first cue keeps the mark');
    }

    public function testAHundredthsFractionReadsAsHundredths(): void
    {
        self::assertSame("1\n00:00:03,500 --> 00:00:04,000\nA\n", $this->retime("1\n00:03,50 --> 00:04,0\nA\n", 'srt', 0, '24_25', 1.0, true)->text);
    }

    public function testATextWithNoTimingFails(): void
    {
        $result = (new SubtitleRetimer())->retime("just words\n", 'srt', $this->change(1000));

        self::assertTrue($result->isFailure());
        self::assertSame('The subtitle holds no cue timing.', $result->getMessage());
    }

    public function testAnImageFormatIsRefused(): void
    {
        self::assertFalse(SubtitleRetimer::canRetime('sup'));
        self::assertTrue((new SubtitleRetimer())->retime('x', 'sup', $this->change(1000))->isFailure());
    }

    public function testAResultKeepingLessThanHalfIsRefused(): void
    {
        self::assertSame('The sync would move every cue before the start of the video.', (new SubtitleRetiming('', 3, 3, 0))->refusal());
        self::assertSame('The sync would keep 5 of 11 cues.', (new SubtitleRetiming('', 11, 6, 0))->refusal());
        self::assertNull((new SubtitleRetiming('', 11, 5, 0))->refusal());
        self::assertNull((new SubtitleRetiming('', 10, 9, 0))->refusal(), 'a short subtitle may lose most of its cues');
    }

    private function change(int $offset, string $speed = 'none', float $factor = 1.0): SubtitleSyncChange
    {
        return SubtitleSyncChange::fromValues($offset, $speed, $factor)->getValue();
    }

    /** `$identity` retimes with the unit speed, which reads and writes the times alone. */
    private function retime(string $text, string $extension, int $offset, string $speed = 'none', float $factor = 1.0, bool $identity = false): SubtitleRetiming
    {
        $change = $identity ? $this->change(0, 'custom', 1.0) : $this->change($offset, $speed, $factor);
        $result = (new SubtitleRetimer())->retime($text, $extension, $change);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
