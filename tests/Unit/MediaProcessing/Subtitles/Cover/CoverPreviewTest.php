<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cover\CoverAssWriter;
use App\MediaProcessing\Subtitles\Cover\CoverPreview;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Cover\CoverText;
use App\MediaProcessing\Subtitles\Cover\CoverTiming;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CoverPreviewFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * @phpstan-import-type CoverPreviewData from CoverPreview
 *
 * The cover stage on its own and after the fix. Every option set starts from the task's
 * defaults, as the task passes them.
 */
final class CoverPreviewTest extends TestCase
{
    private const string NBSP = "\u{00A0}";

    /** Two short two-line subtitles half a second apart. */
    private const string TWO_CUES = "1\n00:00:01,000 --> 00:00:02,000\nHello\nthere\n\n2\n00:00:02,500 --> 00:00:03,500\nGood\nmorning\n";

    private CoverPreview $preview;

    protected function setUp(): void
    {
        $this->preview = CoverPreviewFactory::create($this->config(), self::createStub(DisplayUtils::class));
    }

    /** Without the fix, each line keeps its row and the measured timing closes the short gap. */
    public function testWithoutTheFixTheLinesStayAndTheGapCloses(): void
    {
        $data = $this->cover(self::TWO_CUES, [CoverTaskOptions::FIX_FIRST => false]);

        self::assertSame('', $data['refused']);
        self::assertEquals($data['before'], $data['fixed']);
        self::assertStringContainsString(
            "\nDialogue: 0,0:00:00.80,0:00:02.30,Default,,0,0,0,," . self::row('Hello') . '\N' . self::row('there') . "\n"
            . 'Dialogue: 0,0:00:02.30,0:00:03.70,Default,,0,0,0,,' . self::row('Good') . '\N' . self::row('morning') . "\n",
            $data['afterText'],
        );
        self::assertSame([$data['fixed']->cues[0]->index], $data['bridgedIndexes']);
    }

    /** The task defaults run Advanced One-Line Reshape first, which joins the short rows onto one line. */
    public function testFixFirstShapesEachSubtitleTowardOneLine(): void
    {
        $data = $this->cover(self::TWO_CUES, []);

        self::assertSame('', $data['refused']);
        self::assertStringContainsString(',' . self::row('Hello there') . "\n", $data['afterText']);
        self::assertStringContainsString(',' . self::row('Good morning') . "\n", $data['afterText']);
    }

    /** Fixed is what the fix writes, After is Fixed with cover timing, and the script writes After. */
    public function testEachStageReadsThePreviousOne(): void
    {
        $options = CoverBurnedInSubtitles::DEFAULTS;
        $data = $this->cover(self::TWO_CUES, []);

        $fixed = CueListLoaderFactory::real()->fromText($this->fixedText(self::TWO_CUES, $options), 'srt', 'episode.en.srt')->getValue();
        $timed = (new CoverTiming())->apply($fixed, CoverTaskOptions::timing($options));
        $script = (new CoverAssWriter())->write((new CoverText())->events($timed->cues, CoverTaskOptions::text($options)), CoverTaskOptions::style($options));
        self::assertTrue($script->isSuccess(), $script->getMessage());

        self::assertEquals($fixed, $data['fixed']);
        self::assertEquals($timed->cues, $data['after']);
        self::assertSame($script->getValue(), $data['afterText']);
    }

    public function testTheBoxOptionsReachTheStyleLine(): void
    {
        $data = $this->cover(self::TWO_CUES, [CoverTaskOptions::BOTTOM_MARGIN => 40, CoverTaskOptions::FONT_SIZE => 24, CoverTaskOptions::BOLD => false]);

        self::assertStringContainsString("\nStyle: Default,Arial,24.0,&H00FFFFFF,&H0000FFFF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,3,3.0,0.0,2,10,10,40,1\n", $data['afterText']);
    }

    public function testASubtitleWithNoVisibleTextHasNothingToCover(): void
    {
        $data = $this->cover("1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n2\n00:00:03,000 --> 00:00:04,000\n<b></b>\n", [CoverTaskOptions::FIX_FIRST => false]);

        self::assertSame(CoverPreview::NOTHING_TO_COVER, $data['refused']);
        self::assertSame('', $data['afterText']);
    }

    public function testAFixThatWouldEmptyTheSubtitleIsRefused(): void
    {
        $data = $this->cover("1\n00:00:01,000 --> 00:00:03,000\n:)\n", ['clean_first' => false]);

        self::assertSame(FixPreview::REFUSED_EMPTY, $data['refused']);
        self::assertSame('', $data['afterText']);
    }

    /** Cover Burned-In Subtitles previews a staged SRT output and a trashed SRT copy as SRT files. */
    public function testAStagedOrTrashedSrtFileIsCovered(): void
    {
        foreach (['/media/Show/.tmp/.episode.a1b2c3d4.en.srt.tabularr-part', '/media/.trash/Show/episode.en.srt.trashed'] as $name) {
            $result = $this->preview->fromText(self::TWO_CUES, $name, CoverBurnedInSubtitles::DEFAULTS);

            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
        }
    }

    public function testAnInvalidStyleAndAFileThatIsNotSrtFail(): void
    {
        $badColor = $this->preview->fromText(self::TWO_CUES, 'episode.en.srt', [...CoverBurnedInSubtitles::DEFAULTS, CoverTaskOptions::BOX_COLOR => 'black']);
        $notSrt = $this->preview->fromText(self::TWO_CUES, 'episode.en.ass', CoverBurnedInSubtitles::DEFAULTS);

        self::assertTrue($badColor->isFailure());
        self::assertTrue($notSrt->isFailure());
    }

    /**
     * @param array<string, mixed> $options Over the task's defaults.
     * @return CoverPreviewData
     */
    private function cover(string $source, array $options): array
    {
        $result = $this->preview->fromText($source, 'episode.en.srt', [...CoverBurnedInSubtitles::DEFAULTS, ...$options]);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param array<string, mixed> $options */
    private function fixedText(string $source, array $options): string
    {
        $fixed = (new FixPreviewFactory($this->config(), self::createStub(DisplayUtils::class)))->preview->fromText($source, 'episode.en.srt', $options);
        self::assertTrue($fixed->isSuccess(), $fixed->getMessage());

        return $fixed->getValue()['afterText'];
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));

        return $config;
    }

    private static function row(string $text): string
    {
        return self::NBSP . $text . self::NBSP;
    }
}
