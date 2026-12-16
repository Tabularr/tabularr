<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\NamingFormat;
use App\Config\Model\SonarrSeriesType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The format Sonarr names an episode with, by the type of its series and Sonarr's own exceptions. */
final class SonarrSeriesTypeTest extends TestCase
{
    /** @return iterable<string, array{SonarrSeriesType, int|null, bool, NamingFormat}> */
    public static function episodes(): iterable
    {
        yield 'standard' => [SonarrSeriesType::Standard, 1, true, NamingFormat::StandardEpisode];
        yield 'daily' => [SonarrSeriesType::Daily, 2024, false, NamingFormat::DailyEpisode];
        yield 'a special of a daily series' => [SonarrSeriesType::Daily, 0, false, NamingFormat::StandardEpisode];
        yield 'a daily file whose season is not known' => [SonarrSeriesType::Daily, null, false, NamingFormat::DailyEpisode];
        yield 'anime' => [SonarrSeriesType::Anime, 1, true, NamingFormat::AnimeEpisode];
        yield 'an anime episode without an absolute number' => [SonarrSeriesType::Anime, 1, false, NamingFormat::StandardEpisode];
        yield 'an anime special with an absolute number' => [SonarrSeriesType::Anime, 0, true, NamingFormat::AnimeEpisode];
    }

    #[DataProvider('episodes')]
    public function testEachEpisodeTakesTheFormatSonarrGivesIt(SonarrSeriesType $type, ?int $season, bool $absolute, NamingFormat $expected): void
    {
        self::assertSame($expected, $type->episodeFormat($season, $absolute));
    }

    public function testATypeIsReadFromSonarrsSpelling(): void
    {
        self::assertSame(SonarrSeriesType::Anime, SonarrSeriesType::of('anime'));
        self::assertSame(SonarrSeriesType::Daily, SonarrSeriesType::of(' Daily '));
        foreach ([null, '', 'weekly', 1, ['anime']] as $other) {
            self::assertNull(SonarrSeriesType::of($other));
        }
    }
}
