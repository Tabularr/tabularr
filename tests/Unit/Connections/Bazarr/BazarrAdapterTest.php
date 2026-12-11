<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Bazarr;

use App\Config\Model\MediaKind;
use App\Connections\Bazarr\BazarrApi;
use App\Connections\Bazarr\BazarrConnectionTester;
use App\Connections\Bazarr\BazarrDetector;
use App\Connections\Bazarr\BazarrDownloadHistory;
use App\Connections\Bazarr\BazarrFollowedManagers;
use App\Connections\Bazarr\BazarrSubtitleHistory;
use App\Connections\Bazarr\BazarrSubtitleRejection;
use App\Connections\Bazarr\BazarrSubtitleResync;
use App\Connections\Bazarr\BazarrWebhookSetup;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRefusal;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncTicket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * The Bazarr adapter speaks Bazarr's API as its source reads at 1.5.4 and 1.6.2: the key in the
 * `X-API-KEY` header, the version from `/api/system/status`, the history of an episode or a
 * movie, and the settings that hold the Sonarr, the Radarr, and the webhook it calls.
 */
final class BazarrAdapterTest extends TestCase
{
    private const string KEY = 'bazarr-test-key-0123456789abcdef';

    public function testTheTestReadsTheVersionWithTheKeyInItsHeader(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"data":{"bazarr_version":"1.6.2","sonarr_version":"4.0.15"}}')]);
        $result = (new BazarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('bazarr', ['type' => 'bazarr', 'address' => 'fixture.invalid', 'port' => 6767, 'api_key' => self::KEY], []);

        self::assertTrue($result->isSuccess());
        $headers = $fixture->requests[0][2];
        self::assertIsArray($headers);
        self::assertSame(
            ['Connected to Bazarr 1.6.2.', '1.6.2', 'http://fixture.invalid:6767/api/system/status', true],
            [$result->getValue()->message, $result->getValue()->version, $fixture->requests[0][1], in_array('X-API-KEY: ' . self::KEY, $headers, true)],
        );
    }

