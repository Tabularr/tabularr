<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Cache\VersionedCache;
use App\Core\Files\PrivateDataFile;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\ProviderSetup\ProviderLibrary;
use App\MediaServer\ProviderSetup\ProviderLibraryStand;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use App\MediaServer\ProviderSetup\ProviderSetupFailure;
use App\MediaServer\ProviderSetup\ProviderSetupReport;
use App\Web\Controllers\PlexProviderSettingsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderAsker;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\PlexProvider\PlexProviderServers;
use App\Web\Security\ClaimGate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PlexProvider\PlexProviderCallersFactory;
use Tests\Support\SeriesTextDatabaseTest;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

final class PlexProviderSettingsControllerTest extends SeriesTextDatabaseTest
{
    use CreatesTemporaryDirectories;

    private string $runtime;

    private bool $on = true;

    /** @var list<ConnectionChange> */
    private array $allowed = [ConnectionChange::LibraryAgents];

    /** @var list<ProviderLibrary> */
    private array $libraries = [];

    /** @var list<ProviderRequestRow> the requests the log answers with */
    private array $requestRows = [];

    /** @var array<string, string> the other callers the log names, by the ID each gave */
    private array $callers = ['attic-id' => 'Attic'];

    /** @var array{string, ?ProviderRequestOutcome, int}|null what the list asked the log for */
    private ?array $asked = null;

    private ?string $askedCaller = 'not asked';

    /** @var list<array{string, list<string>|string}> what was kept by connection, the libraries with Tabularr as their primary provider or "read from Plex" for a read of Plex */
    private array $recorded = [];

    /** @var list<string> the connections whose libraries that hold the provider in their agent were read from Plex and kept */
    private array $agentRead = [];

    /** @var list<array{string, list<string>, list<string>}> what was added, as its address, its former names, and the libraries */
    private array $added = [];

    /** @var Result<ProviderSetupReport>|null */
    private ?Result $answer = null;

    /** @var list<string>|null the identifiers the Plex server lists, or null for Plex Series alone */
    private ?array $listed = null;

    private string $configPath;

    /** The address for Plex the settings hold, which an empty value leaves to the page. */
    private string $host = '';

    /** @var array<string, array<string, int>> how each server's requests of the kept days ended */
    private array $recent = [];

