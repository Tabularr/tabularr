<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\CountFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies the count fixture shared with the browser formatter. */
final class CountFormatterTest extends TestCase
{
    /** @return iterable<string, array{int, string, string, string, string}> */
    public static function sharedFormats(): iterable
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/count-formats.json');
        self::assertNotFalse($json);
        /** @var list<array{count: int, formatted: string, singular: string, plural: string, text: string}> $rows */
        $rows = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(12, $rows);
        foreach ($rows as $index => $row) {
            yield (string) $index => [$row['count'], $row['formatted'], $row['singular'], $row['plural'], $row['text']];
        }
    }

    #[DataProvider('sharedFormats')]
    public function testSharedFormats(int $count, string $formatted, string $singular, string $plural, string $text): void
    {
        self::assertSame($formatted, CountFormatter::format($count));
        self::assertSame($text, CountFormatter::withNoun($count, $singular, $plural));
        self::assertSame($text, $formatted . ' ' . CountFormatter::noun($count, $singular, $plural));
    }
}
