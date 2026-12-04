<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbEpisodes;
use App\Connections\Tmdb\TmdbTitles;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * The requests TMDB's titles and episodes send: each in its own locale, and a group's episodes
 * with the crew of the series' seasons.
 */
final class TmdbEpisodesTest extends TestCase
{
    private const array GROUP = ['groups' => [['name' => 'Arc', 'order' => 1, 'episodes' => [['id' => 11, 'name' => 'One', 'season_number' => 1, 'order' => 0]]]]];

    /** A group's episodes carry no crew, so the seasons that hold them are asked beside it. */
    public function testAnEpisodeGroupTakesItsCrewFromTheSeasons(): void
    {
        $http = TmdbFixtures::client([
            self::answer(['groups' => [['name' => 'Arc', 'order' => 1, 'episodes' => [
                ['id' => 12, 'name' => 'Two', 'season_number' => 1, 'order' => 0, 'overview' => 'The second.'],
                ['id' => 11, 'name' => 'One', 'season_number' => 1, 'order' => 1, 'overview' => ''],
            ]]]]),
            self::answer(['id' => 5, 'season/1' => ['season_number' => 1, 'episodes' => [
                ['id' => 11, 'episode_number' => 1, 'crew' => [
                    ['name' => 'Ann Lee', 'job' => 'Director', 'department' => 'Directing'],
                    ['name' => 'Ben Cho', 'job' => 'Teleplay', 'department' => 'Writing'],
                    ['name' => 'Ben Cho', 'job' => 'Story', 'department' => 'Writing'],
                    ['name' => 'Cam Roe', 'job' => 'Producer', 'department' => 'Production'],
                ]],
                ['id' => 12, 'episode_number' => 2, 'crew' => []],
            ]]]),
        ]);

        $list = $this->episodes($http)->episodes($this->connection(), [
            ['id' => '5', 'order' => new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Arc', 'g-1'), 'seasons' => [1], 'locale' => new MetadataProviderLocale('en-US', 'US')],
        ], new MetadataProviderPass())[0]->getValue();

        self::assertCount(2, $http->sent, 'One request for the group and one for the seasons.');
        self::assertSame(
            [['Two', 'The second.', [], []], ['One', '', ['Ann Lee'], ['Ben Cho']]],
            array_map(static fn(MetadataProviderEpisode $episode): array => [$episode->name, $episode->overview, $episode->directors, $episode->writers], $list->episodes),
        );
    }

    public function testAnAbsoluteNumberingKeepsEachEpisodesPlotAndCrew(): void
    {
        $http = TmdbFixtures::client([self::answer(['id' => 5, 'season/1' => ['season_number' => 1, 'overview' => 'A season.', 'episodes' => [
            ['id' => 11, 'episode_number' => 1, 'overview' => 'An episode.', 'crew' => [['name' => 'Ann Lee', 'job' => 'Director', 'department' => 'Directing']]],
        ]]])]);

        $list = $this->episodes($http)->episodes($this->connection(), [
            ['id' => '5', 'order' => new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'), 'seasons' => [1], 'locale' => new MetadataProviderLocale('en-US', 'US')],
        ], new MetadataProviderPass())[0]->getValue();

        self::assertSame('A season.', $list->seasons[0]->overview);
        self::assertSame([1, 'An episode.', ['Ann Lee']], [$list->episodes[0]->absoluteNumber, $list->episodes[0]->overview, $list->episodes[0]->directors]);
    }

    /** @return iterable<string, array{int}> */
    public static function errors(): iterable
    {
        yield 'an error' => [500];
        yield 'not found' => [404];
    }

    /** The seasons only add the crew, so a group TMDB answers stands without them. */
    #[DataProvider('errors')]
    public function testAGroupWhoseSeasonsAnswerWithAnErrorKeepsItsEpisodes(int $status): void
    {
        $http = TmdbFixtures::client([self::answer(self::GROUP), self::answer(['status_code' => 11], $status)]);

        $answer = $this->ask($http);

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame([['One', []]], array_map(static fn(MetadataProviderEpisode $episode): array => [$episode->name, $episode->directors], $answer->getValue()->episodes));
    }

    /** A caller that scores an order reads its places alone, one request. */
    public function testAGroupAskedForItsPlacesAloneAsksNoSeasons(): void
    {
        $http = TmdbFixtures::client([self::answer(self::GROUP)]);

        $answer = $this->ask($http, placesOnly: true);

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertCount(1, $http->sent);
        self::assertCount(1, $answer->getValue()->episodes);
    }

    /** A request TMDB did not answer fails the list, and the next pass asks for both again. */
    public function testAGroupWhoseSeasonsGetNoAnswerFails(): void
    {
        $http = TmdbFixtures::client([self::answer(self::GROUP), ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out', 'errno' => 28, 'content_type' => '']]);

        $answer = $this->ask($http);

        self::assertTrue($answer->isFailure());
        self::assertSame(MetadataProviderFailure::Unreachable, $answer->getFailureReason());
    }

    /** One call asks one id in two languages, and each answer is read in its own country. */
    public function testOneIdIsAskedInTwoLocalesInOneCall(): void
    {
        $http = TmdbFixtures::client([
            self::answer(['id' => 5, 'name' => 'Heat', 'overview' => 'A heist.', 'tagline' => 'Hot.', 'content_ratings' => ['results' => [['iso_3166_1' => 'US', 'rating' => 'TV-14'], ['iso_3166_1' => 'ES', 'rating' => '16']]]]),
            self::answer(['id' => 5, 'name' => 'Calor', 'overview' => 'Un robo.', 'tagline' => '', 'content_ratings' => ['results' => [['iso_3166_1' => 'US', 'rating' => 'TV-14'], ['iso_3166_1' => 'ES', 'rating' => '16']]]]),
        ]);
        $titles = new TmdbTitles($this->client($http));

        $answers = $titles->titles($this->connection(), [
            ['kind' => MediaKind::Series, 'id' => '5', 'locale' => new MetadataProviderLocale('en-US', 'US')],
            ['kind' => MediaKind::Series, 'id' => '5', 'locale' => new MetadataProviderLocale('es-ES', 'ES')],
        ], new MetadataProviderPass());

        self::assertStringContainsString('language=en-US', $http->sent[0]['url']);
        self::assertStringContainsString('language=es-ES', $http->sent[1]['url']);
        self::assertSame(
            [['Heat', 'A heist.', 'Hot.', 'TV-14'], ['Calor', 'Un robo.', '', '16']],
            array_map(static fn($answer): array => [$answer->getValue()->title, $answer->getValue()->overview, $answer->getValue()->tagline, $answer->getValue()->certification], $answers),
        );
    }

    /** @return Result<MetadataProviderEpisodeList> */
    private function ask(ScriptedHttpClient $http, bool $placesOnly = false): Result
    {
        return $this->episodes($http)->episodes($this->connection(), [
            ['id' => '5', 'order' => new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Arc', 'g-1'), 'seasons' => [1], 'locale' => new MetadataProviderLocale('en-US', 'US'), 'placesOnly' => $placesOnly],
        ], new MetadataProviderPass())[0];
    }

    private function episodes(ScriptedHttpClient $http): TmdbEpisodes
    {
        return new TmdbEpisodes($this->client($http));
    }

    private function client(ScriptedHttpClient $http): TmdbClient
    {
        $clock = new RecordingSleeper();

        return new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger()));
    }

    private function connection(): Connection
    {
        return new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', '0123456789abcdef0123456789abcdef', '');
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, status: int, body: string, error: null, errno: int, content_type: string, headers: array<string, string>}
     */
    private static function answer(array $body, int $status = 200): array
    {
        return ['ok' => $status < 400, 'status' => $status, 'body' => (string) Json::encodeValue($body), 'error' => null, 'errno' => 0, 'content_type' => 'application/json', 'headers' => ['content-type' => 'application/json']];
    }
}
