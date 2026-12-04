<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\CsvWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Locks the CSV the library lists and reports write: RFC 4180 quoting with CRLF line ends, a
 * byte order mark so Excel reads UTF-8, and an apostrophe before a text cell a spreadsheet
 * would run as a formula.
 */
final class CsvWriterTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{string|int|float|null, string}> */
    public static function cells(): iterable
    {
        yield 'plain text' => ['Alpha', 'Alpha'];
        yield 'empty text' => ['', ''];
        yield 'null' => [null, ''];
        yield 'integer' => [42, '42'];
        yield 'negative integer is a number, not a formula' => [-5, '-5'];
        yield 'float' => [1.5, '1.5'];
        yield 'a name that is not UTF-8' => ["Film \xE9.mkv", "Film \u{FFFD}.mkv"];
        yield 'comma' => ['Hello, World', '"Hello, World"'];
        yield 'quote' => ['Say "Hi"', '"Say ""Hi"""'];
        yield 'newline' => ["One\nTwo", "\"One\nTwo\""];
        yield 'carriage return inside' => ["One\rTwo", "\"One\rTwo\""];
        yield 'equals' => ['=SUM(A1)', "'=SUM(A1)"];
        yield 'plus' => ['+Plus', "'+Plus"];
        yield 'minus text' => ['-5', "'-5"];
        yield 'at sign' => ['@Home', "'@Home"];
        yield 'leading tab' => ["\tTabbed", "\"'\tTabbed\""];
        yield 'leading line feed' => ["\nLine", "\"'\nLine\""];
        yield 'leading space before a formula' => [' =A1', "' =A1"];
        yield 'full-width equals' => ['＝SUM(A1)', "'＝SUM(A1)"];
        yield 'full-width plus' => ['＋1', "'＋1"];
        yield 'full-width minus' => ['－1', "'－1"];
        yield 'full-width at sign' => ['＠A1', "'＠A1"];
        yield 'another full-width sign' => ['～Tilde', '～Tilde'];
        yield 'semicolon' => ['One; Two', '"One; Two"'];
        yield 'formula after a semicolon' => ['x;=1+1;y.mkv', "\"x;'=1+1;y.mkv\""];
        yield 'spaced formula after a semicolon' => ['x;  -2', "\"x;'  -2\""];
        yield 'quoted formula after a semicolon' => ['x;"=1+1;y', "\"x;'\"\"=1+1;y\""];
        yield 'full-width formula after a semicolon' => ['x;＠A1', "\"x;'＠A1\""];
        yield 'formula after a tab' => ["x\t+1", "\"x\t'+1\""];
        yield 'formula on a line of its own' => ["x\n@A1", "\"x\n'@A1\""];
        yield 'formula that starts and follows' => ['=A1;=B1', "\"'=A1;'=B1\""];
        yield 'leading carriage return' => ["\rLine", "\"'\rLine\""];
        yield 'guarded and quoted' => ['=A1,B1', "\"'=A1,B1\""];
        yield 'formula sign later in the text' => ['A=B', 'A=B'];
        yield 'unicode' => ['Amélie', 'Amélie'];
    }

    #[DataProvider('cells')]
    public function testACellIsQuotedAndGuarded(string|int|float|null $value, string $expected): void
    {
        self::assertSame($expected, CsvWriter::cell($value));
    }

    public function testALineJoinsCellsWithCommasAndEndsInCrlf(): void
    {
        self::assertSame("Here,Movie,\"A, B\",2020,\r\n", CsvWriter::line(['Here', 'Movie', 'A, B', 2020, null]));
    }

    public function testTheFileStartsWithAByteOrderMarkAndCountsItsBytesAndRows(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $csv->writeRow(['Title', 'Year']);
        $csv->writeRow(['Alpha', 2020]);

        $bytes = self::assertSucceeded($csv->finish());
        rewind($stream);
        $text = stream_get_contents($stream);

        self::assertSame("\xEF\xBB\xBFTitle,Year\r\nAlpha,2020\r\n", $text);
        self::assertSame(strlen($text), $bytes);
        self::assertSame(2, $csv->rows());
    }

    public function testAFileWithNoRowsHoldsOnlyTheByteOrderMark(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        self::assertSame(3, self::assertSucceeded((new CsvWriter($stream))->finish()));
    }

    public function testRowsBeyondTheBufferAreAllWritten(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $row = [str_repeat('x', 1000), 7];
        for ($i = 0; $i < 600; $i++) {
            $csv->writeRow($row);
        }

        $bytes = self::assertSucceeded($csv->finish());

        self::assertSame(3 + 600 * strlen(CsvWriter::line($row)), $bytes);
        rewind($stream);
        self::assertSame($bytes, strlen((string) stream_get_contents($stream)));
    }

    public function testAStreamThatRefusesTheWriteFails(): void
    {
        $stream = fopen('php://memory', 'rb');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $csv->writeRow(['Title']);

        $result = $csv->finish();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be written', $result->getMessage());
    }
}
