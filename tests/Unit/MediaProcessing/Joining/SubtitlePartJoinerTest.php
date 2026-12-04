<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Joining\PartSubtitleProblem;
use App\MediaProcessing\Joining\SubtitlePartJoiner;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use PHPUnit\Framework\TestCase;

/** One subtitle per part becomes one, with each part's times moved to where the part starts. */
final class SubtitlePartJoinerTest extends TestCase
{
    private const string ASS_HEAD = "[Script Info]\nTitle: One\nPlayResX: 640\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize\nStyle: Default,Arial,20\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";

    public function testSrtCuesMoveAndAreNumberedAgain(): void
    {
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n\n3\n00:00:11,026 --> 00:00:12,026\nThree\n",
            $this->joined([
                "\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:02,000\r\nOne\r\n\r\n2\r\n00:00:03,000 --> 00:00:04,000\r\nTwo\r\n\r\n",
                "1\n00:00:01,000 --> 00:00:02,000\nThree",
            ], 'srt'),
        );
    }

    /** Two parts in two encodings join in one, as UTF-8. */
    public function testEachTextIsReadInItsOwnEncoding(): void
    {
        $joined = $this->joined([
            "1\n00:00:01,000 --> 00:00:02,000\nCaf\xE9\n",
            "\xFF\xFE" . mb_convert_encoding("1\n00:00:01,000 --> 00:00:02,000\nnaïve\n", 'UTF-16LE', 'UTF-8'),
        ], 'srt');

        self::assertStringContainsString('Café', $joined);
        self::assertStringContainsString('naïve', $joined);
    }

    /** A part with no forced lines has an empty forced file. */
    public function testAnEmptyFileAddsNothing(): void
    {
        self::assertSame("1\n00:00:11,026 --> 00:00:12,026\nTwo\n", $this->joined(['', "1\n00:00:01,000 --> 00:00:02,000\nTwo\n"], 'srt'));
        self::assertSame('', $this->joined(['', " \n"], 'srt'));
    }

    public function testVttKeepsOneHeader(): void
    {
        self::assertSame(
            "WEBVTT\n\nSTYLE\n::cue { color: lime }\n\n00:01.000 --> 00:02.000 line:0\nOne\n\na\n00:11.026 --> 00:12.026\nTwo\n",
            $this->joined([
                "WEBVTT\n\nSTYLE\n::cue { color: lime }\n\n00:01.000 --> 00:02.000 line:0\nOne\n",
                "WEBVTT\n\na\n00:01.000 --> 00:02.000\nTwo\n",
            ], 'vtt'),
        );
    }

    public function testVttStylesThatDifferRefuse(): void
    {
        $this->assertRefused(PartSubtitleProblem::StylesDiffer, [
            "WEBVTT\n\n00:01.000 --> 00:02.000\nOne\n",
            "WEBVTT\n\nSTYLE\n::cue { color: lime }\n\n00:01.000 --> 00:02.000\nTwo\n",
        ], 'vtt');
    }

    public function testAssEventsFollowAndANewStyleIsAdded(): void
    {
        $joined = $this->joined([
            self::ASS_HEAD . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,One, two\n",
            str_replace("Style: Default,Arial,20\n", "Style: Default,Arial,20\nStyle: Sign,Arial,30\n", self::ASS_HEAD)
                . "Dialogue: 0,0:00:01.00,0:00:02.00,Sign,,0,0,0,,Three\nComment: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,note\n",
        ], 'ass');

        self::assertSame(
            str_replace("Style: Default,Arial,20\n", "Style: Default,Arial,20\nStyle: Sign,Arial,30\n", self::ASS_HEAD)
                . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,One, two\nDialogue: 0,0:00:11.03,0:00:12.03,Sign,,0,0,0,,Three\nComment: 0,0:00:13.03,0:00:14.03,Default,,0,0,0,,note\n",
            $joined,
        );
    }

    public function testAssPartsOneSetOfStylesCannotServeRefuse(): void
    {
        $event = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,One\n";
        foreach ([
            'a style of two looks'     => ['Style: Default,Arial,20', 'Style: Default,Arial,40'],
            'another resolution'       => ['PlayResX: 640', 'PlayResX: 1920'],
            'another event layout'     => ['MarginV, Effect, Text', 'Effect, MarginV, Text'],
            'another style layout'     => ['Format: Name, Fontname, Fontsize', 'Format: Name, Fontsize, Fontname'],
        ] as [$from, $to]) {
            $this->assertRefused(PartSubtitleProblem::StylesDiffer, [self::ASS_HEAD . $event, str_replace($from, $to, self::ASS_HEAD) . $event], 'ass');
        }
    }

    public function testWindows1251PartsJoinInCyrillic(): void
    {
        $part = "1\n00:00:01,000 --> 00:00:02,000\n" . iconv('UTF-8', 'CP1251', "Привет, как дела?\nЯ не знаю, где он.") . "\n";

        self::assertStringContainsString('Привет, как дела?', $this->joined([$part, $part], 'srt'));
    }

    public function testPartsWhoseCodePageIsAGuessRefuse(): void
    {
        $part = "1\n00:00:01,000 --> 00:00:02,000\n" . iconv('UTF-8', 'CP1253', "Γεια σου, τι κάνεις;\nΔεν ξέρω πού είναι.\nΑυτό έγινε πριν πολύ καιρό.") . "\n";

        $this->assertRefused(PartSubtitleProblem::UnknownEncoding, [$part, $part], 'srt');
        self::assertStringContainsString('Γεια σου', (string) $this->joiner()->join([$part, $part], [0.0, 10.0], 'srt', 'Movie.el.srt')->getValue());
    }

    public function testATextWithNoTimesRefuses(): void
    {
        $this->assertRefused(PartSubtitleProblem::NoTiming, ["1\n00:00:01,000 --> 00:00:02,000\nOne\n", "not a subtitle\n"], 'srt');
    }

    /** @param list<string> $texts */
    private function joined(array $texts, string $extension): string
    {
        $result = $this->joiner()->join($texts, [0.0, 10.026], $extension);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param list<string> $texts */
    private function assertRefused(PartSubtitleProblem $problem, array $texts, string $extension): void
    {
        $result = $this->joiner()->join($texts, [0.0, 10.026], $extension);

        self::assertTrue($result->isFailure());
        self::assertSame($problem, $result->getFailureReason());
    }

    private function joiner(): SubtitlePartJoiner
    {
        return new SubtitlePartJoiner(new SubtitleRetimer(), new SubtitleTextNormalizer(self::createStub(LoggerInterface::class)));
    }
}