    /** @var list<array{library_id: int, name: string, path: string}> the paths whose first scan has not started */
    private array $notStarted = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = $this->createTemporaryDirectory('plex-provider');
        $this->configPath = $this->runtime . '/config.json';
        file_put_contents($this->configPath, '{"global_config":{"log_dir":"x"}}');
        $this->libraries = [
            new ProviderLibrary('2', 'TV <b>', 412, ProviderLibraryStand::ServerSource, 'Plex Series'),
            new ProviderLibrary('3', 'Anime', 96, ProviderLibraryStand::Added, 'Tabularr Metadata Provider (TV Shows)'),
            new ProviderLibrary('4', 'Old', null, ProviderLibraryStand::OldAgent, "Plex's old TVDB agent"),
        ];
    }

    public function testTheSwitchMakesTheKeyOnceAndStoresTheSettingAlone(): void
    {
        $html = $this->controller()->switch($this->post(['enabled' => '1']))->getBody();
        $secret = $this->secret();

        self::assertNotSame('', $secret);
        self::assertStringNotContainsString($secret, $html, 'The rows name no address.');
        self::assertStringContainsString('plex-provider.reveal', $html);
        self::assertSame(['log_dir' => 'x', PlexProviderGate::SETTING => true], $this->stored());

        $off = $this->controller()->switch($this->post(['enabled' => '0']))->getBody();
        self::assertStringNotContainsString('plex-provider.reveal', $off);
        self::assertFalse($this->stored()[PlexProviderGate::SETTING]);
        $this->controller()->switch($this->post(['enabled' => '1']));
        self::assertSame($secret, $this->secret(), 'Off and on again keeps the address Plex has.');
    }

    public function testASettingThatWasNotSavedIsAnError(): void
    {
        file_put_contents($this->configPath, '{ no JSON');

        self::assertSame(500, $this->controller()->switch($this->post(['enabled' => '1']))->getStatusCode());
    }

    public function testShowAnswersThePathAndOffAnswersNone(): void
    {
        $this->makeKey();
        $response = $this->controller()->reveal($this->post([]));

        self::assertSame('/plex-provider/' . $this->secret(), $this->data($response)['path'] ?? null);
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? '');

        $this->on = false;
        foreach (['reveal', 'replace', 'add'] as $action) {
            $refused = $this->controller()->$action($this->post([]));
            self::assertSame(409, $refused->getStatusCode(), $action);
            self::assertStringNotContainsString($this->secret(), $refused->getBody());
        }
        self::assertSame('', $this->controller()->status($this->get([]))->getBody());
        self::assertSame('', $this->controller()->libraries($this->get([]))->getBody());
    }

    public function testReplaceEndsTheAddressAndForgetsWhoAsked(): void
    {
        $this->makeKey();
        $before = $this->secret();
        $this->activity()->admit(new PlexProviderAsker('attic', 'Attic'));
        $path = $this->data($this->controller()->replace($this->post([])))['path'] ?? null;

        self::assertSame('/plex-provider/' . $this->secret(), $path);
        self::assertNotSame($before, $this->secret());
        self::assertSame([], $this->activity()->servers());
    }

    public function testTheStatusNamesWhoAskedAndWhatIsLeftOutWithoutTheAddress(): void
    {
        $this->makeKey();
        $this->activity()->admit(new PlexProviderAsker('attic-id', '<i>Attic</i>'));
        $html = $this->controller()->status($this->get([]))->getBody();

        self::assertStringContainsString('Plex on Attic asked on', $html);
        self::assertStringContainsString('TVDB&#039;s text', $html);
        self::assertStringNotContainsString($this->secret(), $html);
        self::assertStringNotContainsString('<i>', $html);
    }

    /** A server that lists the provider of movies alone, as one with only libraries of movies on the agent does, lists the provider. */
    public function testAServerThatListsTheProviderOfMoviesListsTheProvider(): void
    {
        $this->makeKey();
        $key = $this->keyFile()->readOrMake()->getValue();
        $this->listed = ['tv.plex.agents.movie', $key->identifier() . '.movies'];

        self::assertStringContainsString('Plex on Attic lists the provider and has not asked yet.', self::plain($this->controller()->status($this->get([]))->getBody()));
    }

    /**
     * Requests that all got nothing turn the line into a warning with how many and why, and a
     * library whose first scan has not finished is named when Plex asked about files Tabularr does
     * not know yet.
     */
    public function testTheStatusWarnsWhenNoRequestGotTextAndNamesTheUnfinishedFirstScan(): void
    {
        $this->makeKey();
        $this->activity()->admit(new PlexProviderAsker('attic-id', 'Attic'));
        $this->recent = ['attic-id' => [ProviderRequestOutcome::NotFound->value => 12]];
        $this->notStarted = [['library_id' => 4, 'name' => 'Movies', 'path' => '/m']];
        $html = self::plain(html_entity_decode($this->controller()->status($this->get([]))->getBody(), ENT_QUOTES));

        self::assertStringContainsString('but the 12 requests it made in the last 7 days got no text, because Tabularr does not know the file or item Plex asked about.', $html);
        self::assertStringContainsString('The first scan of Movies has not finished', $html);
        self::assertStringContainsString('warning', $html);

        $this->recent['attic-id'][ProviderRequestOutcome::Answered->value] = 1;
        $html = $this->controller()->status($this->get([]))->getBody();
        self::assertStringNotContainsString('got no text', $html);
        self::assertStringContainsString('success', $html);
    }

    /** Add to Plex gives Plex the address the settings saved, whatever the page posted. */
    public function testAddUsesTheSavedAddressForPlexOverThePagesOwn(): void
    {
        $this->makeKey();
        $this->host = 'http://192.0.2.40:7676/';
        $response = $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => 'http://192.0.2.20:7676', 'libraries' => ['3']]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('http://192.0.2.40:7676/plex-provider/' . $this->secret(), $this->added[0][0] ?? null);
    }

    public function testNoLibraryIsCheckedAtFirstAndOneOfAnotherAgentCannotBe(): void
    {
        $this->makeKey();
        $html = $this->controller()->libraries($this->get(['connection' => 'plex-1']))->getBody();

        self::assertSame(3, substr_count($html, 'data-plex-provider-library'));
        self::assertDoesNotMatchRegularExpression('/<input[^>]*\schecked/', $html, 'No box starts checked.');
        self::assertSame(2, substr_count($html, ' disabled'), 'A library on the agent Tabularr already has nothing to add, so its box is off too.');
        self::assertStringContainsString('This library already uses the agent Tabularr Metadata Provider (TV Shows), so it does not need to be checked.', $html);
        self::assertStringContainsString('data-plex-provider-added disabled', $html, 'Add to Plex still brings a new address to its agent without its box checked.');
        self::assertStringContainsString('TV &lt;b&gt;', $html);
        self::assertStringContainsString('>412<', $html);
        self::assertStringContainsString('>Tabularr Metadata Provider (TV Shows)<', $html, 'The Agent column shows the title Plex shows.');
        self::assertStringContainsString('>Plex&#039;s old TVDB agent<', $html);
        self::assertStringNotContainsString('Asks Tabularr', $html);
        self::assertStringContainsString('A library on another agent cannot be checked', $html);
        self::assertStringContainsString("in Plex, choose Manage Library and then Edit Library in the library's menu, open Advanced, set Agent to Plex Series, or to Plex Movie for a library of movies, and let Plex refresh the library.", strip_tags($html), 'The words follow the steps view.');
        self::assertSame(['', 'Library', 'Type', 'Titles', 'Agent'], self::headers($html));
        // The type fits its words on one line, so that a long agent name such as Tabularr Metadata Provider
        // (TV Shows) wraps in its own column and does not break TV Shows in two.
        self::assertStringContainsString('<td class="data-table__fit data-table__muted">TV Shows</td>', $html);
        self::assertStringContainsString('<th class="data-table__fit">Type</th>', $html);
        self::assertSame([], $this->recorded, 'Reading the libraries for the dialog keeps nothing, because a GET only reads.');
    }

    /**
     * A library whose agent has Tabularr as its primary provider gets the warning beside it and is
     * kept for Settings, Status. One with Tabularr dragged above Plex Series gets the short note.
     */
    public function testTheTwoWaysOfPuttingTabularrFirstAreSaidBesideTheirLibraries(): void
    {
        $this->libraries = [
            new ProviderLibrary('2', 'TV', 412, ProviderLibraryStand::ProviderPrimary, 'Tabularr First'),
            new ProviderLibrary('3', 'Anime', 96, ProviderLibraryStand::Added, 'Tabularr', providerAhead: true),
            new ProviderLibrary('5', 'Films', 30, ProviderLibraryStand::Added, 'Tabularr', providerAhead: true, movies: true),
        ];
        $this->makeKey();
        $html = $this->controller()->libraries($this->get(['connection' => 'plex-1']))->getBody();

        self::assertSame(3, substr_count($html, ' disabled'));
        self::assertStringContainsString('The agent Tabularr First has Tabularr as its primary provider, so Plex matched every item in this library again', $html);
        self::assertStringContainsString('In Plex, choose Manage Library and then Edit Library in the library&#039;s menu, open Advanced, and set Agent', $html, 'The words follow the steps view.');
        self::assertStringContainsString('Tabularr stands above <span class="option-name">Plex Series</span> in this agent, so the text that Tabularr sends, and the still images of episodes, replace Plex&#039;s in this library. Nothing else changes.', $html, 'A lab Plex 1.43.3 took each of them from Tabularr dragged above Plex Series.');
        self::assertStringContainsString('Tabularr stands above <span class="option-name">Plex Movie</span> in this agent, so the text that Tabularr sends replaces Plex&#039;s in this library. Nothing else changes.', $html, 'A lab Plex 1.43.3 took it from Tabularr dragged above Plex Movie.');
        self::assertSame([], $this->recorded, 'The list only reads, and the sync or Add to Plex keeps the verdict.');
        self::assertStringNotContainsString('A library on another agent cannot be checked', $html);
    }

    /**
     * The dialog is marked Experimental and says that Tabularr becomes the second source behind
     * Plex Series and Plex Movie. The long warning stays in the section's dialog that turns Answer
     * Plex on, so the dialog holds none of it.
     */
    public function testTheDialogIsExperimentalAndLeavesTheLongWarningToTheSection(): void
    {
        $this->makeKey();
        $html = self::plain($this->controller()->dialog($this->get([]))->getBody());

        self::assertStringContainsString('Add to Plex<span class="badge badge--sm badge--warning experimental-notice__badge">Experimental</span>', $html);
        self::assertStringContainsString('Tabularr becomes the second source behind Plex Series for TV shows and behind Plex Movie for movies, which keep everything they have.', strip_tags($html));
        self::assertStringNotContainsString('callout callout--warning experimental-notice', $html);
        self::assertStringNotContainsString('custom metadata providers', $html);
        self::assertStringNotContainsString('connection here has', $html);
    }

    /**
     * The dialog says that Tabularr reads the libraries beside a turning icon, names the two agents
     * Add to Plex makes, and leaves the Library column room for a long name.
     */
    public function testTheDialogReadsTheLibrariesWithATurningIconAndNamesBothAgents(): void
    {
        $this->makeKey();
        $html = $this->controller()->dialog($this->get([]))->getBody();

        self::assertMatchesRegularExpression('~id="plex-provider-libraries"[^>]*>\s*<div class="empty-state[^"]*"[^>]*role="status"[^>]*>\s*<i class="[^"]*fa-spin spinner~', $html);
        self::assertStringContainsString('<span>Reading the libraries…</span>', $html);
        self::assertStringContainsString('two providers, Tabularr Metadata Provider (TV Shows) for TV shows and Tabularr Metadata Provider (Movies) for movies, because Plex keeps the two kinds apart. For each kind of library you check, it adds an agent of the same name', strip_tags($html));
        self::assertStringNotContainsString('type Tabularr into', strip_tags($html));

        $libraries = $this->controller()->libraries($this->get(['connection' => 'plex-1']))->getBody();
        self::assertStringContainsString('<th class="plex-provider-library-name">Library</th>', $libraries);
    }

    /** Turning the Tabularr Metadata Provider on answers rows that say when no Plex connection may change library agents yet. */
    public function testTheSwitchAnswersRowsThatSayAMissingPermission(): void
    {
        $this->allowed = [];
        $html = self::plain($this->controller()->switch($this->post(['enabled' => '1']))->getBody());

        self::assertStringContainsString('No Plex connection here has it turned on yet.', $html);
    }

    /** Recent Requests shows each request with what Plex asked for, its name or ID, the item in Tabularr, and the answer, and passes the filters on. */
    public function testRecentRequestsListsWhatPlexAskedAndTheFiltersReachTheLog(): void
    {
        $this->makeKey();
        self::assertStringContainsString('Plex has asked Tabularr nothing in the last seven days.', $this->controller()->requests($this->get([]))->getBody());

        $this->requestRows = [
            new ProviderRequestRow(1_800_000_000, 'Attic', ProviderRequest::KIND_MATCH_EPISODE, 'Firefly <i>', 1, 2, 'Episode 2', ProviderRequestOutcome::Answered, 1),
            new ProviderRequestRow(1_800_000_000, '', ProviderRequest::KIND_OTHER, null, null, null, null, ProviderRequestOutcome::RateLimited, 0),
        ];
        $html = $this->controller()->requests($this->get(['server' => 'attic-id', 'outcome' => 'answered', 'page' => '2']))->getBody();

        self::assertSame(['attic-id', ProviderRequestOutcome::Answered, 2], $this->asked);
        self::assertSame('', $this->askedCaller, 'A name filters only the other callers.');
        self::assertStringContainsString('<td class="data-table__wrap">A match for an episode</td>', $html);
        self::assertStringContainsString('<td class="data-table__wrap data-table__whole">Episode 2</td>', $html, 'The name Plex asked for has a column of its own.');
        self::assertStringContainsString('Firefly &lt;i&gt; S01E02', $html);
        self::assertStringContainsString('Answered with 1 item.', $html);
        self::assertStringContainsString('A server with no name', $html);
        self::assertStringContainsString('Refused, because Plex asked faster than Tabularr answers. Plex does not ask again until it refreshes the item.', $html);
        self::assertStringContainsString('Not read, because it was refused', $html);
        self::assertStringContainsString('26–27 of 27 requests', $html);
        self::assertStringContainsString('&quot;Every Server&quot;', $html);
        self::assertStringContainsString('&quot;Too Many Requests&quot;', $html);
    }

    /**
     * A request from the address of a connected Plex is named as its connection is, any other one
     * says it did not come from a connection's address, and the Server filter offers the connected
     * Plex first, then every other caller, then the names other callers gave.
     */
    public function testRecentRequestsKeepsAConnectedPlexApartFromOtherCallers(): void
    {
        $this->makeKey();
        $this->requestRows = [
            new ProviderRequestRow(1_800_000_000, 'Attic', ProviderRequest::KIND_ITEM, 'Firefly', 1, null, null, ProviderRequestOutcome::Answered, 1, 'plex-1'),
            new ProviderRequestRow(1_800_000_000, 'Made Up', ProviderRequest::KIND_OTHER, null, null, null, null, ProviderRequestOutcome::RateLimited, 0),
        ];
        $html = $this->controller()->requests($this->get([]))->getBody();

        self::assertNull($this->askedCaller, 'Every Server shows every caller.');
        self::assertStringContainsString('<td>Plex on Attic</td>', $html);
        self::assertStringContainsString('Made Up<span class="data-table__muted">, not from the address of a Plex connection</span>', $html);
        self::assertMatchesRegularExpression('/Every Server.*connection:plex-1.*Plex on Attic.*others.*Every Other Caller/s', html_entity_decode($html));

        $this->controller()->requests($this->get(['server' => 'connection:plex-1']));
        self::assertSame(['', 'plex-1'], [$this->asked[0] ?? null, $this->askedCaller]);
        $this->controller()->requests($this->get(['server' => 'others']));
        self::assertSame(['', ''], [$this->asked[0] ?? null, $this->askedCaller]);

        $alone = html_entity_decode($this->controller(withPlex: false)->requests($this->get([]))->getBody());
        self::assertStringNotContainsString('Every Other Caller', $alone, 'Without a Plex connection every caller is another one.');
        self::assertStringNotContainsString('not from the address', $alone);
    }

    /**
     * Each other caller's option in the Server filter ends with the first eight characters of the ID
     * it gave, so callers that send no name, or the same one, can be told apart.
     */
    public function testTheServerFilterNamesEachOtherCallerWithTheStartOfItsId(): void
    {
        $this->makeKey();
        $this->requestRows = [new ProviderRequestRow(1_800_000_000, '', ProviderRequest::KIND_OTHER, null, null, null, null, ProviderRequestOutcome::RateLimited, 0)];
        $this->callers = ['1a2b3c4d5e6f7a8b9c0d' => '', 'ffeeddccbbaa9988' => '', 'den-id-0123456' => 'Den', 'abc' => 'Den'];

        $html = $this->controller()->requests($this->get([]))->getBody();
        self::assertSame(1, preg_match('/data-combo="([^"]*&quot;name&quot;:&quot;server&quot;[^"]*)"/', $html, $combo));
        $options = json_decode(html_entity_decode($combo[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        $labels = array_column(is_array($options['options'] ?? null) ? $options['options'] : [], 'label', 'value');

        self::assertSame('A server with no name (ID 1a2b3c4d)', $labels['1a2b3c4d5e6f7a8b9c0d'] ?? null);
        self::assertSame('A server with no name (ID ffeeddcc)', $labels['ffeeddccbbaa9988'] ?? null);
        self::assertSame('Den (ID den-id-0)', $labels['den-id-0123456'] ?? null);
        self::assertSame('Den (ID abc)', $labels['abc'] ?? null, 'An ID shorter than eight characters is shown whole.');
        self::assertSame('Plex on Attic', $labels['connection:plex-1'] ?? null, 'A connected Plex is named by its connection alone.');
    }

    public function testWithoutThePermissionEveryBoxIsOffAndAddIsRefused(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->makeKey();
        $html = $this->controller()->libraries($this->get([]))->getBody();

        self::assertSame(3, substr_count($html, ' disabled'));
        self::assertStringContainsString('<span class="option-name">Allow Changing Library Agents</span> is off in Tabularr&#039;s Attic connection. Open Attic on the <span class="option-name">Connections</span> page of <span class="option-name">Settings</span>, and turn on <span class="option-name">Allow Changing Library Agents</span> under <span class="option-name">Plex Permissions</span>.', $html);
        $response = $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => 'http://192.0.2.20:7676', 'libraries' => ['2']]));
        self::assertSame([403, []], [$response->getStatusCode(), $this->added]);
    }

    public function testAddSendsTheWholeAddressToPlexAndNotBackToThePage(): void
    {
        $this->makeKey();
        $former = $this->keyFile()->read()?->identifier();
        self::assertTrue($this->keyFile()->replace()->isSuccess());
        $response = $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => ' https://tabularr.lan:7676/ ', 'libraries' => ['2', '2', '3']]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame([['https://tabularr.lan:7676/plex-provider/' . $this->secret(), [$former], ['2', '3']]], $this->added);
        self::assertSame(['changed' => ['TV'], 'failed' => [['library' => 'Anime', 'reason' => 'No.']], 'renamed' => ['Tabularr Metadata Provider (TV Shows)']], $this->data($response));
        self::assertStringNotContainsString($this->secret(), $response->getBody());
        self::assertSame([['plex-1', 'read from Plex']], $this->recorded, 'Add to Plex keeps which libraries now have Tabularr as their primary provider.');
        self::assertSame(['plex-1'], $this->agentRead, 'Add to Plex keeps which libraries now hold the provider in their agent, so a Confirm on Metadata Matches asks Plex to refresh the title before its next sync.');
    }

    /** @return iterable<string, array{string}> */
    public static function basesPlexCannotUse(): iterable
    {
        foreach (['', '192.0.2.20:7676', 'ftp://192.0.2.20', 'http://', 'http://user:pass@192.0.2.20', 'http://192.0.2.20/tabularr', 'http://192.0.2.20?x=1', 'http://192.0.2.20#x', 'javascript:alert(1)'] as $base) {
            yield $base === '' ? 'nothing' : $base => [$base];
        }
    }

    #[DataProvider('basesPlexCannotUse')]
    public function testAHostThatIsNoneIsRefusedBeforePlexIsAsked(string $base): void
    {
        $this->makeKey();
        $response = $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => $base, 'libraries' => ['2']]));

        self::assertSame([422, []], [$response->getStatusCode(), $this->added]);
    }

    public function testAServerThatIsGoneOrRefusesIsSaid(): void
    {
        $this->makeKey();
        self::assertSame(404, $this->controller()->add($this->post(['connection' => 'plex-9', 'base' => 'http://h', 'libraries' => ['2']]))->getStatusCode());

        $this->answer = Result::runtimeFailure('Plex answered 400.');
        $refused = $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => 'http://h', 'libraries' => ['2']]));
        self::assertSame(502, $refused->getStatusCode());
        self::assertStringContainsString('Plex answered 400.', $refused->getBody());
        self::assertSame([[], []], [$this->recorded, $this->agentRead], 'A refusal before any library was asked to change does not wait for Plex again.');

        $this->answer = Result::runtimeFailure('Plex answered 500.')->withFailureReason(ProviderSetupFailure::LibrariesChangedFirst);
        self::assertSame(502, $this->controller()->add($this->post(['connection' => 'plex-1', 'base' => 'http://h', 'libraries' => ['2']]))->getStatusCode());
        self::assertSame([[['plex-1', 'read from Plex']], ['plex-1']], [$this->recorded, $this->agentRead], 'A refusal after a library was asked to change reads Plex, because the library may have changed.');
    }

    public function testTheDialogShowsTheStepsFirstWhereNoPlexIsConnected(): void
    {
        self::assertStringContainsString('data-plex-provider-steps="0"', $this->controller()->dialog($this->get([]))->getBody());
        self::assertStringContainsString('data-plex-provider-steps="1"', $this->controller()->dialog($this->get(['steps' => '1']))->getBody());
        self::assertStringContainsString('data-plex-provider-steps="1"', $this->controller(withPlex: false)->dialog($this->get([]))->getBody());
    }

    public function testTheStepsNameTheFieldsAsPlexWebShowsThem(): void
    {
        $steps = (string) preg_replace('/\s+/', ' ', strip_tags(self::plain($this->controller()->dialog($this->get(['steps' => '1']))->getBody())));

        self::assertStringContainsString('choose Add Agent, type Tabularr Metadata Provider (TV Shows) into Title, choose Plex Series as its Primary metadata provider, and add the provider Tabularr Metadata Provider (TV Shows) under Additional Providers.', $steps, 'Plex Media Server 1.43.3 names the agent\'s field Title.');
    }

    /** @return array<array-key, mixed> the stored global settings */
    private function stored(): array
    {
        $document = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($document);

        return is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
    }

    private function controller(bool $withPlex = true): PlexProviderSettingsController
    {
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);
        $setup->method('serverId')->willReturn(Result::successWithString('attic-id'));
        $setup->method('identifiers')->willReturnCallback(fn(): Result => Result::successWithArray($this->listed ?? ['tv.plex.agents.series']));
        $setup->method('libraries')->willReturn(Result::successWithArray($this->libraries));
        $setup->method('add')->willReturnCallback(function (Connection $connection, string $baseUrl, ProviderAddress $provider, array $libraries): Result {
            $this->added[] = [$provider->uri, $provider->formerIdentifiers, Cast::toNonEmptyStringList($libraries)];

            return $this->answer ?? Result::successWithObject(new ProviderSetupReport(['TV'], ['Anime' => 'No.'], ['Tabularr Metadata Provider (TV Shows)']));
        });
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(fn(): bool => $this->on);
        $config->method('fileSettingString')->willReturnCallback(fn(string $key): string => $key === PlexProviderGate::HOST_SETTING ? $this->host : '');
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $store = new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $cache, new ResultHandler($this->logger));
        $registry = StubConnectionRegistry::of([
            ...($withPlex ? [new Connection('plex-1', 'Attic', 'plex', true, 'plex', 32400, false, '', 'key', '', allowedChanges: $this->allowed)] : []),
            new Connection('tvdb-4', 'TVDB', 'thetvdb', true, '', 443, true, '', $this->tvdbKey, ''),
        ]);
        $servers = new PlexProviderServers($registry, new MediaServerProviderSetups(['plex' => $setup]));
        $gate = new PlexProviderGate($config, $this->keyFile(), new ClaimGate(new ClaimCodeFile($this->runtime . '/claim-code.txt'), $this->logger, new ClaimCodeSwitch(static fn(): bool => true)), $this->activity(), PlexProviderCallersFactory::withoutConnections());

        return new PlexProviderSettingsController(
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $config,
            $store,
            $gate,
            $this->keyFile(),
            $this->activity(),
            $servers,
            $this->texts(),
            $this->providerPrimary(),
            $this->providerAgent(),
            $this->requestLog(),
            new PlexProviderNeeds($registry, $servers),
            $this->logger,
            new ResultHandler($this->logger),
            $this->firstScans(),
        );
    }

    private function firstScans(): LibraryFirstScans
    {
        $scans = self::createStub(LibraryFirstScans::class);
        $scans->method('notStartedPaths')->willReturnCallback(fn(): Result => Result::successWithArray($this->notStarted));
        $scans->method('unfinishedPaths')->willReturn(Result::successWithArray([]));

        return $scans;
    }

    /** The page with the no-break spaces a callout joins words with read as spaces. */
    private static function plain(string $html): string
    {
        return str_replace(['&nbsp;', "\u{00A0}"], ' ', $html);
    }

    /** @return list<string> The text of each header cell of the table in the page. */
    private static function headers(string $html): array
    {
        preg_match_all('#<th\b[^>]*>(.*?)</th>#s', $html, $cells);

        return array_map(static fn(string $cell): string => trim(strip_tags($cell)), $cells[1]);
    }

    private function requestLog(): ProviderRequestLog
    {
        $log = self::createStub(ProviderRequestLog::class);
        $log->method('page')->willReturnCallback(function (string $server, ?ProviderRequestOutcome $outcome, int $page, int $perPage, ?string $connection = null): Result {
            $this->asked = [$server, $outcome, $page];
            $this->askedCaller = $connection;

            return Result::successWithArray(['rows' => $this->requestRows, 'total' => count($this->requestRows) + 25 * ($page - 1)]);
        });
        $log->method('servers')->willReturnCallback(fn(): Result => Result::successWithArray($this->callers));
        $log->method('recentOutcomes')->willReturnCallback(fn(): Result => Result::successWithArray($this->recent));

        return $log;
    }

    private function providerPrimary(): ProviderPrimaryLibraries
    {
        $libraries = self::createStub(ProviderPrimaryLibraries::class);
        $libraries->method('record')->willReturnCallback(function (Connection $connection, array $titles): void {
            $this->recorded[] = [$connection->id, array_values(array_map(Cast::toString(...), $titles))];
        });
        $libraries->method('read')->willReturnCallback(function (Connection $connection): Result {
            $this->recorded[] = [$connection->id, 'read from Plex'];

            return Result::successWithArray([]);
        });

        return $libraries;
    }

    private function providerAgent(): ProviderAgentLibraries
    {
        $libraries = self::createStub(ProviderAgentLibraries::class);
        $libraries->method('read')->willReturnCallback(function (Connection $connection): Result {
            $this->agentRead[] = $connection->id;

            return Result::successWithArray([]);
        });

        return $libraries;
    }

    private function makeKey(): void
    {
        self::assertTrue($this->keyFile()->readOrMake()->isSuccess());
    }

    private function secret(): string
    {
        return $this->keyFile()->read()->secret ?? '';
    }

    private function keyFile(): PlexProviderKeyFile
    {
        return new PlexProviderKeyFile($this->runtime . '/' . PlexProviderKeyFile::FILE_NAME, new PrivateDataFile());
    }

    private function activity(): PlexProviderActivity
    {
        return new PlexProviderActivity($this->runtime . '/' . PlexProviderActivity::FILE_NAME);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/', [], [], $body);
    }

    /** @param array<string, string> $query */
    private function get(array $query): Request
    {
        return new Request('GET', '/', $query);
    }

    /** @return array<array-key, mixed> */
    private function data(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }
}
