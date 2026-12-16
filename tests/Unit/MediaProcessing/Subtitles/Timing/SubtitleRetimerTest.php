<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;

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

    /**
     * Three parts move their lines by their own offsets, the lines between them are taken out and
     * the rest numbered again, and a line moved across a join ends where the next part's first
     * line starts.
     */
    public function testAnSrtFileTakesAChangeInThreeParts(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\n<i>One</i>\n\n2\n00:00:03,000 --> 00:00:05,000\nTwo\n{\\an8}top\n\n"
            . "3\n00:00:10,000 --> 00:00:11,000\nCut scene\n\n4\n00:00:12,000 --> 00:00:13,000\nFour\n\n"
            . "5\n00:00:14,000 --> 00:00:15,000\nFive\n\n6\n00:00:20,000 --> 00:00:21,000\nCut again\n\n"
            . "7\n00:00:30,000 --> 00:00:31,000\nSeven\n";

        $retimed = $this->retimeInParts($text, 'srt', [
            SubtitleSyncPart::range(1, 2, 1.0, 1000),
            SubtitleSyncPart::range(4, 5, 1.0, -7000),
            SubtitleSyncPart::range(7, null, 1.001, -10_000),
        ]);

        self::assertSame(
            "1\n00:00:02,000 --> 00:00:03,000\n<i>One</i>\n\n2\n00:00:04,000 --> 00:00:05,000\nTwo\n{\\an8}top\n\n"
            . "3\n00:00:05,000 --> 00:00:06,000\nFour\n\n4\n00:00:07,000 --> 00:00:08,000\nFive\n\n"
            . "5\n00:00:20,030 --> 00:00:21,031\nSeven\n",
            $retimed->text,
        );
        self::assertSame(7, $retimed->cues);
        self::assertSame(2, $retimed->dropped);
        self::assertSame([3, 6], $retimed->takenOut);
    }

    /**
     * An ASS file stored by style lists the dialogue of the whole video and then the signs of the
     * whole video, so each stretch of the video has lines in both lists, and a part moves the
     * lines it lists wherever the file holds them.
     */
    public function testAnAssFileStoredByStyleTakesPartsOfScatteredLines(): void
    {
        $head = "[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
";
        $line = static fn(string $start, string $end, string $style, string $text): string => "Dialogue: 0,{$start},{$end},{$style},,0,0,0,,{$text}
";
        $text = $head
            . $line('0:00:10.00', '0:00:12.00', 'Default', 'Before the cut')
            . $line('0:01:10.00', '0:01:12.00', 'Default', 'In the cut scene')
            . $line('0:02:10.00', '0:02:12.00', 'Default', 'After the cut')
            . $line('0:00:20.00', '0:00:22.00', 'Sign', 'A sign before')
            . $line('0:02:20.00', '0:02:22.00', 'Sign', 'A sign after');

        $retimed = $this->retimeInParts($text, 'ass', [
            new SubtitleSyncPart([1, 4], 1.0, 1000),
            new SubtitleSyncPart([3, 5], 1.0, -60_000),
        ]);

        self::assertSame(
            $head
            . $line('0:00:11.00', '0:00:13.00', 'Default', 'Before the cut')
            . $line('0:01:10.00', '0:01:12.00', 'Default', 'After the cut')
            . $line('0:00:21.00', '0:00:23.00', 'Sign', 'A sign before')
            . $line('0:01:20.00', '0:01:22.00', 'Sign', 'A sign after'),
            $retimed->text,
        );
        self::assertSame([2], $retimed->takenOut);
    }

    /**
     * A WebVTT file keeps its header, its style and note blocks, each cue's identifier and
     * settings, and the timestamps inside a cue's text, which move by the cue's own part.
     */
    public function testAWebVttFileTakesAChangeInThreeParts(): void
    {
        $text = "WEBVTT\n\nSTYLE\n::cue { color: yellow }\n\nNOTE kept note\n\n"
            . "one\n00:01.000 --> 00:03.000 line:0 position:20%\n<v Ann>Hi <00:01.500>there\n\n"
            . "00:04.000 --> 00:05.000\nCut\n\nNOTE between\n\n"
            . "00:06.000 --> 00:08.000 align:start\n<b>Bold</b>\n\n"
            . "00:09.000 --> 00:10.000\nGone\n\nlast\n00:20.000 --> 00:21.000\nEnd\n";

        $retimed = $this->retimeInParts($text, 'vtt', [
            SubtitleSyncPart::range(1, 1, 1.0, 2000),
            SubtitleSyncPart::range(3, 3, 1.0, -2500),
            SubtitleSyncPart::range(5, null, 1.0, -10_000),
        ]);

        self::assertSame(
            "WEBVTT\n\nSTYLE\n::cue { color: yellow }\n\nNOTE kept note\n\n"
            . "one\n00:03.000 --> 00:03.500 line:0 position:20%\n<v Ann>Hi <00:03.500>there\n\n"
            . "NOTE between\n\n"
            . "00:03.500 --> 00:05.500 align:start\n<b>Bold</b>\n\n"
            . "last\n00:10.000 --> 00:11.000\nEnd\n",
            $retimed->text,
        );
        self::assertSame([2, 4], $retimed->takenOut);
        self::assertSame(2, $retimed->dropped);
    }

    /**
     * An ASS file numbers its Dialogue and Comment events as lines, keeps its script info, styles,
     * fields, positions, and comments, and scales an event's override lengths by its own part's
     * speed.
     */
    public function testAnAssFileTakesAChangeInThreeParts(): void
    {
        $head = "[Script Info]\n; Script generated by hand\nTitle: Parts\n\n[V4+ Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $text = $head
            . "Comment: 0,0:00:00.00,0:00:00.00,Default,,0,0,0,template,{\\k10}\n"
            . "Dialogue: 0,0:00:01.00,0:00:03.00,Default,Ann,0,0,0,,{\\pos(10,20)}Hello, there\n"
            . "Dialogue: 0,0:00:04.00,0:00:05.00,Default,,0,0,0,,Cut scene\n"
            . "Dialogue: 0,0:00:06.00,0:00:08.00,Sign,,0,0,0,,{\\fad(200,400)}Sign\n"
            . "Comment: 0,0:00:09.00,0:00:10.00,Default,,0,0,0,,a note\n"
            . "Dialogue: 0,0:00:20.00,0:00:21.00,Default,,0,0,0,,End\n";

        $retimed = $this->retimeInParts($text, 'ass', [
            SubtitleSyncPart::range(1, 2, 1.0, 1000),
            SubtitleSyncPart::range(4, 5, 2.0, -9000),
            SubtitleSyncPart::range(6, null, 1.0, -9000),
        ]);

        self::assertSame(
            $head
            . "Comment: 0,0:00:01.00,0:00:01.00,Default,,0,0,0,template,{\\k10}\n"
            . "Dialogue: 0,0:00:02.00,0:00:03.00,Default,Ann,0,0,0,,{\\pos(10,20)}Hello, there\n"
            . "Dialogue: 0,0:00:03.00,0:00:07.00,Sign,,0,0,0,,{\\fad(400,800)}Sign\n"
            . "Comment: 0,0:00:09.00,0:00:11.00,Default,,0,0,0,,a note\n"
            . "Dialogue: 0,0:00:11.00,0:00:12.00,Default,,0,0,0,,End\n",
            $retimed->text,
        );
        self::assertSame(4, $retimed->cues);
        self::assertSame(1, $retimed->dropped);
        self::assertSame([3], $retimed->takenOut);
    }

    /** Lines that overlap inside one part keep their overlap, because only a join is checked. */
    public function testLinesThatOverlapInsideOnePartStayAsTheyAre(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:04,000\nA\n\n2\n00:00:02,000 --> 00:00:03,000\nB\n";

        self::assertSame(
            "1\n00:00:02,000 --> 00:00:05,000\nA\n\n2\n00:00:03,000 --> 00:00:04,000\nB\n",
            $this->retimeInParts($text, 'srt', [SubtitleSyncPart::range(1, null, 1.0, 1000)])->text,
        );
    }

    /**
     * A part that moves its first line to start before a line of the part before it keeps every
     * line's times, and the file lists its cues in the order they start, numbered again, rather
     * than the sync being refused.
     */
    public function testPartsThatPutALineBeforeTheLineBeforeItAreWrittenInTheOrderTheyStart(): void
    {
        $text = "1\n00:00:05,000 --> 00:00:06,000\nA\n\n2\n00:00:07,000 --> 00:00:08,000\nB\n";

        self::assertSame(
            "1\n00:00:04,000 --> 00:00:05,000\nB\n\n2\n00:00:05,000 --> 00:00:06,000\nA\n",
            $this->retimeInParts($text, 'srt', [SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(2, null, 1.0, -3000)])->text,
        );
    }

    /** A WebVTT file keeps its header first and each cue's note with the cue when its cues are put in order. */
    public function testAWebVttFileWithCrossingPartsKeepsItsHeaderAndItsNotes(): void
    {
        $text = "WEBVTT\n\nNOTE made by hand\n\n00:00:05.000 --> 00:00:06.000\nA\n\nNOTE after A\n\nb\n00:00:07.000 --> 00:00:08.000\nB";

        self::assertSame(
            "WEBVTT\n\nNOTE made by hand\n\nb\n00:00:04.000 --> 00:00:05.000\nB\n\n00:00:05.000 --> 00:00:06.000\nA\n\nNOTE after A",
            $this->retimeInParts($text, 'vtt', [SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(2, null, 1.0, -3000)])->text,
        );
    }

    /**
     * Keep Every Line keeps a line of a scene the video lacks after the line before it, where it
     * shows its whole length over the next line, and the file keeps its lines in order, so the
     * retimer writes it rather than refuse the change or end it where the next part starts.
     */
    public function testALineKeptWithNoPlaceIsWrittenAfterTheLineBeforeItForItsWholeLength(): void
    {
        $text = "1\n00:00:10,000 --> 00:00:12,000\nA\n\n2\n00:01:00,000 --> 00:01:03,000\nA scene the video lacks\n\n"
            . "3\n00:01:31,000 --> 00:01:33,000\nB\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -78_000)])->getValue();
        $kept = SpeechKeptLines::applied($change, CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues, true, []);

        $result = (new SubtitleRetimer())->retime($text, 'srt', $kept);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            "1\n00:00:10,000 --> 00:00:12,000\nA\n\n2\n00:00:12,000 --> 00:00:15,000\nA scene the video lacks\n\n"
            . "3\n00:00:13,000 --> 00:00:15,000\nB\n",
            $result->getValue()->text,
        );
        self::assertSame([], $result->getValue()->takenOut);
    }

    /**
     * A kept line of a missing scene starts when the line before it ends in the written file.
     * Here the line before it starts after the next part's first line, so the retimer keeps its
     * whole length, and the kept line waits for it to end rather than start with it, so no more
     * than two lines show at once. The file lists every cue in the order it starts.
     */
    public function testALineKeptWithNoPlaceAfterALineThatCrossesTheNextPartWaitsForThatLineToEnd(): void
    {
        $text = "1\n00:00:10,000 --> 00:00:12,000\nA\n\n2\n00:00:20,000 --> 00:00:24,000\nB\n\n"
            . "3\n00:00:40,000 --> 00:00:42,000\nA scene the video lacks\n\n4\n00:01:11,000 --> 00:01:17,000\nC\n\n"
            . "5\n00:01:30,000 --> 00:01:32,000\nD\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(4, null, 1.0, -55_000)])->getValue();
        $kept = SpeechKeptLines::applied($change, CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues, true, []);

        $result = (new SubtitleRetimer())->retime($text, 'srt', $kept);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            "1\n00:00:10,000 --> 00:00:12,000\nA\n\n2\n00:00:16,000 --> 00:00:22,000\nC\n\n"
            . "3\n00:00:20,000 --> 00:00:24,000\nB\n\n4\n00:00:24,000 --> 00:00:26,000\nA scene the video lacks\n\n"
            . "5\n00:00:35,000 --> 00:00:37,000\nD\n",
            $result->getValue()->text,
        );
    }

    /**
     * A run of lines Keep Every Line keeps with no room left in the video plays one line after
     * another and so runs past the next part's first line, and the file still lists its cues in
     * the order they start, as a player that shows a file's cues in the order it lists them needs.
     */
    public function testARunOfPlacedLinesThatRunsPastTheNextPartIsWrittenInTheOrderItStarts(): void
    {
        $text = '';
        for ($line = 1; $line <= 30; $line++) {
            $text .= sprintf("%d\n%s --> %s\nLine %d\n\n", $line, self::srtTime($line * 10_000), self::srtTime($line * 10_000 + 3_000), $line);
        }
        // Lines 11 to 20 are a scene the video lacks, and line 21 lands 5 s after line 10 starts.
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 10, 1.0, 0), SubtitleSyncPart::range(21, null, 1.0, -105_000)])->getValue();
        $kept = SpeechKeptLines::applied($change, CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues, true, []);

        $result = (new SubtitleRetimer())->retime($text, 'srt', $kept);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue()->takenOut);
        self::assertStartsInOrder($result->getValue()->text);
    }

    /**
     * Whatever the parts and the scenes the video lacks, a subtitle with every line kept is written
     * with its cues in the order they start, each line once.
     */
    public function testEverySyncWithEveryLineKeptIsWrittenInTheOrderItStarts(): void
    {
        mt_srand(514);
        for ($round = 0; $round < 300; $round++) {
            $count = mt_rand(12, 40);
            $text = '';
            $at = 0;
            for ($line = 1; $line <= $count; $line++) {
                $at += mt_rand(500, 6_000);
                $text .= sprintf("%d\n%s --> %s\nLine %d\n\n", $line, self::srtTime($at), self::srtTime($at + mt_rand(300, 4_000)), $line);
            }
            $parts = [];
            $first = 1;
            while ($first <= $count) {
                $last = min($count, $first + mt_rand(2, 10));
                $parts[] = SubtitleSyncPart::range($first, $last, 1.0, mt_rand(-30_000, 30_000));
                $first = $last + 1 + mt_rand(0, 4);
            }
            $change = SubtitleSyncChange::inParts($parts);
            self::assertTrue($change->isSuccess(), $change->getMessage());
            $kept = SpeechKeptLines::applied($change->getValue(), CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues, true, []);

            $result = (new SubtitleRetimer())->retime($text, 'srt', $kept);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStartsInOrder($result->getValue()->text, 'round ' . $round);
        }
    }

    private static function srtTime(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    private static function assertStartsInOrder(string $srt, string $message = ''): void
    {
        preg_match_all('/^(\d\d):(\d\d):(\d\d),(\d\d\d) -->/m', $srt, $matches, PREG_SET_ORDER);
        $before = -1;
        foreach ($matches as $index => $match) {
            $start = (((int) $match[1] * 60 + (int) $match[2]) * 60 + (int) $match[3]) * 1000 + (int) $match[4];
            self::assertGreaterThanOrEqual($before, $start, trim($message . ' cue ' . ($index + 1) . ' starts before the cue listed above it'));
            $before = $start;
        }
    }

    /** @param list<SubtitleSyncPart> $parts */
    private function retimeInParts(string $text, string $extension, array $parts): SubtitleRetiming
    {
        $change = SubtitleSyncChange::inParts($parts);
        self::assertTrue($change->isSuccess(), $change->getMessage());
        $result = (new SubtitleRetimer())->retime($text, $extension, $change->getValue());
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function change(int $offset, string $speed = 'none', float $factor = 1.0): SubtitleSyncChange
    {
        return SubtitleSyncChange::fromValues($offset, $speed, $factor)->getValue();
    }

    /** `$identity` retimes with the unit speed, which reads and writes the times alone. */
    /**
     * Keep Every Line keeps the ASS lines the sync would end before the start of the video at the
     * start one after another, each for its own length, as the Comment events OP, ED, and TS at
     * the start of an episode, while Basic Sync's rule takes them out with Keep Every Line off.
     */
    public function testKeepEveryLineKeepsAnAssLineTheSyncMovesBeforeTheStartAtTheStart(): void
    {
        $head = "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $text = $head
            . "Comment: 0,0:00:01.00,0:00:01.02,Default,,0,0,0,,OP\n"
            . "Dialogue: 0,0:00:05.00,0:00:07.00,Default,,0,0,0,,Hello.\n"
            . "Comment: 0,0:00:01.00,0:00:01.01,Default,,0,0,0,,ED\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::everyLine(1.0, -1_130)])->getValue();
        $cues = CueListLoaderFactory::real()->fromText($text, 'ass', 'kept.ass')->getValue()->cues;

        $kept = (new SubtitleRetimer())->retime($text, 'ass', SpeechKeptLines::applied($change, $cues, true, []));
        $basic = (new SubtitleRetimer())->retime($text, 'ass', SpeechKeptLines::applied($change, $cues, false, []));

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame(
            $head
            . "Comment: 0,0:00:00.00,0:00:00.02,Default,,0,0,0,,OP\n"
            . "Dialogue: 0,0:00:03.87,0:00:05.87,Default,,0,0,0,,Hello.\n"
            . "Comment: 0,0:00:00.02,0:00:00.03,Default,,0,0,0,,ED\n",
            $kept->getValue()->text,
        );
        self::assertTrue($basic->isSuccess(), $basic->getMessage());
        self::assertSame($head . "Dialogue: 0,0:00:03.87,0:00:05.87,Default,,0,0,0,,Hello.\n", $basic->getValue()->text);
    }

    /**
     * A spoken line in the first second that the sync would end before the start is kept at the
     * start for its own length with Keep Every Line on, and the file still lists its lines in the
     * order they start.
     */
    public function testKeepEveryLineKeepsAnSrtLineTheSyncMovesBeforeTheStartAtTheStart(): void
    {
        $text = "1\n00:00:00,500 --> 00:00:01,100\nHey!\n\n2\n00:00:05,000 --> 00:00:07,000\nHello.\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::everyLine(1.0, -1_130)])->getValue();
        $cues = CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues;

        $kept = (new SubtitleRetimer())->retime($text, 'srt', SpeechKeptLines::applied($change, $cues, true, []));
        $basic = (new SubtitleRetimer())->retime($text, 'srt', SpeechKeptLines::applied($change, $cues, false, []));

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame("1\n00:00:00,000 --> 00:00:00,600\nHey!\n\n2\n00:00:03,870 --> 00:00:05,870\nHello.\n", $kept->getValue()->text);
        self::assertSame(0, $kept->getValue()->dropped);
        self::assertTrue($basic->isSuccess(), $basic->getMessage());
        self::assertSame("1\n00:00:03,870 --> 00:00:05,870\nHello.\n", $basic->getValue()->text);
        self::assertSame(1, $basic->getValue()->dropped);
    }

    /**
     * A line kept at the start of the video belongs to no join, so a line of an earlier part is
     * never ended where it starts, and an SRT file lists it in the order it starts.
     */
    public function testALineKeptAtTheStartEndsNoLineOfAnEarlierPart(): void
    {
        $text = "1\n00:00:02,000 --> 00:00:04,000\nA\n\n2\n00:00:10,000 --> 00:00:12,000\nB\n\n3\n00:00:13,000 --> 00:00:13,500\nSign\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -14_000)])->getValue();
        $cues = CueListLoaderFactory::real()->fromText($text, 'srt', 'kept.srt')->getValue()->cues;

        $kept = (new SubtitleRetimer())->retime($text, 'srt', SpeechKeptLines::applied($change, $cues, true, []));

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame(
            "1\n00:00:00,000 --> 00:00:00,500\nSign\n\n2\n00:00:02,000 --> 00:00:04,000\nA\n\n3\n00:00:10,000 --> 00:00:12,000\nB\n",
            $kept->getValue()->text,
        );
    }

    /**
     * The signs of a cold open that the check reads as lines of a scene the video lacks, so no part
     * covers them, are written at the start one after another with Keep Every Line on, because the
     * part of the first spoken line would move them before the video starts, and the spoken lines
     * keep their places after them.
     */
    public function testKeepEveryLineHoldsTheSignsOfAColdOpenInNoPartAtTheStart(): void
    {
        $head = "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $text = $head
            . "Dialogue: 0,0:00:00.10,0:00:01.00,Sign,,0,0,0,,Sign 1\n"
            . "Dialogue: 0,0:00:01.00,0:00:01.90,Sign,,0,0,0,,Sign 2\n"
            . "Dialogue: 0,0:00:01.90,0:00:02.80,Sign,,0,0,0,,Sign 3\n"
            . "Dialogue: 0,0:00:36.70,0:00:39.54,Default,,0,0,0,,Good morning.\n"
            . "Dialogue: 0,0:00:39.67,0:00:41.21,Default,,0,0,0,,With breaking news.\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(4, null, 1.0, -15_030)])->getValue();
        $cues = CueListLoaderFactory::real()->fromText($text, 'ass', 'cold.ass')->getValue()->cues;

        $kept = (new SubtitleRetimer())->retime($text, 'ass', SpeechKeptLines::applied($change, $cues, true, []));

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame(
            $head
            . "Dialogue: 0,0:00:00.00,0:00:00.90,Sign,,0,0,0,,Sign 1\n"
            . "Dialogue: 0,0:00:00.90,0:00:01.80,Sign,,0,0,0,,Sign 2\n"
            . "Dialogue: 0,0:00:01.80,0:00:02.70,Sign,,0,0,0,,Sign 3\n"
            . "Dialogue: 0,0:00:21.67,0:00:24.51,Default,,0,0,0,,Good morning.\n"
            . "Dialogue: 0,0:00:24.64,0:00:26.18,Default,,0,0,0,,With breaking news.\n",
            $kept->getValue()->text,
        );
        self::assertSame(0, $kept->getValue()->dropped);
    }

    private function retime(string $text, string $extension, int $offset, string $speed = 'none', float $factor = 1.0, bool $identity = false): SubtitleRetiming
    {
        $change = $identity ? $this->change(0, 'custom', 1.0) : $this->change($offset, $speed, $factor);
        $result = (new SubtitleRetimer())->retime($text, $extension, $change);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
