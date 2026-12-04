<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\NoBreakText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins which spaces become no-break spaces, from the cases `app/no-break-text` reads too. */
final class NoBreakTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sharedCases(): iterable
    {
        $json = (string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/no-break-text.json');
        /** @var list<array{name: string, html: string, expected: string}> $rows */
        $rows = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $row) {
            yield $row['name'] => [$row['html'], $row['expected']];
        }
    }

    #[DataProvider('sharedCases')]
    public function testItJoinsTheSharedCases(string $html, string $expected): void
    {
        self::assertSame($expected, NoBreakText::html($html));
    }

    #[DataProvider('sharedCases')]
    public function testASecondPassChangesNothing(string $html, string $expected): void
    {
        self::assertSame($expected, NoBreakText::html(NoBreakText::html($html)));
    }

    public function testTheSharedCasesCoverEachRule(): void
    {
        $names = array_keys(iterator_to_array(self::sharedCases()));

        self::assertGreaterThanOrEqual(25, count($names), 'The shared cases file holds too few cases.');
        self::assertContains('a sentence that starts with a number', $names);
        self::assertContains('an entity counts as one character and joins onward', $names);
    }
}
