<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use PHPUnit\Framework\TestCase;

/**
 * Why `mkvmerge -J` could not describe a file. The two documents below are what
 * mkvmerge v102 prints for a missing file and for a file in no format it knows.
 */
final class MkvMergeIdentifyProblemTest extends TestCase
{
    public function testAFileThatCannotBeOpenedReportsMkvmergesError(): void
    {
        $data = ['errors' => ["The file 'x.mkv' could not be opened for reading: open file error.\n"], 'warnings' => []];

        self::assertSame("The file 'x.mkv' could not be opened for reading: open file error.", MkvMergeIdentifyProblem::of($data));
    }

    public function testAFileInNoKnownFormatSaysSo(): void
    {
        $data = ['container' => ['recognized' => false, 'supported' => false], 'errors' => [], 'warnings' => []];

        self::assertStringStartsWith('mkvmerge does not recognize the file as a media container.', (string) MkvMergeIdentifyProblem::of($data));
    }

    public function testADescribedFileHasNoProblem(): void
    {
        self::assertNull(MkvMergeIdentifyProblem::of(['container' => ['recognized' => true], 'errors' => [], 'tracks' => []]));
    }

    public function testRawOutputFallsBackToItsErrorLinesAndThenToTheCallersText(): void
    {
        self::assertSame("Error: not a Matroska file", MkvMergeIdentifyProblem::fromOutput("Error: not a Matroska file\n", 'fallback'));
        self::assertSame('fallback', MkvMergeIdentifyProblem::fromOutput('', 'fallback'));
        self::assertSame(
            "The file 'x.mkv' could not be opened for reading.",
            MkvMergeIdentifyProblem::fromOutput((string) json_encode(['errors' => ["The file 'x.mkv' could not be opened for reading."]]), 'fallback'),
        );
    }
}
