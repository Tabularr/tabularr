<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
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
        self::assertSame('S02E04-E06', EpisodeCode::ofEpisodes(2, [5, 4, 6]));
        self::assertSame('', EpisodeCode::ofEpisodes(2, []));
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
