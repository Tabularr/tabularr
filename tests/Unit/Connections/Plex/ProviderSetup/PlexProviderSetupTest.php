<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\ProviderSetup;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgent;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries;
use App\Connections\Plex\ProviderSetup\PlexProviderSetup;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MediaServer\ProviderSetup\ProviderLibrary;
use App\MediaServer\ProviderSetup\ProviderSetupFailure;
use App\MediaServer\ProviderSetup\ProviderSetupReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePlexAgentServer;
use Tests\Support\Logging\SpyLogger;

/** Adding the provider to a Plex server: Plex Series stays first, and nothing but a checked library changes. */
final class PlexProviderSetupTest extends TestCase
{
    private const string SECRET = 'Zk3-_aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789AB';
    private const string OLD = 'tv.plex.agents.custom.tabularr.000000000000';

    private const string SHOWS = 'Tabularr Metadata Provider (TV Shows)';

    private const string MOVIES = 'Tabularr Metadata Provider (Movies)';

    private FakePlexAgentServer $server;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->server = new FakePlexAgentServer();
        $this->logger = new SpyLogger();
    }

    public function testACheckedLibraryGetsAnAgentWithPlexSeriesFirstAndNoMetadataRefresh(): void
    {
        $report = $this->added(['3']);

        self::assertSame([['Anime'], []], [$report->changed, $report->failed]);
        $agent = $this->ownAgent();
        self::assertSame([self::SHOWS, 'tv.plex.agents.series'], [$agent['title'], $agent['primary']]);
        self::assertSame(['tv.plex.agents.series', $this->server->identifierOfTheAddress], $this->identifiersOf($agent));
        self::assertSame(['tv.plex.agents.series', 2, 2], [$this->server->libraries[3]['agent'], $this->server->libraries[2]['agentId'], $this->server->agents[2]['items'][0]['provider']]);
        self::assertNotSame(2, $this->server->libraries[3]['agentId']);
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
        self::assertSame(1, $this->server->libraries[1]['agentId'], 'A library that was not checked is left alone.');
    }

    /**
     * Add to Plex reads back which libraries hold the provider in their agent, so a decision on
     * Metadata Matches asks Plex to refresh a title there before Plex's next sync.
     */
    public function testTheLibrariesWhoseAgentHoldsTheProviderAreReadFromPlex(): void
    {
        self::assertSame([], $this->value($this->plex()->agentLibraries($this->connection(), 'http://plex')));

        $this->added(['3']);

        self::assertSame(['3'], $this->value($this->plex()->agentLibraries($this->connection(), 'http://plex')));
    }

    public function testASecondTimeAddsNothingTwice(): void
    {
        $this->added(['3']);
        $this->added(['2']);

        self::assertCount(3, $this->server->providers);
        self::assertCount(3, $this->server->agents);
        self::assertSame($this->server->libraries[3]['agentId'], $this->server->libraries[2]['agentId']);
        self::assertCount(2, $this->ownAgent()['items']);
    }

    /**
     * The dialog turns off the box of a library that is on Tabularr's agent already, and a request sent
     * straight to Add to Plex that ticks one anyway leaves it as it is, as Add to Plex leaves the agent
     * it made already, so Plex is asked neither to set the same agent again nor to refresh the library.
     */
    public function testALibraryOnTheAgentAlreadyIsNotSetAgain(): void
    {
        $this->added(['3']);
        $this->server->refreshed = [];
        $this->server->requests = [];

        $report = $this->added(['3', '2']);

        self::assertSame([['TV'], []], [$report->changed, $report->failed]);
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
        self::assertSame([], array_values(array_filter($this->server->requests, static fn(string $request): bool => str_starts_with($request, 'PUT /library/sections/3'))), 'Plex is asked nothing of Anime.');

        $this->server->refreshed = [];
        $report = $this->added(['3']);
        self::assertSame([[], [], []], [$report->changed, $report->failed, $this->server->refreshed]);
    }

    public function testANewAddressTakesTheOldOnesPlaceInTheAgent(): void
    {
        $this->server->providers[7] = ['identifier' => self::OLD, 'uri' => 'http://old'];
        $this->server->agents[8] = ['title' => 'My Own Name', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0], ['id' => 83, 'provider' => 1, 'order' => 3000.0],
        ]];
        $this->server->libraries[2]['agentId'] = 8;

        $this->added([]);

        self::assertSame(['tv.plex.agents.series', $this->server->identifierOfTheAddress, 'tv.plex.agents.movie'], $this->identifiersOf($this->server->agents[8]));
        self::assertArrayNotHasKey(7, $this->server->providers);
        self::assertSame([], $this->server->refreshed, 'No library was checked.');
        self::assertCount(3, $this->server->agents, 'The agent that held it is kept.');
    }

    /**
     * A person who dragged Tabularr above Plex Series chose whose text wins, so the provider of a
     * new address takes the old one's place above Plex Series and does not go behind it.
     */
    public function testANewAddressKeepsThePlaceAbovePlexSeriesThatAPersonGaveTheOldOne(): void
    {
        $this->server->providers[7] = ['identifier' => self::OLD, 'uri' => 'http://old'];
        $this->server->agents[8] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 7, 'order' => 500.0], ['id' => 82, 'provider' => 2, 'order' => 1000.0],
        ]];
        $this->server->libraries[2]['agentId'] = 8;

        $this->added([]);

        self::assertSame([$this->server->identifierOfTheAddress, 'tv.plex.agents.series'], $this->identifiersOf($this->server->agents[8]));
        self::assertArrayNotHasKey(7, $this->server->providers);
    }

    public function testAnAgentThatDoesNotHavePlexSeriesFirstIsLeftAndNoLibraryIsTouched(): void
    {
        $this->server->agents[8] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 1, 'order' => 500.0], ['id' => 82, 'provider' => 2, 'order' => 1000.0],
        ]];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertSame(self::otherProviderAboveSeries(), $result->getMessage());
        $this->assertNoLibraryChanged();
        self::assertSame([], array_filter($this->server->requests, static fn(string $request): bool => str_starts_with($request, 'PUT')));
    }

    /**
     * Where a person dragged Tabularr above Plex Series and another provider stands between them,
     * Plex Series is not first and yet putting it first is not what Tabularr asks, because Tabularr
     * may stay above it. The refusal says what Tabularr could not confirm, which holds in both orders.
     */
    public function testAnotherProviderBetweenTabularrAndPlexSeriesIsRefusedWithWhatToCheck(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 7, 'order' => 500.0], ['id' => 82, 'provider' => 1, 'order' => 1000.0], ['id' => 83, 'provider' => 2, 'order' => 2000.0],
        ]];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertSame(self::otherProviderAboveSeries(), $result->getMessage());
        $this->assertNoLibraryChanged();
    }

    private static function otherProviderAboveSeries(): string
    {
        return 'Tabularr could not confirm that no provider but Tabularr stands above Plex Series in the agent Tabularr, so no library was changed. '
            . 'In that agent, Tabularr may stand above or below Plex Series, and every other provider has to stand below Plex Series. '
            . 'Check the agent in Plex under ' . \App\Core\Utils\SettingsPath::of('Settings', 'Metadata Agents') . NameMark::fromStars(', move any other provider below Plex Series, then use the *Add to Plex* button again.');
    }

    public function testAnOrderThatComesOutWrongTouchesNoLibrary(): void
    {
        $this->server->putsFirst = true;
        $result = $this->add(['2', '3']);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'Tabularr could not confirm that Plex kept the order it asked for in the agent Tabularr Metadata Provider (TV Shows), so no library was changed. '
            . 'In that agent, no provider but Tabularr may stand above Plex Series, and Tabularr may stand above or below Plex Series. '
            . 'Check the agent in Plex under ' . \App\Core\Utils\SettingsPath::of('Settings', 'Metadata Agents') . NameMark::fromStars(', then use the *Add to Plex* button again.'),
            $result->getMessage(),
            'The sentence holds where a person dragged Tabularr above Plex Series, which Tabularr accepts.',
        );
        $this->assertNoLibraryChanged();
    }

    public function testALibraryOfAnotherAgentOrAnotherTypeIsLeftAsItIs(): void
    {
        $this->server->libraries[9] = ['title' => 'Music', 'type' => 'artist', 'agent' => 'tv.plex.agents.music', 'agentId' => 0];

        $report = $this->added(['9', '4', '2']);

        self::assertSame(['TV'], $report->changed);
        self::assertSame(['Music', 'Old'], array_keys($report->failed));
        self::assertSame('It is no library of TV shows or movies, so it was left as it is.', $report->failed['Music']);
        self::assertSame(['com.plexapp.agents.thetvdb', 1], [$this->server->libraries[4]['agent'], $this->server->libraries[1]['agentId']]);
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
    }

    /**
     * A library of movies gets an agent of its own, Tabularr with Plex Movie as its primary provider
     * and the provider's face for movies behind it, because Plex gives an agent one primary provider
     * and refuses a provider of other types behind it, as Plex Media Server 1.43.3 did on guest 623.
     */
    public function testALibraryOfMoviesGetsAnAgentWithPlexMovieFirst(): void
    {
        $report = $this->added(['1', '2']);

        self::assertSame([['TV', 'Movies'], []], [$report->changed, $report->failed]);
        $movies = $this->server->agents[$this->server->libraries[1]['agentId']];
        self::assertSame([self::MOVIES, 'tv.plex.agents.movie', false], [$movies['title'], $movies['primary'], $movies['builtIn']]);
        self::assertSame(['tv.plex.agents.movie', $this->server->identifierOfTheAddress . '.movies'], $this->identifiersOf($movies));
        self::assertSame(['http://192.0.2.20:7676/plex-provider/' . self::SECRET . '/movies'], array_column(array_filter($this->server->providers, static fn(array $row): bool => str_ends_with($row['identifier'], '.movies')), 'uri'));
        self::assertSame('tv.plex.agents.movie', $this->server->libraries[1]['agent']);
        self::assertNotSame($this->server->libraries[1]['agentId'], $this->server->libraries[2]['agentId'], 'Each kind has an agent of its own.');
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
        self::assertSame(['1', 'Movies', 42, 'added', self::MOVIES, false], $this->listed()[3]);
    }

    /** Checking libraries of movies alone makes no agent of TV shows. */
    public function testOnlyTheKindOfLibraryCheckedGetsAnAgent(): void
    {
        $this->added(['1']);

        $made = array_filter($this->server->agents, static fn(array $agent): bool => !$agent['builtIn']);
        self::assertSame(['tv.plex.agents.movie'], array_values(array_column($made, 'primary')));
        self::assertSame(self::MOVIES, $this->server->agents[$this->server->libraries[1]['agentId']]['title']);
    }

    /**
     * Libraries of TV shows that took the agent are said to have taken it when Plex then refuses the
     * provider of movies, and the libraries of movies are said to have been left with Plex's reason,
     * because the TV shows' refresh has already started by then.
     */
    public function testARefusedProviderOfMoviesLeavesTheMoviesAndReportsTheShowsThatChanged(): void
    {
        $this->added(['2']);
        $this->server->refreshed = [];
        $this->server->answers['POST /media/providers/metadata'] = [400, "The secondary provider's metadata types are not compatible with the primary provider in the group."];

        $report = $this->added(['3', '1']);

        self::assertSame(['Anime'], $report->changed);
        self::assertSame(['Movies' => "Plex answered HTTP 400. The secondary provider's metadata types are not compatible with the primary provider in the group."], $report->failed);
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
        self::assertSame(1, $this->server->libraries[1]['agentId'], 'The library of movies keeps its agent.');
    }

    /** A refusal before any library changed is still the answer of the whole request. */
    public function testARefusalBeforeAnyLibraryChangedIsTheAnswer(): void
    {
        $this->server->answers['POST /media/providers/metadata'] = [400, 'Plex said no.'];

        $result = $this->add(['3', '1']);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex answered HTTP 400. Plex said no.', $result->getMessage());
        self::assertNull($result->getFailureReason(), 'No library was asked to change, so the caller need not read Plex again.');
        $this->assertNoLibraryChanged();
    }

    /**
     * A refusal after Plex was asked to give the agent to a library says so, because the library may
     * have changed although none is reported as changed, so the caller reads the libraries again.
     */
    public function testARefusalAfterALibraryWasAskedToChangeSaysSo(): void
    {
        $this->added(['2']);
        $this->server->refreshed = [];
        $this->server->forgetsLibraries = true;
        $this->server->answers['POST /media/providers/metadata'] = [400, 'Plex said no.'];

        $result = $this->add(['3', '1']);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex answered HTTP 400. Plex said no.', $result->getMessage());
        self::assertSame(ProviderSetupFailure::LibrariesChangedFirst, $result->getFailureReason());
    }

    public function testALibraryThatDidNotTakeTheAgentIsNotRefreshed(): void
    {
        $this->server->forgetsLibraries = true;
        $report = $this->added(['2']);

        self::assertSame([[], ['TV' => 'Plex did not keep the agent.'], []], [$report->changed, $report->failed, $this->server->refreshed]);
    }

    public function testAProviderKnownUnderAnotherHostIsSaidAndLeft(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://10.0.0.9:7676/plex-provider/' . self::SECRET];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('under another host', $result->getMessage());
        $this->assertNoLibraryChanged();
    }

    public function testPlexThatCannotReachTheAddressSaysSoInItsOwnWords(): void
    {
        $this->server->answers['POST /media/providers/metadata'] = [400, 'An unknown network error occurred while trying to reach the provider URL.'];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex answered HTTP 400. An unknown network error occurred while trying to reach the provider URL.', $result->getMessage());
        $this->assertNoLibraryChanged();
    }

    /** A Plex that gives no answer at all is one that could not be reached, with no status of 0 in the sentence. */
    public function testAPlexThatDoesNotAnswerCouldNotBeReached(): void
    {
        $this->server->answers['POST /media/providers/metadata'] = [0, ''];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex could not be reached.', $result->getMessage());
        $this->assertNoLibraryChanged();
    }

    /**
     * The request Plex did not answer writes the one line every connection's failed request writes,
     * naming the connection at the address it asked, and the HTTP client writes none beside it.
     */
    public function testAPlexThatDoesNotAnswerWritesOneLineThatNamesTheConnection(): void
    {
        $this->server->answers['POST /media/providers/metadata'] = [0, ''];
        self::assertTrue($this->plex()->add($this->connection(), 'http://plex:32400', $this->address(), ['2'])->isFailure());

        $lines = array_values(array_filter(
            $this->logger->messagesAt(\App\Core\Models\LogLevel::Notice),
            static fn(string $line): bool => str_contains($line, '/media/providers/metadata'),
        ));
        self::assertCount(1, $lines);
        self::assertStringStartsWith('Attic did not answer at plex:32400; nothing is accepting connections there. POST http://plex:32400/media/providers/metadata', $lines[0]);
        self::assertSame(array_fill(0, count($this->server->logFailureOptions), false), $this->server->logFailureOptions);
    }

    public function testAnOlderServerIsToldWhichHasProviders(): void
    {
        $this->server->answers['GET /media/providers/metadata'] = [404, '<html>'];
        $result = $this->add(['2']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('1.43.0', $result->getMessage());
        self::assertTrue($this->plex()->libraries($this->connection(), 'http://plex', $this->address())->isFailure());
    }

    public function testTheAddressIsInNoMessageAndNoLog(): void
    {
        foreach (['POST /media/providers/metadata', 'GET /media/providers/metadata/group', 'GET /media/providers/metadata'] as $start) {
            $this->server->answers = [$start => [500, 'No http://x/plex-provider/' . self::SECRET . ' here']];
            $result = $this->add(['2']);

            self::assertTrue($result->isFailure());
            self::assertStringNotContainsString(self::SECRET, $result->getMessage());
            $result->log(new ResultHandler($this->logger), __METHOD__);
        }
        self::assertStringNotContainsString(self::SECRET, print_r($this->address(), true));
        self::assertStringNotContainsString(self::SECRET, print_r($this->logger, true));
    }

    /**
     * A refusal's words come from whatever answers at the connection's address, which can be a proxy
     * whose error page repeats the request, so they are kept without the connection's token.
     */
    public function testARefusalWhoseWordsRepeatTheTokenNamesNoToken(): void
    {
        $this->server->answers['POST /media/providers/metadata'] = [400, 'Bad request header X-Plex-Token: ' . FakePlexAgentServer::TOKEN];

        $result = $this->add(['3', '1']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Bad request header', $result->getMessage());
        self::assertStringNotContainsString(FakePlexAgentServer::TOKEN, $result->getMessage());
    }

    /**
     * An agent that an earlier Add to Plex made under a name it no longer gives is found by the
     * provider it holds, and takes the name Add to Plex gives now, in place, so it keeps its id and
     * every library on it, and no second agent is made.
     *
     * @return iterable<string, array{string}>
     */
    public static function formerNamesOfTheAgentOfShows(): iterable
    {
        yield 'Tabularr Series' => ['Tabularr Series'];
        yield 'Tabularr' => ['Tabularr'];
        yield 'Plex and Tabularr' => ['Plex and Tabularr'];
    }

    #[DataProvider('formerNamesOfTheAgentOfShows')]
    public function testAnAgentUnderAFormerNameThatHoldsTheProviderTakesTheNewNameInPlace(string $former): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => $former, 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->server->libraries[3]['agentId'] = 8;

        $report = $this->added([]);

        self::assertSame([[], []], [$report->changed, $report->failed], 'No library was checked.');
        self::assertSame([self::SHOWS, 8], [$this->server->agents[8]['title'], $this->server->libraries[3]['agentId']]);
        self::assertCount(3, $this->server->agents, 'No second agent was made.');
        self::assertSame(['tv.plex.agents.series', $this->server->identifierOfTheAddress], $this->identifiersOf($this->server->agents[8]));
        self::assertContains('PUT /media/providers/metadata/group/8?title=' . self::SHOWS, $this->server->requests);
        self::assertSame([self::SHOWS], $report->renamed);
    }

    /** The agent of movies that an earlier Add to Plex named Tabularr Movie takes the new name too. */
    public function testTheAgentOfMoviesUnderItsFormerNameTakesTheNewName(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress . '.movies', 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET . '/movies'];
        $this->server->agents[8] = ['title' => 'Tabularr Movie', 'primary' => 'tv.plex.agents.movie', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 1, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->server->libraries[1]['agentId'] = 8;

        $report = $this->added([]);

        self::assertSame([self::MOVIES, 8], [$this->server->agents[8]['title'], $this->server->libraries[1]['agentId']]);
        self::assertSame([self::MOVIES], $report->renamed);
    }

    /** A name a person gave the agent in Plex is theirs, so Add to Plex keeps it. */
    public function testAnAgentAPersonRenamedKeepsTheirName(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => 'Our Shows', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];

        $report = $this->added(['2']);

        self::assertSame(['Our Shows', 8], [$this->server->agents[8]['title'], $this->server->libraries[2]['agentId']]);
        self::assertSame([], $report->renamed);
        self::assertSame([], array_values(array_filter($this->server->requests, static fn(string $request): bool => str_contains($request, 'group/8?title='))));
    }

    /**
     * Plex keeps the name a provider's address served when it was added, and reads it again neither in a
     * refresh nor after a restart, as Plex Media Server 1.43.5 showed on guest 682. So a provider that
     * Plex lists under a former name is read again in place with Plex Web's edit of a provider, which
     * keeps its id and its place in every agent, and the agent of each kind keeps every library.
     */
    public function testAProviderPlexListsUnderAFormerNameIsReadAgainInPlace(): void
    {
        $shows = 'http://192.0.2.20:7676/plex-provider/' . self::SECRET;
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => $shows, 'title' => 'Tabularr Series'];
        $this->server->providers[9] = ['identifier' => $this->server->identifierOfTheAddress . '.movies', 'uri' => $shows . '/movies', 'title' => 'Tabularr Movie'];
        $this->server->agents[8] = ['title' => 'Tabularr Series', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->server->agents[11] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.movie', 'builtIn' => false, 'items' => [
            ['id' => 83, 'provider' => 1, 'order' => 1000.0], ['id' => 84, 'provider' => 9, 'order' => 2000.0],
        ]];
        $this->server->libraries[3]['agentId'] = 8;
        $this->server->libraries[1] = ['title' => 'Movies', 'type' => 'movie', 'agent' => 'tv.plex.agents.movie', 'agentId' => 11];

        $this->added([]);

        self::assertSame([self::SHOWS, self::MOVIES], [$this->server->providers[7]['title'] ?? '', $this->server->providers[9]['title'] ?? '']);
        self::assertContains('PUT /media/providers/metadata/7?uri=' . $shows, $this->server->requests);
        self::assertContains('PUT /media/providers/metadata/9?uri=' . $shows . '/movies', $this->server->requests);
        self::assertSame([[2, 7], [1, 9]], [array_column($this->server->agents[8]['items'], 'provider'), array_column($this->server->agents[11]['items'], 'provider')]);
        self::assertSame([8, 11], [$this->server->libraries[3]['agentId'], $this->server->libraries[1]['agentId']]);
        self::assertSame([], array_values(array_filter($this->server->requests, static fn(string $request): bool => str_starts_with($request, 'POST') || str_starts_with($request, 'DELETE'))));
    }

    /** A provider that Plex lists under the name its address serves is not read again. */
    public function testAProviderUnderItsCurrentNameIsNotReadAgain(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET, 'title' => self::SHOWS];
        $this->server->agents[8] = ['title' => self::SHOWS, 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];

        $this->added([]);

        self::assertSame([], array_values(array_filter($this->server->requests, static fn(string $request): bool => !str_starts_with($request, 'GET'))));
    }

    /** A second Add to Plex finds every agent under its new name and changes nothing in Plex. */
    public function testASecondAddToPlexRenamesNothing(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => 'Tabularr Series', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->added([]);
        $this->server->requests = [];

        $report = $this->added([]);

        self::assertSame([], $report->renamed);
        self::assertSame([], array_values(array_filter($this->server->requests, static fn(string $request): bool => !str_starts_with($request, 'GET'))));
    }

    /**
     * A Plex that refuses the rename still has a working agent under its old name, so the checked
     * library takes it, and the refusal is logged rather than answered.
     */
    public function testARefusedRenameStillGivesTheLibraryTheAgent(): void
    {
        $this->server->agents[8] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0],
        ]];
        $this->server->refusesRenames = true;

        $report = $this->added(['2']);

        self::assertSame(['TV'], $report->changed);
        self::assertSame([], $report->renamed);
        self::assertSame(['Tabularr', 8], [$this->server->agents[8]['title'], $this->server->libraries[2]['agentId']]);
        self::assertCount(3, $this->server->agents, 'No second agent was made.');
    }

    /**
     * Agents were named Tabularr, for TV shows and for movies alike, until each kind got a name of
     * its own. An agent of that name that has lost the provider is found by its name, so a second
     * Add to Plex brings the provider back into it, gives it the new name, and makes no second agent.
     */
    public function testAnAgentNamedTabularrThatLostTheProviderIsUsedAndNotMadeAgain(): void
    {
        $this->server->agents[8] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0],
        ]];

        $report = $this->added(['2']);

        self::assertSame(['TV'], $report->changed);
        self::assertCount(3, $this->server->agents, 'No second agent was made.');
        self::assertSame([8, self::SHOWS], [$this->server->libraries[2]['agentId'], $this->server->agents[8]['title']]);
        self::assertSame(['tv.plex.agents.series', $this->server->identifierOfTheAddress], $this->identifiersOf($this->server->agents[8]));
    }

    /**
     * A person may put Tabularr's provider into an agent of their own beside other providers. That agent
     * is theirs, so a checked library takes the agent Tabularr made, which an earlier Add to Plex named,
     * and that agent takes the new name, whichever of the two Plex lists first. The person's agent keeps
     * its name, its providers, and its library, and the dialog lists that library as on another agent.
     */
    public function testTheAgentTabularrMadeIsChosenOverAPersonsAgentThatHoldsTheProvider(): void
    {
        $this->server->providers[5] = ['identifier' => 'tv.plex.agents.nfo.series', 'uri' => 'provider://x'];
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => 'My Anime Agent', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 2, 'order' => 1000.0], ['id' => 82, 'provider' => 5, 'order' => 2000.0], ['id' => 83, 'provider' => 7, 'order' => 3000.0],
        ]];
        $this->server->agents[9] = ['title' => 'Tabularr Series', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 91, 'provider' => 2, 'order' => 1000.0], ['id' => 92, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->server->libraries[3]['agentId'] = 8;

        self::assertSame(['3', 'Anime', 44, 'other', 'My Anime Agent', false], $this->listed()[1]);

        $report = $this->added(['2']);

        self::assertSame([['TV'], [], [self::SHOWS]], [$report->changed, $report->failed, $report->renamed]);
        self::assertSame(9, $this->server->libraries[2]['agentId']);
        self::assertSame([self::SHOWS, 'My Anime Agent'], [$this->server->agents[9]['title'], $this->server->agents[8]['title']]);
        self::assertSame([2, 5, 7], array_column($this->server->agents[8]['items'], 'provider'), "The person's agent keeps its providers.");
        self::assertSame(8, $this->server->libraries[3]['agentId'], "The library on the person's agent stays on it.");
        self::assertCount(4, $this->server->agents, 'No agent was made.');
    }

    public function testTheLibrariesOfSeriesAreListedWithTheNamesOfTheirAgents(): void
    {
        self::assertSame([
            ['2', 'TV', 43, 'server', 'Plex Series', false],
            ['3', 'Anime', 44, 'server', 'Plex Series', false],
            ['4', 'Old', 45, 'old', "Plex's old TheTVDB agent", false],
            ['1', 'Movies', 42, 'server', 'Plex Movie', false],
        ], $this->listed(), 'The libraries of TV shows come first, then the libraries of movies.');

        $this->added(['3']);
        self::assertSame(['3', 'Anime', 44, 'added', self::SHOWS, false], $this->listed()[1]);

        $this->server->agents[$this->server->libraries[3]['agentId']]['title'] = 'Episode Text';
        self::assertSame(['3', 'Anime', 44, 'added', 'Episode Text', false], $this->listed()[1], 'An agent a person renamed reads under its new name.');
    }

    /**
     * A library Plex kept from before its agents has Plex Series as its agent and no group, or a
     * group it no longer lists, until it is saved once in Edit Library. It is on Plex Series.
     */
    public function testALibraryOnPlexSeriesWithNoGroupOrAnUnlistedOneCanTakeTheAgent(): void
    {
        $this->server->libraries[5] = ['title' => 'No Group', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'agentId' => 0];
        $this->server->libraries[6] = ['title' => 'Lost Group', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'agentId' => 42];

        self::assertSame([['5', 'No Group', 46, 'server', 'Plex Series', false], ['6', 'Lost Group', 47, 'server', 'Plex Series', false]], array_slice($this->listed(), 3, 2));

        $report = $this->added(['5', '6']);
        self::assertSame([['No Group', 'Lost Group'], []], [$report->changed, $report->failed]);
        self::assertSame([], $this->server->refreshed, 'Tabularr asks Plex for no metadata refresh of a library.');
    }

    /** Plex's old agents are named as Plex names them, and an agent Plex gives no name is another agent. */
    public function testALibraryOnAnOldAgentIsNamedAndLeftAsItIs(): void
    {
        $this->server->libraries[4]['agent'] = 'com.plexapp.agents.none';
        $this->server->libraries[5] = ['title' => 'Hama', 'type' => 'show', 'agent' => 'com.plexapp.agents.hama', 'agentId' => 0];
        $this->server->libraries[6] = ['title' => 'NFO', 'type' => 'show', 'agent' => 'tv.plex.agents.nfo.series', 'agentId' => 9];
        $this->server->agents[9] = ['title' => 'Plex NFO Series', 'primary' => 'tv.plex.agents.nfo.series', 'builtIn' => true, 'items' => [['id' => 91, 'provider' => 1, 'order' => 1000.0]]];

        self::assertSame([
            ['4', 'Old', 45, 'old', 'Personal Media Shows', false],
            ['5', 'Hama', 46, 'old', 'another agent', false],
            ['6', 'NFO', 47, 'other', 'Plex NFO Series', false],
        ], array_slice($this->listed(), 2, 3));

        $report = $this->added(['4', '5', '6']);
        self::assertSame([], $report->changed);
        self::assertSame(['Old', 'Hama', 'NFO'], array_keys($report->failed));
        self::assertSame([], $this->server->refreshed);
    }

    /**
     * An agent whose primary provider is Tabularr makes Plex match every item again, so its library
     * is said and left. One that keeps Plex Series primary with Tabularr dragged above it only
     * changes the text, so it is said and can still be checked.
     */
    public function testAgentsWithTabularrFirstAreToldApart(): void
    {
        $this->server->providers[7] = ['identifier' => $this->server->identifierOfTheAddress, 'uri' => 'http://192.0.2.20:7676/plex-provider/' . self::SECRET];
        $this->server->agents[8] = ['title' => 'Tabularr First', 'primary' => $this->server->identifierOfTheAddress, 'builtIn' => false, 'items' => [
            ['id' => 81, 'provider' => 7, 'order' => 1000.0], ['id' => 82, 'provider' => 2, 'order' => 2000.0],
        ]];
        $this->server->agents[9] = ['title' => 'Tabularr', 'primary' => 'tv.plex.agents.series', 'builtIn' => false, 'items' => [
            ['id' => 91, 'provider' => 2, 'order' => 3000.0], ['id' => 92, 'provider' => 7, 'order' => 2000.0],
        ]];
        $this->server->libraries[2] = ['agent' => $this->server->identifierOfTheAddress, 'agentId' => 8] + $this->server->libraries[2];
        $this->server->libraries[3]['agentId'] = 9;

        self::assertSame([
            ['2', 'TV', 43, 'provider_primary', 'Tabularr First', false],
            ['3', 'Anime', 44, 'added', 'Tabularr', true],
        ], array_slice($this->listed(), 0, 2));

        $report = $this->added(['2']);
        self::assertSame([[], ['TV']], [$report->changed, array_keys($report->failed)]);

        $this->server->libraries[3]['agentId'] = 2;
        $report = $this->added(['3']);
        self::assertSame([['Anime'], 9], [$report->changed, $this->server->libraries[3]['agentId']]);
        self::assertSame([$this->server->identifierOfTheAddress, 'tv.plex.agents.series'], $this->identifiersOf($this->server->agents[9]), 'Tabularr dragged above Plex Series keeps its place.');
    }

    /** @return list<array{string, string, ?int, string, string, bool}> */
    private function listed(): array
    {
        return array_map(
            static fn(ProviderLibrary $library): array => [$library->key, $library->title, $library->series, $library->stand->value, $library->agent, $library->providerAhead],
            $this->value($this->plex()->libraries($this->connection(), 'http://plex', $this->address())),
        );
    }

    /** The setup tells the provider's identifiers by the same start the address makes them with. */
    public function testTheSetupKnowsTheProviderByTheStartOfItsIdentifiers(): void
    {
        self::assertSame(\App\Web\PlexProvider\PlexProviderKey::IDENTIFIER_PREFIX, PlexMetadataAgent::PROVIDER_PREFIX);
        self::assertStringStartsWith(PlexMetadataAgent::PROVIDER_PREFIX, $this->server->identifierOfTheAddress);
    }

    public function testWhichProvidersAServerLists(): void
    {
        $listed = fn(): array => $this->value($this->plex()->identifiers($this->connection(), 'http://plex'));
        self::assertSame(['tv.plex.agents.movie', 'tv.plex.agents.series'], $listed());
        $this->added(['3']);
        self::assertContains($this->server->identifierOfTheAddress, $listed());
        self::assertSame('attic', $this->value($this->plex()->serverId($this->connection(), 'http://plex')));
    }

    private function assertNoLibraryChanged(): void
    {
        self::assertSame([1, 2, 2, 0], array_column($this->server->libraries, 'agentId'));
        self::assertSame([], $this->server->refreshed);
    }

    /** @return array{title: string, primary: string, builtIn: bool, items: list<array{id: int, provider: int, order: float}>} */
    private function ownAgent(): array
    {
        $agent = array_find($this->server->agents, static fn(array $agent): bool => !$agent['builtIn']);
        self::assertNotNull($agent);

        return $agent;
    }

    /**
     * @param array{items: list<array{id: int, provider: int, order: float}>} $agent
     * @return list<string>
     */
    private function identifiersOf(array $agent): array
    {
        $items = $agent['items'];
        usort($items, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(fn(array $item): string => $this->server->providers[$item['provider']]['identifier'], $items);
    }

    /**
     * @param list<string> $libraries
     *
     * @phpstan-impure
     */
    private function added(array $libraries): ProviderSetupReport
    {
        return $this->value($this->add($libraries));
    }

    /**
     * @param list<string> $libraries
     * @return Result<ProviderSetupReport>
     */
    private function add(array $libraries): Result
    {
        return $this->plex()->add($this->connection(), 'http://plex', $this->address(), $libraries);
    }

    private function address(): ProviderAddress
    {
        return new ProviderAddress('http://192.0.2.20:7676/plex-provider/' . self::SECRET, $this->server->identifierOfTheAddress, [self::OLD]);
    }

    private function connection(): Connection
    {
        return new Connection('plex-1', 'Attic', 'plex', true, 'plex', 32400, false, '', FakePlexAgentServer::TOKEN, '');
    }

    private function plex(): PlexProviderSetup
    {
        $http = self::createStub(HttpClient::class);
        $this->server->serve($http);

        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$this->connection()]);
        $agents = new PlexMetadataAgentClient($http, $this->logger, new \App\Connections\Registry\ConnectionNameAt($registry));

        return new PlexProviderSetup(new PlexApiClient($this->logger, $http), $agents, new PlexProviderAgentLibraries($agents), new ResultHandler($this->logger));
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private function value(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
