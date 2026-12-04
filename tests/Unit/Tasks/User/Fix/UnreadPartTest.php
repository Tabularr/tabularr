<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\User\Fix\UnreadPart;
use PHPUnit\Framework\TestCase;

final class UnreadPartTest extends TestCase
{
    public function testAWholeSourceLeavesTheReport(): void
    {
        $report = FileReport::summary('Rebuilt the container');

        self::assertSame($report, UnreadPart::reported($report, '', 120.0, 60.0));
    }

    public function testTheLengthsAreSaidWhereBothAreKnownAndDiffer(): void
    {
        $texts = static fn(?float $stated, ?float $kept): array => array_map(
            static fn(FileReportDetail $detail): string => $detail->text,
            UnreadPart::reported(FileReport::summary('Rebuilt'), "The source could not be read to its end\nError during demuxing: Input/output error", $stated, $kept)->details,
        );
        $said = 'The source could not be read to its end. Error during demuxing: Input/output error.';

        self::assertSame([$said, 'The source is 2:00 long and the new file 0:51'], $texts(120.0, 51.04));
        self::assertSame([$said], $texts(120.0, 119.9));
        self::assertSame([$said], $texts(null, 51.04));
        self::assertSame([$said], $texts(120.0, null));
    }
}
