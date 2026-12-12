<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\ExternalIdScheme;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/** TMDB's answer for a TheTVDB episode id: the episode of the series asked about, and no other. */
final class TmdbEpisodeIdsTest extends TestCase
{
    public function testAnIdNamesTheEpisodeOfTheSeriesAskedAbout(): void
    {
        $http = TmdbFixtures::client([
            self::answer('{"movie_results":[],"tv_episode_results":[{"id":63056,"show_id":1399,"season_number":1,"episode_number":1}]}'),
            self::answer('{"tv_episode_results":[{"id":70001,"show_id":555}]}'),
            self::answer('{"tv_episode_results":[]}'),
        ]);
        $episodes = $this->episodes($http);

        $answers = $episodes->episodeIds($this->connection(), [
            4 => ['seriesId' => '1399', 'episodeId' => '3254641'],
            5 => ['seriesId' => '1399', 'episodeId' => '9'],
            6 => ['seriesId' => '1399', 'episodeId' => '10'],
        ], new MetadataProviderPass());

        self::assertSame(ExternalIdScheme::Tvdb, $episodes->convertsFrom());
        self::assertSame([4 => '63056', 5 => '', 6 => ''], array_map(static fn($answer): string => $answer->getValue(), $answers), 'An episode of another show is none.');
        self::assertStringContainsString('/find/3254641?', $http->sent[0]['url']);
        self::assertStringContainsString('external_source=tvdb_id', $http->sent[0]['url']);
    }

    /**
     * A TheTVDB episode TMDB links to two episodes of the series is no link, so the match of a file
     * Sonarr manages waits for a person rather than take either one (owner, 2026-12-12).
     */
    public function testAnIdTmdbLinksToTwoEpisodesOfTheSeriesNamesNone(): void
    {
        $http = TmdbFixtures::client([
            self::answer('{"tv_episode_results":[{"id":63056,"show_id":1399},{"id":63057,"show_id":1399}]}'),
            self::answer('{"tv_episode_results":[{"id":63056,"show_id":1399},{"id":63056,"show_id":1399},{"id":70001,"show_id":555}]}'),
        ]);

        $answers = $this->episodes($http)->episodeIds($this->connection(), [['seriesId' => '1399', 'episodeId' => '9'], ['seriesId' => '1399', 'episodeId' => '10']], new MetadataProviderPass());

        self::assertSame(['', '63056'], array_map(static fn($answer): string => $answer->getValue(), $answers), 'The one episode named twice is one link.');
    }

    public function testAFailureIsAnsweredForItsOwnId(): void
    {
        $http = TmdbFixtures::client([self::answer('{"status_code":34}', 404), self::answer('{"tv_episode_results":[{"id":7,"show_id":1}]}')]);

        $answers = $this->episodes($http)->episodeIds($this->connection(), [['seriesId' => '1', 'episodeId' => '2'], ['seriesId' => '1', 'episodeId' => '3']], new MetadataProviderPass());

        self::assertSame(MetadataProviderFailure::NotFound, $answers[0]->getFailureReason());
        self::assertSame('7', $answers[1]->getValue());
    }

    private function episodes(ScriptedHttpClient $http): TmdbEpisodes
    {
        $clock = new RecordingSleeper();

        return new TmdbEpisodes(new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger())));
    }

    private function connection(): Connection
    {
        return new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', '0123456789abcdef0123456789abcdef', '');
    }

    /** @return array{ok: bool, status: int, body: string, error: null, errno: int, content_type: string, headers: array<string, string>} */
    private static function answer(string $body, int $status = 200): array
    {
        return ['ok' => $status < 400, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => 0, 'content_type' => 'application/json', 'headers' => ['content-type' => 'application/json']];
    }
}
