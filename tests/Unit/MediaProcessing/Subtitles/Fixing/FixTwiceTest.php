<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A second Fix Subtitle Files over its own output changes nothing.
 *
 * Each case is a subtitle whose second fix changed it, one per cause. A fix stays one pass:
 * each step leaves what the next run's steps would leave.
 */
final class FixTwiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubFixerPipelineFactory $factory;

    protected function setUp(): void
    {
        $this->factory = SubFixerPipelines::factory();
    }

    /**
     * The sound description moves into a cue of its own after a cue that ends a sentence. It
     * keeps its small letter, as a subtitle writes a sound description, and a second fix
     * changes nothing.
     */
    public function testACueMovedAfterASentenceEndIsSettledByTheFirstFix(): void
    {
        $source = $this->cues([
            [13561, 16369, 'Mr. Smith went to Washington.'],
            [20856, 24749, 'MAN: [shouting] Get out!'],
        ]);

        $once = $this->fix($source);

        self::assertStringContainsString("{\\an8}[shouting]\n", $once);
        self::assertSame($once, $this->fix($once));
    }

    public function testAMergedCueThatEndsInsideTheNextIsMergedWithItToo(): void
    {
        $source = $this->cues([
            [12616, 15327, "- I'm sorry, I- - It's fine."],
            [14722, 18418, 'How are you doing?'],
            [18149, 20609, 'How are you doing?'],
        ]);

        $once = $this->fix($source);

        self::assertSame($once, $this->fix($once));
    }

    public function testAnEmptyCueBoundsNoTimeOfTheCueBeforeIt(): void
    {
        $source = $this->cues([
            [22843, 28580, 'This is a very long line of dialogue that goes on and on well past the usual limit of characters per row for sure'],
            [29962, 36133, '?!'],
        ]);

        $once = $this->fix($source);

        self::assertStringNotContainsString('?!', $once);
        self::assertSame($once, $this->fix($once));
    }

    public function testALyricTheRepairMovesOutOfAnOverlapIsLoweredByTheFirstFix(): void
    {
        $source = $this->cues([
            [3204, 8897, '♪ La la la ♪'],
            [8277, 9031, '♪ La la la ♪'],
            [12023, 18495, 'Hello there.'],
        ]);

        $once = $this->fix($source);

        self::assertStringNotContainsString('{\an8}', $once);
        self::assertSame($once, $this->fix($once));
    }

    /** @param list<array{int, int, string}> $cues */
    private function cues(array $cues): string
    {
        $text = '';
        foreach ($cues as $index => [$start, $end, $body]) {
            $text .= ($index + 1) . "\n" . self::time($start) . ' --> ' . self::time($end) . "\n" . $body . "\n\n";
        }

        return $text;
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    /** @param array<string, bool> $flags */
    private function fix(string $source, array $flags = []): string
    {
        $path = $this->createTemporaryDirectory('fix-twice') . '/cue.en.srt';
        file_put_contents($path, $source);
        $pipeline = $this->factory->create(new SubFixerOptions($flags));
        self::assertTrue($pipeline->isSuccess());
        $srtFile = $this->factory->createSrtFile($pipeline->getValue(), $path);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_end_clean();
        }

        return $srtFile->srtText;
    }
}
