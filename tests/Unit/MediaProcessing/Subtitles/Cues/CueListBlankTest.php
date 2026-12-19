<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;

/**
 * A subtitle is blank when no cue holds text a viewer sees: it has no cues, or every cue holds
 * only spaces, zero-width spaces, or markup, whichever tool made it. Tabularr's own blank track,
 * which Add Blank Forced Subtitle Tracks writes, is one such subtitle.
 */
final class CueListBlankTest extends TestCase
{
    private const string ASS_HEAD = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize\nStyle: Default,Arial,20\n\n[Events]\n"
        . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";

    /** @return iterable<string, array{string, string, bool}> */
    public static function subtitles(): iterable
    {
        foreach (BlankSubtitleFormat::cases() as $format) {
            yield "Tabularr's own blank " . $format->value . ' track' => [$format->contents(), $format->value, true];
        }
        yield 'an SRT cue of spaces' => ["1\n00:00:01,000 --> 00:00:02,000\n   \n\n2\n00:00:03,000 --> 00:00:04,000\n\u{00A0}\n", 'srt', true];
        yield 'an SRT cue of markup' => ["1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n2\n00:00:03,000 --> 00:00:04,000\n<font color=\"#ffffff\">\u{200B}</font>\n", 'srt', true];
        yield 'an SRT file of no cues' => ['', 'srt', true];
        yield 'an ASS event of override tags' => [self::ASS_HEAD . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\an8}{\\alpha&HFF&}\n", 'ass', true];
        yield 'an ASS file of no events' => [self::ASS_HEAD, 'ass', true];
        yield 'a WebVTT cue of a zero-width space and a word joiner' => ["WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n\u{200B}\u{2060}\n", 'vtt', true];
        yield 'a WebVTT file of a header alone' => ["WEBVTT\n", 'vtt', true];
        yield 'an SRT with one spoken line' => ["1\n00:00:01,000 --> 00:00:02,000\n \n\n2\n00:00:03,000 --> 00:00:04,000\n<i>Hello.</i>\n", 'srt', false];
        yield 'an ASS with one spoken line' => [self::ASS_HEAD . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\i1}Hello{\\i0}\n", 'ass', false];
        yield 'a WebVTT with one spoken line' => ["WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n<v Anna>Hello.\n", 'vtt', false];
        yield 'an SRT whose only text is a dash' => ["1\n00:00:01,000 --> 00:00:02,000\n-\n", 'srt', false];
    }

    #[DataProvider('subtitles')]
    public function testASubtitleIsBlankWhenNoCueHoldsVisibleText(string $contents, string $extension, bool $blank): void
    {
        $result = CueListLoaderFactory::real()->fromText($contents, $extension);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertSame($blank, $result->getValue()->isBlank());
    }

    public function testAnEmptyListIsBlank(): void
    {
        self::assertTrue((new CueList([]))->isBlank());
    }
}
