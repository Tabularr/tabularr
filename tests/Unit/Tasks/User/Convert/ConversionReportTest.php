<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\User\Convert\ConversionReport;
use PHPUnit\Framework\TestCase;

/**
 * What a conversion or remux did, in the words the task monitor shows.
 */
final class ConversionReportTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    public function testAConversionNamesBothContainersAndTheSizeChange(): void
    {
        $report = ConversionReport::of('/tv/Show/ep.mp4', '/tv/Show/.tmp/ep.1a2b3c4d.mkv', 4_000_000_000, 3_600_000_000);

        self::assertSame('Converted MP4 to MKV', $report->summary);
        self::assertSame('3.73 GB to 3.35 GB, 10% smaller', $report->details[0]->text);
    }

    /**
     * The sentence about the sizes says that it states them, which a stored report keeps, so a
     * page that shows the sizes beside the report can leave it out.
     */
    public function testTheSizeSentenceSaysItStatesTheSizes(): void
    {
        $report = ConversionReport::of('/tv/Show/ep.mp4', '/tv/Show/.tmp/ep.1a2b3c4d.mkv', 4_000_000_000, 3_600_000_000);

        self::assertTrue($report->details[0]->sizes);
        $stored = FileReport::fromJson($report->toJson(), $problem);
        self::assertNull($problem);
        self::assertInstanceOf(FileReport::class, $stored);
        self::assertTrue($stored->details[0]->sizes);
        self::assertFalse(FileReportDetail::text('Another sentence.')->sizes);
        self::assertTrue($stored->details[0]->withFormats([['kind' => 'video', 'format' => 'AVC']])->withWordsMapped(static fn(string $text): string => $text)->sizes);
    }

    public function testARemuxKeepsItsContainer(): void
    {
        $report = ConversionReport::of('/tv/Show/ep.mkv', '/tv/Show/.tmp/ep.1a2b3c4d.mkv', 1_000, 1_001);

        self::assertSame('Remuxed MKV', $report->summary);
        self::assertStringEndsWith('about the same size', $report->details[0]->text);
    }

    /** A size that could not be read leaves the size line out rather than guessing. */
    public function testAnUnknownSizeLeavesTheSizeOut(): void
    {
        self::assertSame([], ConversionReport::of('/a.avi', '/b.mkv', null, 10)->details);
    }

    /** Dry runs name the container change and measure only the source size. */
    #[\PHPUnit\Framework\Attributes\DataProvider('dryContainers')]
    public function testADryRunNamesTheSourceSize(string $from, string $to, string $summary): void
    {
        $source = $this->createTemporaryDirectory('conversion-report') . '/Movie.' . $from;
        file_put_contents($source, str_repeat('x', 1024));
        $report = ConversionReport::wouldConvert($source, $to);
        self::assertSame($summary, $report->summary);
        self::assertSame('Source size: 1.00 KB', $report->details[0]->text);
        self::assertSame('text', $report->details[0]->kind);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function dryContainers(): iterable
    {
        yield 'mkv' => ['mp4', 'mkv', 'Would convert MP4 to MKV'];
        yield 'mp4' => ['mkv', 'mp4', 'Would convert MKV to MP4'];
        yield 'remux' => ['mkv', 'mkv', 'Would remux MKV'];
    }

}
