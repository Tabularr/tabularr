<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RepeatedYear;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** {@see RepeatedYear} keeps a year once where it stands twice in a row, and touches no other year. */
final class RepeatedYearTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'a year twice' => ['Titanic (2002) (2002)', 'Titanic (2002)'];
        yield 'a year three times' => ['Show Name (2024) (2024) (2024)', 'Show Name (2024)'];
        yield 'a year twice before an ID tag' => ['Titanic (2002) (2002) {tmdb-597}', 'Titanic (2002) {tmdb-597}'];
        yield 'a year once' => ['Show Name (2024)', 'Show Name (2024)'];
        yield 'no year' => ['Show Name', 'Show Name'];
        yield 'two different years' => ['Show Name (2024) (2025)', 'Show Name (2024) (2025)'];
        yield 'a number in the title' => ['Blade Runner 2049 (2017)', 'Blade Runner 2049 (2017)'];
        yield 'a title that is a year' => ['2012 (2009)', '2012 (2009)'];
        yield 'a title that is its own year' => ['2012 (2012)', '2012 (2012)'];
    }

    #[DataProvider('names')]
    public function testOnlyTheSameYearTwiceInARowIsKeptOnce(string $name, string $expected): void
    {
        self::assertSame($expected, RepeatedYear::keptOnce($name));
    }
}
