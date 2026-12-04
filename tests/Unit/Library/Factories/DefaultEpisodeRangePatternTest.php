<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Factories;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Scanner\EpisodeParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The range pattern a scan reads by default reads a file of several episodes in each of the six
 * multi-episode styles Sonarr names files with, and reads a quality, a codec, or a bit depth after
 * a hyphen as no episode.
 *
 * The parser is the real one over the factory's own default, so the test proves what a library
 * scan reads when no `library.episode-range-pattern` define is given.
 */
final class DefaultEpisodeRangePatternTest extends TestCase
{
    /** @param list<int> $episodes */
    #[DataProvider('sonarrStyles')]
    public function testEverySonarrMultiEpisodeStyleReadsEveryEpisode(string $filename, array $episodes): void
    {
        $parsed = $this->parser()->parse($filename);

        self::assertSame([1, $episodes], [$parsed->getSeason(), $parsed->getEpisodes()]);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function sonarrStyles(): iterable
    {
        yield 'Extend' => ['Show (2020) - S01E04-05-06 - Title.mkv', [4, 5, 6]];
        yield 'Extend of two' => ['Show (2020) - S01E04-05 - Title.mkv', [4, 5]];
        yield 'Duplicate with a spaced hyphen' => ['Show (2020) - S01E04 - S01E05 - Title.mkv', [4, 5]];
        yield 'Duplicate with dots' => ['Show.2020.S01E04.S01E05.Title.mkv', [4, 5]];
        yield 'Duplicate with a hyphen' => ['Show (2020) - S01E04-S01E05 - Title.mkv', [4, 5]];
        yield 'Repeat' => ['Show (2020) - S01E04E05 - Title.mkv', [4, 5]];
        yield 'Repeat of three' => ['Show (2020) - S01E04E05E06 - Title.mkv', [4, 5, 6]];
        yield 'Scene' => ['Show (2020) - S01E04-E05-E06 - Title.mkv', [4, 5, 6]];
        yield 'Range' => ['Show (2020) - S01E04-06 - Title.mkv', [4, 5, 6]];
        yield 'Prefixed Range' => ['Show (2020) - S01E04-E06 - Title.mkv', [4, 5, 6]];
        yield 'Repeat in lower case' => ['show.s01e04e05.mkv', [4, 5]];
    }

    #[DataProvider('singleEpisodes')]
    public function testANumberAfterAHyphenThatIsNoEpisodeLeavesOneEpisode(string $filename): void
    {
        self::assertSame([4], $this->parser()->parse($filename)->getEpisodes());
    }

    /** @return iterable<string, array{string}> */
    public static function singleEpisodes(): iterable
    {
        yield 'a resolution' => ['Show - S01E04-1080p.mkv'];
        yield 'a bit depth' => ['Show - S01E04-10bit.mkv'];
        yield 'a codec' => ['Show - S01E04-x265.mkv'];
        yield 'another season' => ['Show - S01E04-S02E05.mkv'];
        yield 'a lower number' => ['Show - S01E04-03.mkv'];
        yield 'an absolute number after a spaced hyphen' => ['Show - S01E04 - 016.mkv'];
    }

    public function testAnAbsoluteRangeAfterARepeatIsReadFromWhatFollowsTheEpisodes(): void
    {
        $parsed = $this->parser()->parse('Show - S01E01E02E03 - 001-003.mkv');

        self::assertSame([[1, 2, 3], [1, 2, 3]], [$parsed->getEpisodes(), $parsed->getAbsoluteNumbers()]);
    }

    private function parser(): EpisodeParser
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDefines')->willReturn([]);

        return new EpisodeParser(
            (new LibraryOptionsFactory($runOptions))->create()->getEpisodeRangePattern(),
            self::createStub(LoggerInterface::class),
        );
    }
}
