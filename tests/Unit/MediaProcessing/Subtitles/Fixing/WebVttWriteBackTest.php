<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\WebVttWriteBack;
use PHPUnit\Framework\TestCase;

final class WebVttWriteBackTest extends TestCase
{
    /** The fixer gets the cues alone, numbered, with comma times and the text as itself. */
    public function testTheFixerReadsTheCuesAloneAsSrt(): void
    {
        $file = WebVttWriteBack::of("WEBVTT\n\nNOTE A comment.\n\nintro\n00:01.000 --> 00:03.500 line:0\nTom &amp; Jerry &lt;3\n\n01:00:05.000 --> 01:00:06.000\n<i>Two</i>\n");

        self::assertNotNull($file);
        self::assertSame("1\n00:00:01,000 --> 00:00:03,500\nTom & Jerry <3\n\n2\n01:00:05,000 --> 01:00:06,000\n<i>Two</i>\n", $file->cuesAsSrt());
    }

    /** A cue the fix split keeps its settings in both parts and its identifier in neither, because an identifier names one cue. */
    public function testASplitCueKeepsItsSettingsAndGivesUpItsIdentifier(): void
    {
        $file = WebVttWriteBack::of("WEBVTT\n\nlong\n00:00:01.000 --> 00:00:09.000 align:end\nOne. Two.\n");

        self::assertNotNull($file);
        self::assertSame(
            "WEBVTT\n\n00:00:01.000 --> 00:00:05.000 align:end\nOne.\n\n00:00:05.000 --> 00:00:09.000 align:end\nTwo.\n",
            $file->withCues("1\n00:00:01,000 --> 00:00:05,000\nOne.\n\n2\n00:00:05,000 --> 00:00:09,000\nTwo.\n"),
        );
    }

    /** A NOTE between two cues stays before the cue that followed it, wherever the fix moved the cues before it. */
    public function testANoteBetweenCuesStaysBeforeTheCueThatFollowedIt(): void
    {
        $file = WebVttWriteBack::of("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nA\n\n00:00:03.000 --> 00:00:04.000\nB\n\nNOTE Part two.\n\n00:00:10.000 --> 00:00:11.000\nC\n");

        self::assertNotNull($file);
        self::assertSame(
            "WEBVTT\n\n00:00:01.000 --> 00:00:04.000\nA B\n\nNOTE Part two.\n\n00:00:10.000 --> 00:00:11.000\nC\n",
            $file->withCues("1\n00:00:01,000 --> 00:00:04,000\nA B\n\n2\n00:00:10,000 --> 00:00:11,000\nC\n"),
        );
    }

    /**
     * A file named .vtt without its header is read as WebVTT and gets one, its cue numbers kept as
     * the identifiers WebVTT reads them as, and text that is not WebVTT is not read as it otherwise.
     */
    public function testAVttFileWithoutItsHeaderGetsOne(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHi\n";

        self::assertNull(WebVttWriteBack::of($srt));
        self::assertSame("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHi\n", WebVttWriteBack::of($srt, true)?->withCues($srt));
    }

    /** A byte order mark and Windows line endings are read, and a sign that would close a cue is written as a reference. */
    public function testLayoutIsReadAndAnArrowInTextIsEscaped(): void
    {
        $file = WebVttWriteBack::of("\u{FEFF}WEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nGo -- now\r\n");

        self::assertNotNull($file);
        self::assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nGo --&gt; now &amp; <b>here</b>\n", $file->withCues("1\n00:00:01,000 --> 00:00:02,000\nGo --> now & <b>here</b>\n"));
    }

    /** The fixer gets the cues a player shows, so no row of a cue becomes a block of its own and no timing line becomes text. */
    public function testTheFixerGetsTheCuesAPlayerShows(): void
    {
        $file = WebVttWriteBack::of("WEBVTT\n\n00:01.000 --> 00:03.000\nOne\n  \nTwo\n\n00:04.000 --> 00:05.000\nThree\n00:06.000 --> 00:07.000 align:left\nFour\n");

        self::assertNotNull($file);
        $srt = "1\n00:00:01,000 --> 00:00:03,000\nOne\nTwo\n\n2\n00:00:04,000 --> 00:00:05,000\nThree\n\n3\n00:00:06,000 --> 00:00:07,000\nFour\n";
        self::assertSame($srt, $file->cuesAsSrt());
        self::assertSame(
            "WEBVTT\n\n00:00:01.000 --> 00:00:03.000\nOne\nTwo\n\n00:00:04.000 --> 00:00:05.000\nThree\n\n00:00:06.000 --> 00:00:07.000 align:left\nFour\n",
            $file->withCues($srt),
        );
    }
}
