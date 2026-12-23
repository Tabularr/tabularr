<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tmdb\TmdbTitles;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchLookup;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderLocale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * A series' runtime is the usual length of its regular episodes. TMDB answers many series with an
 * empty `episode_run_time`, and one last episode, which is often a finale of double length, never
 * stands for the others.
 */
final class TmdbSeriesRuntimeTest extends TestCase
{
    /** @return iterable<string, array{list<int>, list<int|null>|null, int|null, float|null}> The list TMDB keeps, the lengths of season 1, the last episode's, and the runtime in minutes. */
    public static function lengths(): iterable
    {
        yield 'an empty list with a finale of double length' => [[], null, 44, null];
        yield 'an empty list with a season in the answer' => [[], [22, 23, 22, 21, 22], 44, 22.0];
        yield 'a series with one episode' => [[], [95], 95, 95.0];
        yield 'episodes with no length' => [[], [null, 0, null], 44, null];
        yield 'episodes with no length and a list' => [[45], [null, null], 90, 45.0];
        yield 'a list the episodes do not agree with' => [[60], [22, 22, 22], 44, 22.0];
        yield 'an anime with a few short episodes' => [[], [24, 24, 24, 24, 12, 12], 48, 24.0];
        yield 'an anime with as many short episodes as long ones' => [[], [12, 24, 12, 24], 24, 24.0];
    }

    /**
     * @param list<int> $list
     * @param list<int|null>|null $season
     */
    #[DataProvider('lengths')]
    public function testTheRuntimeIsTheUsualLengthOfTheEpisodes(array $list, ?array $season, ?int $last, ?float $minutes): void
    {
        $title = TmdbTitleMapper::title(self::answer(1, 'Show', $list, $season, $last), MediaKind::Series, 'US');

        self::assertSame($minutes === null ? null : $minutes * 60, $title->durationSeconds);
    }

    /** The season comes along in the candidate's own request, and only for a series whose lengths are asked for. */
    public function testASeasonComesAlongWithNoFurtherRequest(): void
    {
        $body = (string) json_encode(self::answer(2316, 'The Office', [], [22, 23], 51));
        $response = ['ok' => true, 'status' => 200, 'error' => null, 'errno' => 0, 'content_type' => 'application/json', 'body' => $body, 'headers' => ['content-type' => 'application/json']];
        $http = new ScriptedHttpClient([$response, $response, $response]);
        $clock = new RecordingSleeper();
        $titles = new TmdbTitles(new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger())));
        $connection = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', str_repeat('a', 32), '');
        $locale = new MetadataProviderLocale('en-US', 'US');

        $answers = $titles->titles($connection, [
            ['kind' => MediaKind::Series, 'id' => '2316', 'locale' => $locale, 'credits' => true, 'episodeLengths' => true],
            ['kind' => MediaKind::Series, 'id' => '2316', 'locale' => $locale],
            ['kind' => MediaKind::Movie, 'id' => '949', 'locale' => $locale, 'episodeLengths' => true],
        ], new MetadataProviderPass());

        $appended = array_map(static function (array $sent): array {
            parse_str((string) parse_url($sent['url'], PHP_URL_QUERY), $query);

            return explode(',', (string) (is_string($query['append_to_response'] ?? null) ? $query['append_to_response'] : ''));
        }, $http->sent);
        self::assertCount(3, $http->sent, 'One request for each title, as before.');
        self::assertSame([true, false, false], array_map(static fn(array $appends): bool => in_array('season/1', $appends, true), $appended));
        self::assertLessThanOrEqual(TmdbEpisodeMapper::SEASON_APPEND_CAP, count($appended[0]));
        self::assertSame(1380.0, $answers[0]->getValue()->durationSeconds);
    }

    /**
     * The three series named The Office against files of 22 minutes in a folder that names no year.
     * The one of 2005 stands first, though its last episode is more than twice as long as the others.
     */
    public function testTheOfficeOf2005StandsFirstAgainstFilesOf22Minutes(): void
    {
        $answers = [
            '2996'   => self::answer(2996, 'The Office', [30], [29, 29, 29, 29, 29, 29], 48, '2001-07-09'),
            '2316'   => self::answer(2316, 'The Office', [], [23, 22, 22, 22, 22, 22], 51, '2005-03-24'),
            '255778' => self::answer(255778, 'The Office', [], [26, 27, 26, 26, 27, 27, 26, 27], 27, '2024-10-18'),
        ];
        $lookup = new class ($answers) implements MatchLookup {
            /** @param array<array-key, array<string, mixed>> $answers */
            public function __construct(private readonly array $answers) {}

            public function retries(): array
            {
                return [];
            }

            public function search(array $requests): array
            {
                $found = [];
                foreach (['255778' => 2024, '2316' => 2005, '2996' => 2001] as $id => $year) {
                    $found[] = new MetadataProviderCandidate((string) $id, MediaKind::Series, 'The Office', 'The Office', $year, 'en');
                }

                return array_map(static fn(array $request): array => $found, $requests);
            }

            public function details(array $requests): array
            {
                return array_map(fn(array $request): MatchDetail => MatchDetail::fromTitle(TmdbTitleMapper::title($this->answers[$request['id']], MediaKind::Series, 'US')), $requests);
            }
        };

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'The Office', null, new MatchEvidence([1 => 6], 1324.0, ['en']))], $lookup)[0];
        $runtimes = [];
        foreach ($verdict->candidates as $candidate) {
            $runtimes[$candidate->providerId] = $candidate->signal(MatchSignal::Runtime);
        }

        self::assertSame('2316', $verdict->top()?->providerId, (string) json_encode(array_map(static fn(MatchCandidate $candidate): array => [$candidate->providerId, $candidate->score], $verdict->candidates)));
        self::assertSame(1.0, $runtimes['2316'] ?? null);
        self::assertLessThan(1.0, $runtimes['255778'] ?? null);
        self::assertLessThan(1.0, $runtimes['2996'] ?? null);
    }

    /**
     * @param list<int> $list
     * @param list<int|null>|null $season
     * @return array<string, mixed>
     */
    private static function answer(int $id, string $name, array $list, ?array $season, ?int $last, string $aired = '2005-03-24'): array
    {
        $answer = [
            'id' => $id, 'name' => $name, 'original_name' => $name, 'original_language' => 'en', 'first_air_date' => $aired,
            'episode_run_time' => $list,
            'last_episode_to_air' => ['season_number' => 9, 'episode_number' => 23, 'runtime' => $last],
            'seasons' => [['season_number' => 0, 'episode_count' => 3], ['season_number' => 1, 'episode_count' => count($season ?? [])]],
        ];
        if ($season !== null) {
            $answer['season/1'] = ['season_number' => 1, 'name' => 'Season 1', 'episodes' => array_map(
                static fn(int $index, ?int $minutes): array => ['id' => $id * 100 + $index, 'season_number' => 1, 'episode_number' => $index + 1, 'name' => 'Episode ' . ($index + 1), 'runtime' => $minutes],
                array_keys($season),
                $season,
            )];
        }

        return $answer;
    }
}
