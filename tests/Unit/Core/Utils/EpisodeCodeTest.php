<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every code {@see EpisodeCode} writes. The standard codes and the column styles read the cases
 * `app/episode-ordinal` reads, so the browser writes the same code.
 */
final class EpisodeCodeTest extends TestCase
{
    /** @return array<string, list<mixed>> */
    private static function fixture(): array
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/episode-codes.json');
        self::assertNotFalse($text);
        $cases = Json::decodeArrayOrEmpty($text);
        self::assertNotSame([], $cases);

        /** @var array<string, list<mixed>> $cases */
        return $cases;
    }

    public function testAnEpisodeAndASpecial(): void
    {
        foreach (self::fixture()['episode'] as $case) {
            self::assertIsArray($case);
            [$season, $episode, $code] = $case;
            self::assertIsInt($season);
            self::assertIsInt($episode);
            self::assertSame($code, EpisodeCode::episode($season, $episode));
        }
        self::assertSame('S00E05', EpisodeCode::special(5));
    }

    public function testEachColumnStyle(): void
    {
        foreach (self::fixture()['styled'] as $case) {
            self::assertIsArray($case);
            [$season, $episode, $style, $code] = $case;
            self::assertIsInt($season);
            self::assertIsInt($episode);
            self::assertIsString($style);
            self::assertSame($code, EpisodeCode::styled($season, $episode, $style), $style);
        }
        foreach (EpisodeCode::STYLES as $style) {
            self::assertNotSame('', EpisodeCode::styled(1, 1, $style));
        }
    }

    /** A double episode reads one way everywhere, from its first episode to its last. */
    public function testARunOfEpisodes(): void
    {
        self::assertSame('S01E01-E02', EpisodeCode::range(1, 1, 2));
        self::assertSame('S01E01-E02', EpisodeCode::range(1, 2, 1));
        self::assertSame('S01E03', EpisodeCode::range(1, 3, 3));
        self::assertSame('E01-E02', EpisodeCode::range(null, 1, 2));
    }

    /**
     * Every episode of one file, in each style of the media table's column.
     *
     * @param list<array{int|null, int}> $episodes
     */
    #[DataProvider('filesOfEpisodes')]
    public function testTheEpisodesOfOneFile(array $episodes, string $style, string $code): void
    {
        self::assertSame($code, EpisodeCode::ofFile($episodes, $style));
    }

    /** @return iterable<string, array{list<array{int|null, int}>, string, string}> */
    public static function filesOfEpisodes(): iterable
    {
        $two = [[2, 18], [2, 19]];
        yield 'two episodes' => [$two, 'standard', 'S02E18-E19'];
        yield 'two episodes, dotted' => [$two, 'dotted', 'S02.E18-E19'];
        yield 'two episodes, dash' => [$two, 'dash', 'S02 - E18-E19'];
        yield 'two episodes, x padded' => [[[2, 1], [2, 2]], 'x_padded', '02 x 01-02'];
        yield 'two episodes, x plain' => [$two, 'x_plain', '2 x 18-19'];
        yield 'two episodes, numeric' => [[[2, 1], [2, 2]], 'numeric', '2.01-02'];
        yield 'one episode' => [[[2, 18]], 'x_plain', '2 x 18'];
        yield 'a gap between them' => [[[2, 18], [2, 20]], 'x_plain', '2 x 18, 20'];
        yield 'a gap between them in the standard style' => [[[2, 18], [2, 20]], 'standard', 'S02E18, E20'];
        yield 'a run and one more' => [[[2, 18], [2, 19], [2, 21]], 'standard', 'S02E18-E19, E21'];
        yield 'two seasons' => [[[1, 24], [2, 1]], 'standard', 'S01E24, S02E01'];
        yield 'two seasons, x plain' => [[[1, 23], [1, 24], [2, 1], [2, 2]], 'x_plain', '1 x 23-24, 2 x 1-2'];
        yield 'out of order' => [[[2, 19], [2, 18]], 'standard', 'S02E18-E19'];
        yield 'a run given out of order' => [[[2, 5], [2, 4], [2, 6]], 'standard', 'S02E04-E06'];
        yield 'one episode given twice' => [[[1, 3], [1, 3]], 'standard', 'S01E03'];
        yield 'a run without a season' => [[[null, 1], [null, 2]], 'standard', 'E01-E02'];
        yield 'without a season' => [[[null, 18], [null, 20]], 'standard', 'E18, E20'];
        yield 'an album of two discs' => [[[1, 1], [1, 2], [1, 3], [2, 1]], 'x_plain', '1 x 1-3, 2 x 1'];
        yield 'none' => [[], 'standard', ''];
    }

    public function testASeasonAnEpisodeAloneAndAnAbsoluteNumber(): void
    {
        self::assertSame('S01', EpisodeCode::season(1));
        self::assertSame('S100', EpisodeCode::season(100));
        self::assertSame('E07', EpisodeCode::episodeOnly(7));
        self::assertSame('#12', EpisodeCode::absolute(12));
    }

    /** A format another program reads keeps its spelling. */
    public function testTheFormatsOtherProgramsRead(): void
    {
        self::assertSame('S01E02', EpisodeCode::plexmatch(1, 2));
        self::assertSame('S01', EpisodeCode::releaseSeasons(1, 1));
        self::assertSame('S01-S03', EpisodeCode::releaseSeasons(1, 3));
        self::assertSame(['season' => 'S01', 'number' => 'E005'], EpisodeCode::fileNameParts(1, 5, 3));
    }
}
