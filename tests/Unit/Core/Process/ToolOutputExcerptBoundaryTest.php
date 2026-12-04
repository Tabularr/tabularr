<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ToolOutputExcerpt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolOutputExcerptBoundaryTest extends TestCase
{
    #[DataProvider('lineLengths')]
    public function testLineTruncationCountsCharacters(int $length): void
    {
        $line = str_repeat('界', $length);
        $expected = $length > 300 ? str_repeat('界', 299) . '…' : $line;

        self::assertSame([$expected], ToolOutputExcerpt::lines($line));
    }

    /** @return iterable<string, array{int}> */
    public static function lineLengths(): iterable
    {
        yield 'one character' => [1];
        yield 'below limit' => [299];
        yield 'at limit' => [300];
        yield 'above limit' => [301];
    }

    public function testAnExcerptAtTheAggregateLimitKeepsItsOldestLine(): void
    {
        $lines = [str_repeat('a', 98), str_repeat('b', 299), str_repeat('c', 299), str_repeat('d', 300)];

        self::assertSame($lines, ToolOutputExcerpt::lines(implode("\n", $lines)));
        $lines[0] .= 'a';
        self::assertSame(array_slice($lines, 1), ToolOutputExcerpt::lines(implode("\n", $lines)));
    }

    public function testAllProgressFormatsAreRemovedBeforeChoosingDiagnostics(): void
    {
        $output = "  Progress: 50% warning \r#GUI#error\nsize= 20kB failed\r\nframe= 10 invalid\n \t \n final line \n";

        self::assertSame(['final line'], ToolOutputExcerpt::lines($output));
    }

    public function testDiagnosticsKeepTheLastSixLinesInTheirOriginalOrder(): void
    {
        $lines = array_map(static fn(int $number): string => 'Error: ' . $number, range(1, 7));

        self::assertSame(array_slice($lines, 1), ToolOutputExcerpt::lines(implode("\n", $lines)));
        self::assertSame(
            "tool failed with exit code 9: Error: 7\nError: 2\nError: 3\nError: 4\nError: 5\nError: 6",
            ToolOutputExcerpt::failureMessage('tool', 9, implode("\n", $lines)),
        );
        self::assertSame('tool failed with exit code 9: Error: final', ToolOutputExcerpt::failureMessage('tool', 9, 'Error: final'));
        self::assertSame([], ToolOutputExcerpt::lines(''));
    }
}
