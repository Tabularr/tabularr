<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\EpisodeParseResult;
use App\Library\ValueObjects\LibraryScanOptions;
use PHPUnit\Framework\TestCase;

final class SeriesEntryParserTest extends TestCase
{
    private const string RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    public function testItReadsTheSeasonTheEpisodesAndTheAbsoluteNumbersFromTheName(): void
    {
        $parser = $this->parser(new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class)));

        $numbers = $parser->parse('/tv/Show/Season 1/Show - S01E02-E03.mkv');

        self::assertSame([1, [2, 3], []], [$numbers->volumeNumber, $numbers->entryNumbers, $numbers->absoluteNumbers]);
    }

    public function testANameWithNoEpisodeCarriesNoVolumeAndNoEntry(): void
    {
        $parser = $this->parser(new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class)));

        $numbers = $parser->parse('/tv/Show/Extras/Behind the Scenes.mkv');

        self::assertSame([null, []], [$numbers->volumeNumber, $numbers->entryNumbers]);
    }

    /** The library path's notations and the season folder reach the episode parser for each file. */
    public function testItAsksTheLibraryNotationsAndTheSeasonFolderForEachFile(): void
    {
        $episodeParser = $this->createMock(EpisodeParser::class);
        $episodeParser->expects(self::exactly(2))->method('parse')
            ->with('Show - 101.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1)
            ->willReturn(new EpisodeParseResult(1, [1], [101]));

        $parser = $this->parser($episodeParser, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED);
        $parser->parse('/tv/Show/Season 1/Show - 101.mkv');
        $numbers = $parser->parse('/tv/Show/Season 1/Show - 101.mkv');

        self::assertSame([1, [1], [101]], [$numbers->volumeNumber, $numbers->entryNumbers, $numbers->absoluteNumbers]);
    }

    /** The episode parser is built once from the run options, which do not change within a process. */
    public function testTheEpisodeParserIsBuiltOnceFromTheRunOptionsPattern(): void
    {
        $factory = $this->createMock(EpisodeParserFactory::class);
        $factory->expects(self::once())->method('create')->with(self::RANGE_PATTERN)
            ->willReturn(new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class)));

        $parser = new SeriesEntryParser(
            $factory,
            $this->optionsFactory(),
            $this->libraryRegistry(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT),
            $this->titlePathResolver(),
            self::createStub(LoggerInterface::class),
        );
        $parser->parse('/tv/Show/Show - S01E01.mkv');
        $parser->parse('/tv/Show/Show - S01E02.mkv');
    }

    private function parser(EpisodeParser $episodeParser, string $notations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT): SeriesEntryParser
    {
        $factory = self::createStub(EpisodeParserFactory::class);
        $factory->method('create')->willReturn($episodeParser);

        return new SeriesEntryParser(
            $factory,
            $this->optionsFactory(),
            $this->libraryRegistry($notations),
            $this->titlePathResolver(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function optionsFactory(): LibraryOptionsFactory
    {
        $factory = self::createStub(LibraryOptionsFactory::class);
        $factory->method('create')->willReturn(new LibraryScanOptions(self::RANGE_PATTERN));

        return $factory;
    }

    private function libraryRegistry(string $notations): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getEpisodeNotationsForPath')->willReturn($notations);

        return $registry;
    }

    /** A season folder reader that answers 1 for a `Season 1` folder and null elsewhere. */
    private function titlePathResolver(): TitlePathResolver
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('extractSeasonNumber')
            ->willReturnCallback(static fn(string $path): ?int => str_contains($path, '/Season 1/') ? 1 : null);

        return $resolver;
    }
}
