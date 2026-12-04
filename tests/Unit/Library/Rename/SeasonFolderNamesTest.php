<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\SeasonFolderNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SeasonFolderNames::class)]
final class SeasonFolderNamesTest extends TestCase
{
    /** @return iterable<string, array{0: list<string>, 1: int, 2: string}> */
    public static function folders(): iterable
    {
        yield 'a folder the series has keeps its name' => [['Season 02', 'Season 1'], 1, 'Season 1'];
        yield 'the padding of the others' => [['Season 02', 'Season 03'], 1, 'Season 01'];
        yield 'no padding' => [['Season 2', 'Season 3'], 1, 'Season 1'];
        yield 'two digits say nothing of padding' => [['Season 10', 'Season 2'], 1, 'Season 1'];
        yield 'S01' => [['S02', 'S03'], 1, 'S01'];
        yield 'the commonest spelling wins' => [['S02', 'Season 03', 'Season 04'], 1, 'Season 01'];
        yield 'Staffel' => [['Staffel 2'], 12, 'Staffel 12'];
        yield 'Specials is season 0' => [['Specials', 'Season 01'], 0, 'Specials'];
        yield 'season 0 without Specials' => [['Season 01'], 0, 'Season 00'];
        yield 'no season is named after Specials' => [['Specials'], 1, 'Season 01'];
        yield 'no folder at all' => [[], 4, 'Season 04'];
        yield 'another folder says nothing' => [['Extras', 'Season 2'], 1, 'Season 1'];
        yield 'the folder with the most files comes first' => [['Season 01', 'S01'], 1, 'Season 01'];
    }

    /** @param list<string> $folders */
    #[DataProvider('folders')]
    public function testASeasonIsNamedAsTheOthersAre(array $folders, int $season, string $expected): void
    {
        self::assertSame($expected, SeasonFolderNames::of($folders)->nameFor($season));
    }
}
