<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ToolOutputExcerpt;
use PHPUnit\Framework\TestCase;

/** The lines of a tool's output that say what went wrong. */
final class ToolOutputExcerptTest extends TestCase
{
    /** ffmpeg redraws its progress with a carriage return, so the error follows a `\r`. */
    public function testProgressIsDroppedAndTheErrorAfterACarriageReturnIsKept(): void
    {
        $output = "frame=  10 fps=0.0 size=1kB\rframe=  20 fps=0.0 size=2kB\r[matroska @ 0x1] Invalid data found when processing input\n";

        self::assertSame(['[matroska @ 0x1] Invalid data found when processing input'], ToolOutputExcerpt::lines($output));
    }

    /** Lines naming an error win over the informational lines around them. */
    public function testDiagnosticLinesAreKeptOverInformationalOnes(): void
    {
        $output = "track 0: Using the output module for 'AAC'.\nWarning: cues out of order.\nThe file has been opened for writing.\nError: no space left.\nMultiplexing took 1 second.\n";

        self::assertSame(['Warning: cues out of order.', 'Error: no space left.'], ToolOutputExcerpt::lines($output));
    }

    /** Output naming no error keeps its last lines, since a tool states its result last. */
    public function testOutputWithoutAnErrorKeepsItsLastLines(): void
    {
        $output = implode("\n", array_map(static fn(int $i): string => 'line ' . $i, range(1, 10)));

        self::assertSame(['line 5', 'line 6', 'line 7', 'line 8', 'line 9', 'line 10'], ToolOutputExcerpt::lines($output));
    }

    /** A long line is cut, and the excerpt stays short enough for a log line. */
    public function testLongOutputIsBounded(): void
    {
        $lines = ToolOutputExcerpt::lines(str_repeat('Error: ' . str_repeat('x', 400) . "\n", 20));

        self::assertLessThanOrEqual(1000, mb_strlen(implode("\n", $lines)));
        self::assertSame(300, mb_strlen($lines[0]));
        self::assertStringEndsWith('…', $lines[0]);
    }

    /** The last diagnostic line leads, because the first line is what a task monitor row shows. */
    public function testTheFailureMessageLeadsWithTheLastDiagnosticLine(): void
    {
        self::assertSame(
            "mkvmerge failed with exit code 2: Error: no space left.\nWarning: cues out of order.",
            ToolOutputExcerpt::failureMessage('mkvmerge', 2, "Warning: cues out of order.\nError: no space left.\n"),
        );
        self::assertSame('ffmpeg failed with exit code 1.', ToolOutputExcerpt::failureMessage('ffmpeg', 1, "\n\n"));
    }
}
