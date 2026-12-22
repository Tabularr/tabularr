<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Conversion\AssToSrtPolicy;
use App\MediaProcessing\Subtitles\Conversion\ConvertPreview;
use App\MediaProcessing\Subtitles\Conversion\SrtToAssFormatter;
use App\MediaProcessing\Subtitles\Conversion\VttToSrtPolicy;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

final class ConvertPreviewTest extends TestCase
{
    private const string SRT = "1\n00:00:40,120 --> 00:00:41,530\n{\an8}<i>Top</i>\n\n";
    private const string ASS = "[Script Info]\nTitle: Test\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour\nStyle: Default,Arial,20,&H00FFFFFF\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:40.12,0:00:41.53,Default,,0,0,0,,{\\an8\\fnGeorgia}{\\i1}Top{\\i0}\n";
    private const string VTT = "WEBVTT\n\n00:00:40.120 --> 00:00:41.530\nTop\n";

    public function testAllDirectionsReturnParsableAfterBytes(): void
    {
        $preview = self::preview();
        foreach ([
            ['test.ass', self::ASS, 'srt', '00:00:40,120', '{\an8}<i>Top</i>'],
            ['test.vtt', self::VTT, 'srt', '00:00:40,120', 'Top'],
            ['test.srt', self::SRT, 'ass', '0:00:40.12', '{\an8}{\i1}Top{\i0}'],
        ] as [$name, $text, $target, $time, $content]) {
            $result = $preview->fromText($text, $name, $target);
            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
            $data = $result->getValue();
            self::assertSame(1, $data['before']->count());
            self::assertSame(1, $data['after']->count());
            self::assertStringContainsString($time, $data['afterText']);
            self::assertStringContainsString($content, $data['afterText']);
        }
    }

    /**
     * View and Edit Subtitles converts a staged output and a trash copy by the format before the
     * ending their waiting or trashed name adds.
     */
    public function testAStagedOrTrashedFileConvertsAsItsOwnFormat(): void
    {
        foreach (['/media/Show/.tmp/.Show.a1b2c3d4.en.ass.tabularr-part', '/media/.trash/Show/Show.en.ass.trashed'] as $name) {
            $result = self::preview()->fromText(self::ASS, $name, 'srt');

            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
            self::assertStringContainsString('00:00:40,120', $result->getValue()['afterText'], $name);
        }
    }

    /**
     * An SRT or WebVTT source is converted with every text correction, as the conversion
     * tasks read it, and a cue changed by a correction alone is listed as corrected.
     */
    public function testACorrectedCueIsListedAsAChange(): void
    {
        foreach ([
            ['test.vtt', "WEBVTT\n\n00:00:40.120 --> 00:00:41.530\n¶ Sing ¶\n", 'srt', '♪ Sing ♪'],
            ['test.srt', "1\n00:00:40,120 --> 00:00:41,530\n¶ Sing ¶\n", 'ass', '♪ Sing ♪'],
        ] as [$name, $text, $target, $content]) {
            $result = self::preview()->fromText($text, $name, $target);

            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
            self::assertSame('¶ Sing ¶', $result->getValue()['before']->cues[0]->text, $name);
            self::assertStringContainsString($content, $result->getValue()['afterText'], $name);
            self::assertSame([['index' => 1, 'kind' => 'corrected', 'reason' => 'Corrects music notes.']], $result->getValue()['changes'], $name);
        }
    }

    public function testASSPreviewNamesDroppedEffectsAndKeptPosition(): void
    {
        $result = self::preview()->fromText(self::ASS, 'test.ass', 'srt');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('effects_dropped', $result->getValue()['changes'][0]['kind']);
        self::assertContains('Karaoke timing', $result->getValue()['drops']);
        self::assertContains('Top position', $result->getValue()['keeps']);
    }

    /** A cue identifier, a note, and a style block are no line of any cue, and WebVTT's own tags and entities do not reach SubRip. */
    public function testWebVttBlocksAndTagsDoNotReachTheSrt(): void
    {
        $vtt = "WEBVTT\n\nSTYLE\n::cue { color: yellow }\n\nNOTE a note\nspanning two lines\n\nintro\n00:00:01.000 --> 00:00:02.000 align:start position:10%\nHello\n\n"
            . "2\n00:00:03.000 --> 00:00:04.000\n<v Bob>World</v> <c.yellow>yes</c> &amp; <i>no</i>\n\nNOTE between cues\n\n"
            . "third-cue\n00:00:05.000 --> 00:00:06.500\nKaraoke <00:00:05.500>word &lrm;\n\n00:07.000 --> 00:08.000\nNo hours\n";

        $result = self::preview()->fromText($vtt, 'test.vtt', 'srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nHello\n\n2\n00:00:03,000 --> 00:00:04,000\nWorld yes & <i>no</i>\n\n"
            . "3\n00:00:05,000 --> 00:00:06,500\nKaraoke word \u{200E}\n\n4\n00:00:07,000 --> 00:00:08,000\nNo hours\n",
            $result->getValue()['afterText'],
        );
    }

