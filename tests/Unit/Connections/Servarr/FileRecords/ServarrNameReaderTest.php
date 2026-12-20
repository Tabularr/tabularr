<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\FileRecords;

use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\FileRecords\ServarrNameReader;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a file name states is told from what Sonarr and Radarr assume for it. The answers are the ones a
 * lab Sonarr 4.0.20 and Radarr 6.3.0 gave to these names.
 */
final class ServarrNameReaderTest extends TestCase
{
    private const array UNKNOWN = ['quality' => ['quality' => ['id' => 0, 'name' => 'Unknown', 'source' => 'unknown', 'resolution' => 0], 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]], 'languages' => [['id' => 0, 'name' => 'Unknown']], 'releaseGroup' => null];

    /** @var list<string> The names the media manager was asked about. */
    private array $asked = [];

    /**
     * A title's own words are not read as a release's, and a name of nothing but titles and numbers asks nobody.
     *
     * @param list<string> $titles
     */
    #[DataProvider('names')]
    public function testWhatTheMediaManagerIsAskedAbout(string $type, string $name, array $titles, ?string $asked): void
    {
        $reading = $this->reader(self::UNKNOWN)->details($this->context($type), $name, $titles)->getValue();

        self::assertSame($asked === null ? [] : [$asked], $this->asked);
        self::assertSame([null, null, null, ''], [$reading->quality, $reading->revision, $reading->languages, $reading->releaseGroup]);
    }

    /** @return iterable<string, array{string, string, list<string>, string|null}> */
    public static function names(): iterable
    {
        yield 'a name of titles and numbers' => ['sonarr', '28 Days Haunted - S01E02 - Get Out!.mkv', ['28 Days Haunted', 'Get Out!'], null];
        yield 'a name with the year and an ID' => ['sonarr', '28 Days Haunted (2022) {tvdb-425144} - S01E02.mkv', ['28 Days Haunted', '(2022)'], null];
        yield 'two episodes' => ['sonarr', 'Show.S01E02-E03.Pilot.mkv', ['Show', 'Pilot'], null];
        yield 'a title written with dots' => ['sonarr', 'The.German.Show.S01E01.mkv', ['The German Show'], null];
        yield 'an air date' => ['sonarr', 'Show - 2024-01-31 - Pilot.mkv', ['Show', 'Pilot'], null];
        yield 'an absolute number' => ['sonarr', 'Show - 012.mkv', ['Show'], null];
        yield 'a quality' => ['sonarr', 'Show - S02E07 - Pilot [WEBDL-1080p]-GRP.mkv', ['Show', 'Pilot'], 'Show - S01E01 -   [WEBDL-1080p]-GRP.webm'];
        yield 'a group in front' => ['sonarr', '[GRP] Show - 12 [1080p].mkv', ['Show'], '[GRP] Show - 12 [1080p].webm'];
        yield 'a movie' => ['radarr', 'The French Dispatch (2021).mkv', ['The French Dispatch'], null];
        yield 'a movie with an edition' => ['radarr', 'Alien (1979) {edition-Director\'s Cut} [tmdbid-348].mkv', ['Alien'], 'Movie (2000) {edition-Director\'s Cut}  .webm'];
        yield 'a name without the title' => ['radarr', 'Bluray-1080p.mkv', ['Alien'], 'Movie (2000) Bluray-1080p.webm'];
    }

    /** Names that differ in their numbers alone are asked about once, however many files a season has. */
    public function testNamesOfOneFormAreAskedAboutOnce(): void
    {
        $reader = $this->reader(self::UNKNOWN);
        foreach (range(1, 20) as $number) {
            self::assertTrue($reader->details($this->context(), sprintf('Show - S01E%02d [1080p]-GRP.mkv', $number), ['Show'])->isSuccess());
        }

        self::assertCount(1, $this->asked);
    }

    /**
     * @param array<string, mixed> $info
     * @param array{string|null, bool, bool, int|null, int, string} $wanted
     */
    #[DataProvider('answers')]
    public function testWhatTheNameStates(string $name, array $info, array $wanted): void
    {
        $reading = $this->reader($info + self::UNKNOWN)->details($this->context(), $name, ['Show'])->getValue();

        self::assertSame($wanted, [$reading->quality['name'] ?? null, $reading->hasSource, $reading->hasResolution, $reading->revision['version'] ?? null, count($reading->languages ?? []), $reading->releaseGroup]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array{string|null, bool, bool, int|null, int, string}}> */
    public static function answers(): iterable
    {
        $quality = static fn(int $id, string $name, string $source, int $resolution, int $version = 1): array => ['quality' => ['quality' => ['id' => $id, 'name' => $name, 'source' => $source, 'resolution' => $resolution], 'revision' => ['version' => $version, 'real' => 0, 'isRepack' => false]]];
        yield 'a source and a resolution' => ['Show S01E01 WEBDL-1080p.mkv', $quality(3, 'WEBDL-1080p', 'web', 1080), ['WEBDL-1080p', true, true, null, 0, '']];
        yield 'a resolution alone, which Sonarr takes for television' => ['Show S01E01 1080p.mkv', $quality(9, 'HDTV-1080p', 'television', 1080), ['HDTV-1080p', false, true, null, 0, '']];
        yield 'television itself' => ['Show S01E01 HDTV-1080p.mkv', $quality(9, 'HDTV-1080p', 'television', 1080), ['HDTV-1080p', true, true, null, 0, '']];
        yield 'a source alone, whose resolution Sonarr guesses' => ['Show S01E01 BluRay.mkv', $quality(6, 'Bluray-720p', 'bluray', 720), ['Bluray-720p', true, false, null, 0, '']];
        yield 'a proper alone' => ['Show S01E01 PROPER.mkv', $quality(0, 'Unknown', 'unknown', 0, 2), [null, true, false, 2, 0, '']];
        yield 'a language and a group' => ['Show S01E01 GERMAN-GRP.mkv', ['languages' => [['id' => 4, 'name' => 'German']], 'releaseGroup' => 'GRP'], [null, true, false, null, 1, 'GRP']];
    }

    public function testEpisodesOfAPlainNumberAreFoundWithoutSonarr(): void
    {
        $reader = $this->reader(self::UNKNOWN);
        $episodes = self::episodes();

        self::assertSame([12], $reader->episodes($this->context(), 7, 'Show - S01E02.mkv', $episodes)->getValue());
        self::assertSame([12, 13], $reader->episodes($this->context(), 7, 'Show - S01E02-E03.mkv', $episodes)->getValue());
        self::assertSame([12, 13], $reader->episodes($this->context(), 7, 'Show - S01E02E03.mkv', $episodes)->getValue());
        self::assertSame([1], $reader->episodes($this->context(), 7, 'Show - S00E01.mkv', $episodes)->getValue());
        self::assertSame([], $reader->episodes($this->context(), 7, 'Show - S05E01.mkv', $episodes)->getValue());
        self::assertSame([], $this->asked);
    }

    /** Release names of such a series count otherwise than TheTVDB does, and Sonarr knows how. */
    public function testEpisodesOfASeriesWithNumbersOfItsOwnAreAskedOfSonarr(): void
    {
        $episodes = self::episodes();
        $episodes[1]['sceneEpisodeNumber'] = 9;

        self::assertSame([13], $this->reader(self::UNKNOWN, [['id' => 13]])->episodes($this->context(), 7, 'Show - S01E02.mkv', $episodes)->getValue());
        self::assertSame(['Show - S01E02.mkv'], $this->asked);
    }

    /**
     * @param array<string, mixed> $info
     * @param list<int> $wanted
     */
    #[DataProvider('numbers')]
    public function testEpisodesAreFoundByTheNumbersSonarrReadsWhenItDoesNotKnowTheTitle(array $info, array $wanted): void
    {
        self::assertSame($wanted, $this->reader($info, seriesId: 0)->episodes($this->context(), 7, 'Another title 12.mkv', self::episodes())->getValue());
    }

    /** @return iterable<string, array{array<string, mixed>, list<int>}> */
    public static function numbers(): iterable
    {
        yield 'a season and episodes' => [['seasonNumber' => 1, 'episodeNumbers' => [3, 2]], [12, 13]];
        yield 'an absolute number' => [['absoluteEpisodeNumbers' => [22]], [12]];
        yield 'an air date' => [['airDate' => '2024-01-03'], [13]];
        yield 'nothing' => [[], []];
    }

    public function testAMediaManagerThatDoesNotAnswerIsAFailureAndIsAskedAgain(): void
    {
        $client = $this->createMock(ServarrFileRecordClient::class);
        $client->expects(self::exactly(2))->method('parse')->willReturn(Result::dependencyFailure('Lab Sonarr did not answer'));
        $reader = new ServarrNameReader($client);

        foreach (['first', 'second'] as $attempt) {
            self::assertTrue($reader->details($this->context(), 'Show S01E01 1080p.mkv', ['Show'])->isFailure(), $attempt);
        }
    }

    /** @return list<array<string, mixed>> */
    private static function episodes(): array
    {
        $of = static fn(int $id, int $season, int $number): array => ['id' => $id, 'seasonNumber' => $season, 'episodeNumber' => $number, 'absoluteEpisodeNumber' => $season > 0 ? $number + 20 : null, 'airDate' => sprintf('2024-%02d-%02d', max(1, $season), $season > 0 ? $number : 28)];

        return [$of(11, 1, 1), $of(12, 1, 2), $of(13, 1, 3), $of(1, 0, 1)];
    }

    /**
     * @param array<string, mixed> $info
     * @param list<array<string, mixed>> $episodes
     */
    private function reader(array $info, array $episodes = [], int $seriesId = 7): ServarrNameReader
    {
        $client = self::createStub(ServarrFileRecordClient::class);
        $client->method('parse')->willReturnCallback(function (ServarrContext $context, string $name) use ($info, $episodes, $seriesId): Result {
            $this->asked[] = $name;

            return Result::successWithArray(['series' => $seriesId > 0 ? ['id' => $seriesId] : null, 'episodes' => $episodes, ($context->isRadarr() ? 'parsedMovieInfo' : 'parsedEpisodeInfo') => $info]);
        });

        return new ServarrNameReader($client);
    }

    private function context(string $type = 'sonarr'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/Show', 'http://lab', 'key', 5, 'Lab', connectionKey: $type);
    }
}
