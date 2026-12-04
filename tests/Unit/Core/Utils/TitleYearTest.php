<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\TitleYear;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TitleYear::class)]
final class TitleYearTest extends TestCase
{
    /** @return iterable<string, array{string, int|null, string}> */
    public static function names(): iterable
    {
        yield 'a name gains its year' => ['Lanternfish', 2019, 'Lanternfish (2019)'];
        yield 'a stored name that ends with its year keeps one' => ['Mommy Dearest (2025)', 2025, 'Mommy Dearest (2025)'];
        yield 'a stored name that ends with another year keeps its own' => ['Battlestar Galactica (2003)', 2004, 'Battlestar Galactica (2003)'];
        yield 'a year inside the name is not the end' => ['1917 (Remastered)', 2019, '1917 (Remastered) (2019)'];
        yield 'a year that is no year in parentheses is not one' => ['Blade Runner (Final Cut)', 1982, 'Blade Runner (Final Cut) (1982)'];
        yield 'space after the stored year still ends the name' => ['Mommy Dearest (2025) ', 2025, 'Mommy Dearest (2025)'];
        yield 'a stored name that ends with its year in square brackets keeps one' => ["Angel's Egg [1985]", 1985, "Angel's Egg [1985]"];
        yield 'a name that is only its year in square brackets keeps one' => ['[1985]', 1985, '[1985]'];
        yield 'a name that is only its year in parentheses keeps one' => ['(2012)', 2012, '(2012)'];
        yield 'a name that is only a number gains its year' => ['2012', 2009, '2012 (2009)'];
        yield 'square brackets that hold no year are not one' => ['Lanternfish [1080]', 2019, 'Lanternfish [1080] (2019)'];
        yield 'a year in other brackets is not the end' => ['Lanternfish {2019}', 2019, 'Lanternfish {2019} (2019)'];
        yield 'no year leaves the name' => ['Lanternfish', null, 'Lanternfish'];
        yield 'a zero year is no year' => ['Lanternfish', 0, 'Lanternfish'];
        yield 'an empty name gains no year' => ['', 2019, ''];
    }

    #[DataProvider('names')]
    public function testANameShowsItsYearOnce(string $title, ?int $year, string $expected): void
    {
        self::assertSame($expected, TitleYear::name($title, $year));
    }
}