    /** An SSA file is read by the ASS rules and converts to SRT, and only to SRT. */
    public function testAnSsaFileConvertsToSrtByTheAssRules(): void
    {
        $ssa = "[Script Info]\nScriptType: v4.00\n\n[V4 Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\nStyle: Default,Arial,20,16777215,255,0,0,0,0,1,2,0,2,10,10,10,0,1\n\n[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: Marked=0,0:00:40.12,0:00:41.53,Default,,0,0,0,,{\\i1}Top{\\i0}\n";

        $result = self::preview()->fromText($ssa, 'test.ssa', 'srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['after']->count());
        self::assertStringContainsString('00:00:40,120', $result->getValue()['afterText']);
        self::assertStringContainsString('<i>Top</i>', $result->getValue()['afterText']);
        self::assertSame([true, false], [ConvertPreview::converts('ssa', 'srt'), ConvertPreview::converts('ssa', 'ass')]);
    }

    public function testUnsupportedDirectionIsRefused(): void
    {
        self::assertTrue(self::preview()->fromText(self::VTT, 'test.vtt', 'ass')->isFailure());
    }

    public function testSrtPreviewNamesItsKeptTopPosition(): void
    {
        $result = self::preview()->fromText(self::SRT, 'test.srt', 'ass');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('position_kept', $result->getValue()['changes'][0]['kind']);
        self::assertContains('Bold', $result->getValue()['keeps']);
        self::assertSame(['Font colors'], $result->getValue()['drops']);
    }

    /**
     * The shape of a streaming service's ASS: italics and the top line come from the event's
     * style, a chapter note is a Comment event, and a sign carries a vector drawing.
     */
    public function testAssStylesCommentsAndDrawingsBecomeWhatAPlayerShowed(): void
    {
        $text = "[Script Info]\nPlayResX: 640\nPlayResY: 360\n\n[V4+ Styles]\n"
            . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            . "Style: Default,Roboto,26,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,1,1.3,0,2,20,20,23,1\n"
            . "Style: Italics,Roboto,26,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,-1,0,0,100,100,0,0,1,1.3,0,2,20,20,23,1\n"
            . "Style: Top,Roboto,26,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1.3,0,8,20,20,23,1\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Comment: 0,0:00:00.00,0:10:00.00,Default,,0,0,0,,Part A\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Italics,,0,0,0,,The narrator speaks.\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Top,,0,0,0,,Someone off screen.\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Plain words{\\i1} and a thought{\\r}.\n"
            . "Dialogue: 0,0:00:07.00,0:00:08.00,Default,,0,0,0,,{\\an7\\p1\\pos(10,10)}m 0 0 l 100 0 100 100 0 100{\\p0}\n";

        $result = self::preview()->fromText($text, 'show.ass', 'srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\n<i>The narrator speaks.</i>\n\n"
            . "2\n00:00:03,000 --> 00:00:04,000\n{\\an8}Someone off screen.\n\n"
            . "3\n00:00:05,000 --> 00:00:06,000\nPlain words<i> and a thought</i>.\n",
            $result->getValue()['afterText'],
        );
    }

    public function testSrtToAssKeepsTextThatLooksLikeATagAndSetsThe1080pCanvas(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nI <3 you and x < y, <b>bold</b> <u>under</u> <font color=\"red\">red</font>\n\n";

        $result = self::preview()->fromText($text, 'show.srt', 'ass');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $after = $result->getValue()['afterText'];
        self::assertStringContainsString("PlayResX: 1920\nPlayResY: 1080\n", $after);
        self::assertStringContainsString(',,I <3 you and x < y, {\b1}bold{\b0} {\u1}under{\u0} red' . "\n", $after);
    }

    public static function preview(): ConvertPreview
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $reader = new SubtitleFileReader($logger, $normalizer);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $parser = new SubtitleParser($handler, $reader, $srt, new AssParsingRule($lineFactory, $strings), new VttParsingRule($srt, $handler));

        return new ConvertPreview(
            $parser,
            $normalizer,
            new AssToSrtPolicy(),
            new VttToSrtPolicy(),
            new SrtFormattingPolicy($logger, $strings),
            new SrtToAssFormatter(),
            new CueListAdapter(new CueFactory(new CueAnalyzer())),
            new TaskRunFileFactory(),
            $handler,
            new CueTextCorrector($logger),
        );
    }
}