    public function testAKeyBazarrRefusesFailsTheTest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('Unauthorized', 401)]);
        $result = (new BazarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('bazarr', ['type' => 'bazarr', 'address' => 'fixture.invalid', 'api_key' => 'wrong'], []);

        self::assertSame([false, 'Bazarr at fixture.invalid refused the API key.'], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testTheFinderAsksPort6767AndKnowsBazarrByItsPageTitle(): void
    {
        $detector = new BazarrDetector();
        $probes = $detector->probes('192.0.2.5');
        $probe = $probes[0];

        self::assertSame(['http://192.0.2.5:6767/', 6767], [$probe->url, $probe->port]);
        self::assertSame('bazarr', $detector->identify($probe, Fixture::response("<!doctype html><html><head>\n<title>Bazarr</title>"))?->type);
        self::assertNull($detector->identify($probe, Fixture::response('<title>Sonarr</title>')));
        self::assertNull($detector->identify(new DetectionProbe('http://192.0.2.5:6767/', '192.0.2.5', 6767, false, ['bazarr']), Fixture::response('{}')));
    }

    public function testTheHistoryOfTheEpisodeGivesTheProviderTheScoreAndTheMatchesOfTheNewestDownloadOfThePath(): void
    {
        $rows = ['data' => [
            self::historyRow(5, '/tv/Show/Season 1/Show - S01E02.en.srt', 101, null, 'opensubtitlescom'),
            self::historyRow(1, '/tv/Show/Season 1/Show - S01E02.en.srt', 101, '91.67%', 'opensubtitlescom', ['series', 'season', 'episode'], ['release_group']),
            self::historyRow(1, '/tv/Show/Season 1/Show - S01E02.en.srt', 101, '60.0%', 'podnapisi'),
        ]];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($rows))]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([['remote' => '/tv', 'local' => 'S:/media/tv']]),
            new SubtitleDownloadLookup('S:/media/tv/Show/Season 1/Show - S01E02.en.srt', MediaKind::Series, ['101']),
        )->getValue();

        self::assertSame(
            [SubtitleDownloadOutcome::Found, 'opensubtitlescom', 91.67, ['series', 'season', 'episode'], ['release_group'], SubtitleDownloadAction::Downloaded],
            [$answer->outcome, $answer->provider, $answer->score, $answer->matches, $answer->missedMatches, $answer->action],
        );
        self::assertSame(['http://bazarr.invalid:6767/api/episodes/history?length=200'], array_column($fixture->requests, 1), 'The whole history names the download under the id Tabularr holds, so the episode is not asked about.');
    }

    public function testAMovieIsLookedUpByItsRadarrIdAndAnUploadHasNoScore(): void
    {
        $row = self::historyRow(4, '/movies/Film (2020)/Film.en.srt', 0, null, null);
        unset($row['sonarrEpisodeId']);
        $row['radarrId'] = 7;
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$row]]))]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup('/movies/Film (2020)/Film.en.srt', MediaKind::Movie, ['7']),
        )->getValue();

        self::assertSame([SubtitleDownloadOutcome::Found, '', null, SubtitleDownloadAction::Uploaded], [$answer->outcome, $answer->provider, $answer->score, $answer->action]);
        self::assertSame(['http://bazarr.invalid:6767/api/movies/history?length=200'], array_column($fixture->requests, 1));
    }

    public function testADownloadOfThePathUnderAnotherEpisodeIdMeansBazarrFollowsAnotherSonarr(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response((string) json_encode(['data' => [self::historyRow(1, '/tv/Show/Show - S01E02.en.srt', 999, '80%', 'opensubtitlescom')]])),
            Fixture::response('{"data":[]}'),
        ]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/Show/Show - S01E02.en.srt', MediaKind::Series, ['101']),
        )->getValue();

        self::assertSame([SubtitleDownloadOutcome::OtherIds, ''], [$answer->outcome, $answer->provider]);
        self::assertSame(
            ['http://bazarr.invalid:6767/api/episodes/history?length=200', 'http://bazarr.invalid:6767/api/episodes/history?episodeid=101&length=50'],
            array_column($fixture->requests, 1),
            'The history of the id Tabularr holds is asked before the subtitle is said to be under another id.',
        );
    }

    public function testAPathTheHistoryNeverNamesIsNotListed(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"data":[]}')]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/Show/Show - S01E02.en.srt', MediaKind::Series, ['101']),
        )->getValue();

        self::assertSame(SubtitleDownloadOutcome::NotListed, $answer->outcome);
    }

    public function testAHistoryBazarrDoesNotAnswerIsAFailureThatNamesNoKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused')]);
        $result = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/a.srt', MediaKind::Series, ['1']),
        );

        self::assertFalse($result->isSuccess());
        self::assertStringNotContainsString(self::KEY, $result->getMessage() . implode("\n", $fixture->diagnostics()));
    }

    /**
     * A pass reads the whole history once, whatever number of subtitles it asks about, because
     * that answer is the same for each of them, and then the history of each episode it did not
     * find there.
     */
    public function testAPassOfTwentySubtitlesBazarrDoesNotListReadsTheWholeHistoryOnce(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"data":[]}')]);
        $lookups = [];
        for ($episode = 1; $episode <= 20; $episode++) {
            $lookups[] = new SubtitleDownloadLookup('/tv/Show/Show - S01E' . $episode . '.en.srt', MediaKind::Series, [(string) (100 + $episode)]);
        }
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))->downloadsOf(self::bazarr([]), $lookups)->getValue();

        self::assertSame(array_fill(0, 20, SubtitleDownloadOutcome::NotListed), array_map(static fn($answer): SubtitleDownloadOutcome => $answer->outcome, $answers));
        $urls = array_column($fixture->requests, 1);
        self::assertSame(1, count(array_filter($urls, static fn(mixed $url): bool => $url === 'http://bazarr.invalid:6767/api/episodes/history?length=200')), 'one read of the whole history');
        self::assertSame(21, count($urls), 'and one read of each episode');
        self::assertSame('http://bazarr.invalid:6767/api/episodes/history?length=200', $urls[0], 'The whole history is read before any episode.');
    }

    /** Episodes and movies have a history each, so a pass that holds both reads each whole history once. */
    public function testAPassReadsTheWholeHistoryOfTheEpisodesAndOfTheMoviesOnceEach(): void
    {
        $movie = self::historyRow(1, '/movies/Film (2020)/Film.en.srt', 0, '95%', 'opensubtitlescom');
        unset($movie['sonarrEpisodeId']);
        $movie['radarrId'] = 7;
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response((string) json_encode(['data' => [
                self::historyRow(1, '/tv/Show/Show - S01E02.en.srt', 102, '91.67%', 'podnapisi'),
                self::historyRow(1, '/tv/Show/Show - S01E01.en.srt', 101, '80%', 'opensubtitlescom'),
            ]])),
            Fixture::response((string) json_encode(['data' => [$movie]])),
        ]);
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))->downloadsOf(self::bazarr([]), [
            3 => new SubtitleDownloadLookup('/tv/Show/Show - S01E01.en.srt', MediaKind::Series, ['101']),
            5 => new SubtitleDownloadLookup('/tv/Show/Show - S01E02.en.srt', MediaKind::Series, ['102']),
            8 => new SubtitleDownloadLookup('/movies/Film (2020)/Film.en.srt', MediaKind::Movie, ['7']),
        ])->getValue();

        self::assertSame([3 => 'opensubtitlescom', 5 => 'podnapisi', 8 => 'opensubtitlescom'], array_map(static fn($answer): string => $answer->provider, $answers), 'Each answer keeps the key of its lookup.');
        self::assertSame(
            ['http://bazarr.invalid:6767/api/episodes/history?length=200', 'http://bazarr.invalid:6767/api/movies/history?length=200'],
            array_column($fixture->requests, 1),
        );
    }

    /**
     * A download of the path under an id Tabularr holds that is older than the newest rows of the
     * whole history is still found in the history of that id.
     */
    public function testASubtitleTheWholeHistoryNoLongerHoldsIsFoundInItsEpisodesHistory(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"data":[]}'),
            Fixture::response((string) json_encode(['data' => [self::historyRow(1, '/tv/Show/Show - S01E02.en.srt', 101, '70%', 'subf2m')]])),
        ]);
        $answer = self::downloadOf($fixture, self::bazarr([]), new SubtitleDownloadLookup('/tv/Show/Show - S01E02.en.srt', MediaKind::Series, ['101']))->getValue();

        self::assertSame([SubtitleDownloadOutcome::Found, 'subf2m'], [$answer->outcome, $answer->provider]);
    }

    /**
     * The rows of the same path under another id are left out of a download found in the whole
     * history, as the history of its own id leaves them out, so a sync of another episode's
     * subtitle at that path is not taken for this one's.
     */
    public function testADownloadFoundInTheWholeHistoryLeavesOutTheRowsOfOtherIds(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $other = self::syncRow($path, '9.0', '1.00');
        $other['sonarrEpisodeId'] = 999;
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$other, self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom')]]))]);
        $answer = self::downloadOf($fixture, self::bazarr([]), new SubtitleDownloadLookup($path, MediaKind::Series, ['101']))->getValue();

        self::assertSame([SubtitleDownloadOutcome::Found, null], [$answer->outcome, $answer->sync]);
    }

    /**
     * When Bazarr stops answering partway through a pass, the subtitles it answered about keep
     * their answers and the pass asks no further, so a Bazarr that went away costs one wait.
     */
    public function testAPassStopsAskingOnceBazarrStopsAnswering(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"data":[]}'),
            Fixture::response('{"data":[]}'),
            Fixture::response('', 0, 'Connection refused'),
        ]);
        $lookups = [];
        for ($episode = 1; $episode <= 5; $episode++) {
            $lookups[] = new SubtitleDownloadLookup('/tv/Show/Show - S01E' . $episode . '.en.srt', MediaKind::Series, [(string) (100 + $episode)]);
        }
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))->downloadsOf(self::bazarr([]), $lookups);

        self::assertTrue($answers->isSuccess());
        self::assertSame([0], array_keys($answers->getValue()), 'Only the first subtitle was answered about.');
        self::assertCount(3, $fixture->requests, 'The whole history, the first episode, and the one call that failed.');
    }

    /**
     * Bazarr can answer the history of one episode with an error of its own while it answers the
     * others. That subtitle is left out of the answer and the pass goes on with the next, because
     * stopping there would leave every subtitle after it unread at every pass, while the
     * subtitle that fails comes first again each time.
     */
    public function testAnErrorBazarrAnswersForOneSubtitleLeavesOutOnlyThatSubtitle(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"data":[]}'),
            Fixture::response('<html><body>Internal Server Error</body></html>', 500),
            Fixture::response('{"data":[]}'),
        ]);
        $lookups = [];
        for ($episode = 1; $episode <= 3; $episode++) {
            $lookups[] = new SubtitleDownloadLookup('/tv/Show/Show - S01E' . $episode . '.en.srt', MediaKind::Series, [(string) (100 + $episode)]);
        }
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))->downloadsOf(self::bazarr([]), $lookups);

        self::assertTrue($answers->isSuccess());
        self::assertSame([1, 2], array_keys($answers->getValue()), 'The subtitles after the one Bazarr failed on are answered.');
        self::assertCount(4, $fixture->requests);
    }

    /**
     * A pass holds the background runner for as long as Bazarr takes to answer it, so a Bazarr
     * that answers each request slowly, but before its time limit, would hold the runner past the
     * 90 seconds after which it counts as stopped. Once the pass's time is up it asks about no
     * further subtitle, and the subtitles it did not reach wait for the next pass, as when Bazarr
     * stops answering partway.
     */
    public function testAPassAsksAboutNoFurtherSubtitleOnceItsTimeIsUp(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"data":[]}')]);
        // Each look at the clock comes six seconds after the one before it, as if each request
        // to Bazarr took six seconds.
        $clock = new class implements MonotonicClock {
            private float $now = 0.0;

            public function now(): float
            {
                $now = $this->now;
                $this->now += 6.0;

                return $now;
            }
        };
        $lookups = [];
        for ($episode = 1; $episode <= 10; $episode++) {
            $lookups[] = new SubtitleDownloadLookup('/tv/Show/Show - S01E' . $episode . '.en.srt', MediaKind::Series, [(string) (100 + $episode)]);
        }
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))
            ->downloadsOf(self::bazarr([]), $lookups, SubtitleReadDeadline::after($clock, 20));

        self::assertTrue($answers->isSuccess());
        self::assertSame([0, 1, 2, 3], array_keys($answers->getValue()), 'The subtitles asked about before the time was up keep their answers.');
        self::assertCount(5, $fixture->requests, 'The whole history and four episodes, and nothing after the time was up.');
    }

    public function testTheNewestSyncOfThePathAfterItsDownloadSaysWhatBazarrsSyncMoved(): void
    {
        $path = '/tv/Show/Season 1/Show - S01E02.en.srt';
        $rows = ['data' => [
            self::syncRow('/tv/Show/Season 1/Show - S01E03.en.srt', '9.0', '1.00'),
            self::syncRow($path, '-1.25', '1.04'),
            self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom'),
            self::syncRow($path, '30.0', '0.00'),
        ]];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($rows))]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup($path, MediaKind::Series, ['101']),
        )->getValue();

        self::assertSame([-1250, 1.04], [$answer->sync?->offsetMs, $answer->sync?->scale]);
    }

    public function testADownloadWithNoSyncAfterItHasNone(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $rows = ['data' => [
            self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom'),
            self::syncRow($path, '3.0', '1.00'),
        ]];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($rows))]);
        $answer = self::downloadOf(
            $fixture,
            self::bazarr([]),
            new SubtitleDownloadLookup($path, MediaKind::Series, ['101']),
        )->getValue();

        self::assertNull($answer->sync);
    }

    public function testRejectingAnEpisodesSubtitleBlacklistsTheDownloadWithBazarrsOwnPath(): void
    {
        $download = self::historyRow(1, '/tv/Show/Show - S01E02.en.hi.srt', 101, '91.67%', 'opensubtitlescom');
        $download['subs_id'] = 'https://www.opensubtitles.com/subtitles/42';
        $download['language'] = ['name' => 'English', 'code2' => 'en', 'code3' => 'eng', 'forced' => false, 'hi' => true];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response('', 200)]);
        $outcome = (self::rejection($fixture))->reject(
            self::bazarr([['remote' => '/tv', 'local' => 'S:/media/tv']]),
            new SubtitleDownloadLookup('S:/media/tv/Show/Show - S01E02.en.hi.srt', MediaKind::Series, ['101']),
        );

        self::assertTrue($outcome->isSuccess(), $outcome->getMessage());
        self::assertSame(SubtitleDownloadOutcome::Found, $outcome->getValue());
        self::assertSame(['request', 'POST', 'http://bazarr.invalid:6767/api/episodes/blacklist'], array_slice($fixture->requests[1], 0, 3));
        parse_str(Cast::toString($fixture->requests[1][4] ?? ''), $form);
        self::assertSame(['seriesid' => '4', 'episodeid' => '101', 'provider' => 'opensubtitlescom', 'subs_id' => 'https://www.opensubtitles.com/subtitles/42',
            'language' => 'en', 'subtitles_path' => '/tv/Show/Show - S01E02.en.hi.srt'], $form);
    }

    public function testRejectingAMovieSubtitleSendsItsRadarrId(): void
    {
        $download = self::historyRow(2, '/movies/Film/Film.en.srt', 0, '75%', 'podnapisi');
        unset($download['sonarrEpisodeId'], $download['sonarrSeriesId']);
        $download['radarrId'] = 7;
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response('', 200)]);
        $outcome = (self::rejection($fixture))->reject(
            self::bazarr([]),
            new SubtitleDownloadLookup('/movies/Film/Film.en.srt', MediaKind::Movie, ['7']),
        );

        self::assertTrue($outcome->isSuccess(), $outcome->getMessage());
        self::assertSame('http://bazarr.invalid:6767/api/movies/blacklist', $fixture->requests[1][2]);
        parse_str(Cast::toString($fixture->requests[1][4] ?? ''), $form);
        self::assertSame(['radarrid' => '7', 'provider' => 'podnapisi', 'subs_id' => 'x', 'language' => 'en', 'subtitles_path' => '/movies/Film/Film.en.srt'], $form);
    }

    public function testASubtitleTheHistoryDoesNotListIsNotRejectedAndNothingIsSent(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"data":[]}')]);
        $outcome = (self::rejection($fixture))->reject(
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/Show/Show - S01E02.en.srt', MediaKind::Series, ['101']),
        );

        self::assertTrue($outcome->isSuccess(), $outcome->getMessage());
        self::assertSame(SubtitleDownloadOutcome::NotListed, $outcome->getValue());
        self::assertCount(2, $fixture->requests);
        self::assertSame('get', $fixture->requests[1][0]);
    }

    public function testARejectionBazarrRefusesIsAFailureWithBazarrsWords(): void
    {
        $download = self::historyRow(1, '/tv/a.en.srt', 101, '91%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response('"Subtitles file not found or permission issue."', 500)]);
        $result = (self::rejection($fixture))->reject(
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/a.en.srt', MediaKind::Series, ['101']),
        );

        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('Subtitles file not found or permission issue.', $result->getCause()?->getMessage() ?? '', 'The log keeps Bazarr\'s own words.');
        self::assertStringNotContainsString(self::KEY, $result->getMessage() . ($result->getCause()?->getMessage() ?? '') . implode("\n", $fixture->diagnostics()));
        self::assertSame(SubtitleManagerRefusal::Declined, $result->getFailureReason(), 'Bazarr declined with its own sentence.');
    }

    /**
     * The words a person reads say in plain words what Bazarr answered, without its address or the
     * HTTP status, and the cause the log appends keeps the full answer.
     */
    public function testARefusalSaysBazarrsAnswerInPlainWordsAndTheLogKeepsTheFullAnswer(): void
    {
        $download = self::historyRow(1, '/tv/a.en.srt', 101, '91%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response('"Subtitles file not found or permission issue."', 500)]);
        $result = (self::rejection($fixture))->reject(
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/a.en.srt', MediaKind::Series, ['101']),
        );

        self::assertTrue($result->isFailure());
        self::assertSame('Bazarr answered that it cannot find the subtitle file or is not allowed to change it.', $result->getMessage());
        $cause = $result->getCause();
        self::assertNotNull($cause);
        self::assertMatchesRegularExpression('~^Bazarr answered http\S+/api/episodes/blacklist\S* with HTTP 500: Subtitles file not found or permission issue\.$~', $cause->getMessage());
    }

    /** Words Tabularr has no plain sentence for are quoted as Bazarr wrote them, and an error with no words says so. */
    public function testOtherRefusalsQuoteBazarrOrSayItGaveNoReason(): void
    {
        foreach (['"The provider is throttled."' => 'Bazarr answered "The provider is throttled."', '' => 'Bazarr answered with an error and gave no reason.'] as $body => $expected) {
            $download = self::historyRow(1, '/tv/a.en.srt', 101, '91%', 'opensubtitlescom');
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response((string) $body, 500)]);
            $result = (self::rejection($fixture))->reject(
                self::bazarr([]),
                new SubtitleDownloadLookup('/tv/a.en.srt', MediaKind::Series, ['101']),
            );

            self::assertTrue($result->isFailure());
            self::assertSame($expected, $result->getMessage());
            self::assertStringContainsString('with HTTP 500', $result->getCause()?->getMessage() ?? '');
        }
    }

    /**
     * A refusal's words come from whatever answers at the connection's address, which can be a
     * proxy whose error page repeats the request. The failure and the log keep the words and
     * leave the connection's key out.
     */
    public function testARefusalWhoseWordsRepeatTheKeyNamesNoKey(): void
    {
        $download = self::historyRow(1, '/tv/a.en.srt', 101, '91%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response((string) json_encode(['data' => [$download]])),
            Fixture::response('"Bad request header X-API-KEY: ' . self::KEY . '"', 400),
        ]);
        $result = (self::rejection($fixture))->reject(
            self::bazarr([]),
            new SubtitleDownloadLookup('/tv/a.en.srt', MediaKind::Series, ['101']),
        );

        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('Bad request header', $result->getMessage());
        self::assertStringNotContainsString(self::KEY, $result->getMessage() . ($result->getCause()?->getMessage() ?? '') . implode("\n", $fixture->diagnostics()));
    }

    /**
     * Bazarr refuses a setting with its validator's words, which name the value it was given, and the
     * webhook's password is an API token of Tabularr. The failure keeps the words without the token.
     */
    public function testASettingsRefusalThatRepeatsTheWebhookPasswordNamesNoToken(): void
    {
        $token = 'tbr_made-up-token-0123456789';
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('general.external_webhook_password must is_type_of str but it is ' . $token . ' in env main', 406),
        ]);
        $written = (new BazarrWebhookSetup(new BazarrApi($fixture->http, $fixture->logger)))
            ->install(self::bazarr([]), 'http://192.0.2.1:7676/hooks/triggers/abc/bazarr', $token);

        self::assertFalse($written->isSuccess());
        self::assertStringContainsString('external_webhook_password must', $written->getMessage());
        self::assertStringNotContainsString($token, $written->getMessage() . implode("\n", $fixture->diagnostics()));
        self::assertStringNotContainsString('made-up-token', $written->getMessage());
    }

    /**
     * Only an answer in Bazarr's own words is Bazarr declining. No answer, a refused key, and a
     * crash's page are faults, which Ask the Subtitle Manager still counts as failures.
     *
     * @return array<string, array{int, string, string|null}>
     */
    public static function faults(): array
    {
        return [
            'no answer'   => [0, '', 'Connection refused'],
            'refused key' => [401, '"Unauthorized"', null],
            'a crash'     => [500, '<!doctype html><title>500 Internal Server Error</title><h1>Internal Server Error</h1>', null],
        ];
    }

    #[DataProvider('faults')]
    public function testARejectionBazarrDidNotDeclineIsNoDecline(int $status, string $body, ?string $error): void
    {
        $download = self::historyRow(1, '/tv/a.en.srt', 101, '91%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode(['data' => [$download]])), Fixture::response($body, $status, $error)]);
        $result = (self::rejection($fixture))->reject(self::bazarr([]), new SubtitleDownloadLookup('/tv/a.en.srt', MediaKind::Series, ['101']));

        self::assertTrue($result->isFailure());
        self::assertNotSame(SubtitleManagerRefusal::Declined, $result->getFailureReason());
    }

    public function testAResyncAsksBazarrsSyncActionAndRemembersTheNewestSyncBefore(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $rows = ['data' => [
            self::syncRow($path, '1.0', '1.00', '11/30/26 10:00:00'),
            self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom'),
        ]];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($rows)), Fixture::response('', 204)]);
        $ticket = (self::resync($fixture))->resync(
            self::bazarr([]),
            new SubtitleDownloadLookup($path, MediaKind::Series, ['101']),
        )->getValue();

        self::assertTrue($ticket->asked());
        self::assertNotSame('', $ticket->syncBefore);
        self::assertSame(['request', 'PATCH', 'http://bazarr.invalid:6767/api/subtitles'], array_slice($fixture->requests[1], 0, 3));
        parse_str(Cast::toString($fixture->requests[1][4] ?? ''), $form);
        self::assertSame(['action' => 'sync', 'language' => 'en', 'path' => $path, 'type' => 'episode', 'id' => '101', 'forced' => 'False', 'hi' => 'False'], $form);
    }

    public function testTheResyncHasEndedWhenANewSyncRowNamesThePath(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $before = self::syncRow($path, '1.0', '1.00', '11/30/26 10:00:00');
        $after = self::syncRow($path, '1.3', '1.00', '11/30/26 10:05:00');
        $download = self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response((string) json_encode(['data' => [$before, $download]])),
            Fixture::response((string) json_encode(['data' => [['job_id' => 4, 'job_name' => 'Syncing ' . $path, 'status' => 'running']]])),
            Fixture::response((string) json_encode(['data' => [$after, $before, $download]])),
        ]);
        $resync = self::resync($fixture);
        $lookup = new SubtitleDownloadLookup($path, MediaKind::Series, ['101']);
        $ticket = new SubtitleResyncTicket(SubtitleDownloadOutcome::Found, BazarrSubtitleResync::syncMarker($before));

        $running = $resync->progress(self::bazarr([]), $lookup, $ticket)->getValue();
        $ended = $resync->progress(self::bazarr([]), $lookup, $ticket)->getValue();

        self::assertFalse($running->ended);
        self::assertSame([true, 1300], [$ended->ended, $ended->shift?->offsetMs]);
    }

    public function testTheResyncEndedWithoutASyncWhenBazarrRunsNoSyncAndWroteNoRow(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $download = self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom');
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response((string) json_encode(['data' => [$download]])),
            Fixture::response((string) json_encode(['data' => [['job_id' => 3, 'job_name' => 'Downloading missing subtitles', 'status' => 'running'], ['job_id' => 4, 'job_name' => 'Syncing ' . $path, 'status' => 'completed']]])),
        ]);
        $progress = (self::resync($fixture))->progress(
            self::bazarr([]),
            new SubtitleDownloadLookup($path, MediaKind::Series, ['101']),
            new SubtitleResyncTicket(SubtitleDownloadOutcome::Found, ''),
        )->getValue();

        self::assertSame([true, null], [$progress->ended, $progress->shift]);
        self::assertSame('http://bazarr.invalid:6767/api/system/jobs', $fixture->requests[1][1]);
    }

    public function testTheResyncWaitsWhileBazarrHasASyncQueuedOrRunning(): void
    {
        $path = '/tv/Show/Show - S01E02.en.srt';
        $download = self::historyRow(1, $path, 101, '91.67%', 'opensubtitlescom');
        foreach (['Syncing /tv/Show/Show - S01E02.en.srt', 'Subtitles synchronization'] as $name) {
            $fixture = new Fixture(self::createStub(HttpClient::class), [
                Fixture::response((string) json_encode(['data' => [$download]])),
                Fixture::response((string) json_encode(['data' => [['job_id' => 4, 'job_name' => $name, 'status' => 'pending']]])),
            ]);
            $progress = (self::resync($fixture))->progress(
                self::bazarr([]),
                new SubtitleDownloadLookup($path, MediaKind::Series, ['101']),
                new SubtitleResyncTicket(SubtitleDownloadOutcome::Found, ''),
            )->getValue();

            self::assertFalse($progress->ended, $name);
        }
    }

    /** @return array<string, mixed> */
    private static function syncRow(string $path, string $offset, string $scale, string $at = '11/30/26 09:00:00'): array
    {
        return self::historyRow(5, $path, 101, null, null) + [
            'description' => 'English subtitles synchronization ended with an offset of ' . $offset . ' seconds and a framerate scale factor of ' . $scale . '.',
            'parsed_timestamp' => $at,
        ];
    }


    public function testTheFollowedSonarrAndRadarrAreTheConnectionsWithTheirKeyOrTheirAddress(): void
    {
        $settings = ['general' => ['use_sonarr' => true, 'use_radarr' => true], 'sonarr' => ['ip' => 'sonarr', 'port' => 8989, 'base_url' => '/', 'ssl' => false, 'apikey' => 'sonarr-key'],
            'radarr' => ['ip' => '192.0.2.9', 'port' => 7878, 'base_url' => '/', 'ssl' => false, 'apikey' => 'radarr-key-bazarr-holds']];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($settings))]);
        $followed = (new BazarrFollowedManagers(new BazarrApi($fixture->http, $fixture->logger)))->followed(self::bazarr([]), [
            new Connection('sonarr-a', 'Sonarr A', 'sonarr', true, '192.0.2.8', 8989, false, '', 'another-key', ''),
            new Connection('sonarr-b', 'Sonarr B', 'sonarr', true, '192.0.2.8', 8990, false, '', 'sonarr-key', ''),
            new Connection('radarr-a', 'Radarr', 'radarr', true, '192.0.2.9', 7878, false, '', 'radarr-key-tabularr-holds', ''),
        ])->getValue();

        self::assertSame(['series' => 'sonarr-b', 'movie' => 'radarr-a'], $followed);
    }

    /** Two connections with one key, as a Sonarr copied from another has, are told apart by the address. */
    public function testOfTwoConnectionsWithTheKeyTheOneWhoseAddressAlsoMatchesIsFollowed(): void
    {
        $settings = ['general' => ['use_sonarr' => true, 'use_radarr' => false], 'sonarr' => ['ip' => '192.0.2.8', 'port' => 8990, 'base_url' => '/', 'ssl' => false, 'apikey' => 'copied-key']];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($settings))]);
        $followed = (new BazarrFollowedManagers(new BazarrApi($fixture->http, $fixture->logger)))->followed(self::bazarr([]), [
            new Connection('sonarr-4', 'Sonarr 4', 'sonarr', true, '192.0.2.8', 8989, false, '', 'copied-key', ''),
            new Connection('sonarr-5', 'Sonarr 5', 'sonarr', true, '192.0.2.8', 8990, false, '', 'copied-key', ''),
        ])->getValue();

        self::assertSame(['series' => 'sonarr-5'], $followed);
    }

    public function testAManagerBazarrDoesNotUseIsFollowedByNone(): void
    {
        $settings = ['general' => ['use_sonarr' => false, 'use_radarr' => true], 'sonarr' => ['ip' => '192.0.2.8', 'port' => 8989, 'apikey' => 'sonarr-key'],
            'radarr' => ['ip' => '192.0.2.250', 'port' => 7878, 'apikey' => 'unknown']];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($settings))]);
        $followed = (new BazarrFollowedManagers(new BazarrApi($fixture->http, $fixture->logger)))->followed(self::bazarr([]), [
            new Connection('sonarr-a', 'Sonarr', 'sonarr', true, '192.0.2.8', 8989, false, '', 'sonarr-key', ''),
        ])->getValue();

        self::assertSame([], $followed);
    }

    public function testTheWebhookIsReadFromTheSettingsAndWrittenWithTheTokenAsItsPassword(): void
    {
        $settings = ['general' => ['use_external_webhook' => true, 'external_webhook_url' => 'http://autopulse:2875/triggers/bazarr', 'external_webhook_username' => 'a', 'external_webhook_password' => 'b']];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($settings)), Fixture::response('', 204)]);
        $setup = new BazarrWebhookSetup(new BazarrApi($fixture->http, $fixture->logger));
        $held = $setup->installed(self::bazarr([]))->getValue();
        $written = $setup->install(self::bazarr([]), 'http://192.0.2.1:7676/hooks/triggers/abc/bazarr', 'tok-secret');

        self::assertSame(['http://autopulse:2875/triggers/bazarr', true, true], [$held?->url, $held?->enabled, $written->isSuccess()]);
        self::assertSame(['request', 'POST', 'http://bazarr.invalid:6767/api/system/settings'], array_slice($fixture->requests[1], 0, 3));
        $body = $fixture->requests[1][4];
        self::assertIsString($body);
        parse_str($body, $form);
        self::assertSame([
            'settings-general-use_external_webhook' => 'true',
            'settings-general-external_webhook_url' => 'http://192.0.2.1:7676/hooks/triggers/abc/bazarr',
            'settings-general-external_webhook_username' => 'token',
            'settings-general-external_webhook_password' => 'tok-secret',
        ], $form);
        self::assertStringNotContainsString('tok-secret', implode("\n", $fixture->diagnostics()));
    }

    public function testAWebhookThatIsOffCallsNothing(): void
    {
        $settings = ['general' => ['use_external_webhook' => false, 'external_webhook_url' => 'http://old.invalid/hook']];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response((string) json_encode($settings))]);
        $held = (new BazarrWebhookSetup(new BazarrApi($fixture->http, $fixture->logger)))->installed(self::bazarr([]))->getValue();

        self::assertSame(['http://old.invalid/hook', false, ''], [$held?->url, $held?->enabled, $held?->calledUrl()]);
    }

    private static function rejection(Fixture $fixture): BazarrSubtitleRejection
    {
        $api = new BazarrApi($fixture->http, $fixture->logger);

        return new BazarrSubtitleRejection(new BazarrSubtitleHistory($api, new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger())), $api);
    }

    private static function resync(Fixture $fixture): BazarrSubtitleResync
    {
        $api = new BazarrApi($fixture->http, $fixture->logger);

        return new BazarrSubtitleResync(new BazarrSubtitleHistory($api, new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger())), $api);
    }

    /**
     * What a pass that asks about this one subtitle answers of it.
     *
     * @return Result<\App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAnswer>
     */
    private static function downloadOf(Fixture $fixture, Connection $connection, SubtitleDownloadLookup $lookup): Result
    {
        $answers = (new BazarrDownloadHistory(new BazarrSubtitleHistory(new BazarrApi($fixture->http, $fixture->logger), new \App\Core\Utils\ResultHandler($fixture->logger))))->downloadsOf($connection, [$lookup]);
        if ($answers->isFailure()) {
            return $answers;
        }
        self::assertArrayHasKey(0, $answers->getValue());

        return Result::successWithObject($answers->getValue()[0]);
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private static function bazarr(array $mappings): Connection
    {
        return new Connection('bazarr', 'Bazarr', 'bazarr', true, 'bazarr.invalid', 6767, false, '', self::KEY, '', $mappings);
    }

    /**
     * @param list<string> $matches
     * @param list<string> $missed
     * @return array<string, mixed>
     */
    private static function historyRow(int $action, string $path, int $episodeId, ?string $score, ?string $provider, array $matches = [], array $missed = []): array
    {
        return ['action' => $action, 'subtitles_path' => $path, 'sonarrSeriesId' => 4, 'sonarrEpisodeId' => $episodeId, 'score' => $score,
            'provider' => $provider, 'matches' => $matches, 'dont_matches' => $missed, 'language' => ['name' => 'English', 'code2' => 'en'], 'subs_id' => 'x'];
    }
}
