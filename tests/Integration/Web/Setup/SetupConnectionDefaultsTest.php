<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaServer\FolderWatchStatusStore;
use App\Web\Controllers\SetupConnectionsController;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Setup\SetupConnectionDefaults;
use App\Web\Setup\SetupConnections;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The Connections step's choices for every connection at once, Scan Requests and each
 * permission, and the Metadata section's Series Matching, Movie Matching, and Read NFO Files.
 * No request reaches a service: discovery finds nothing and the monitor asks no app.
 */
final class SetupConnectionDefaultsTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** The permissions that Plex, Jellyfin, and Emby all offer. */
    private const array SERVER_CHANGES = [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks];

    protected function setUp(): void
    {
        parent::setUp();
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(static fn(array $requests): array => array_map(
            static fn(): array => Fixture::response('', 0, 'Connection refused'),
            $requests,
        ));
        $logger = $this->service(LoggerInterface::class);
        $this->replace(ConnectionDetection::class, new ConnectionDetection($this->service(ConnectionDetectorRegistry::class), new ConnectionHttp($http, $logger), $logger));
        $monitor = self::createStub(ConnectionMonitoringDuty::class);
        $monitor->method('watches')->willReturn(false);
        $this->replace(ConnectionMonitoringDuty::class, $monitor);
    }

    public function testConnectionsThatAgreeShowOneValueAndNoDifference(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['scan_requests' => 'app', 'allowed_changes' => ['watch_history']]),
            self::row('jellyfin', 'jellyfin', ['scan_requests' => 'app', 'allowed_changes' => ['watch_history']]),
        ]);

        $rows = $this->service(SetupConnectionDefaults::class)->rows();

        self::assertSame(ScanRequests::App, $rows['scan']['shared'] ?? null);
        $watch = self::changeRow($rows, ConnectionChange::WatchHistory);
        self::assertSame([true, ['Plex', 'Jellyfin'], ['Plex', 'Jellyfin']], [$watch['shared'], $watch['connections'], $watch['on']]);
        $orders = self::changeRow($rows, ConnectionChange::EpisodeOrders);
        self::assertSame([false, ['Plex', 'Jellyfin'], []], [$orders['shared'], $orders['connections'], $orders['on']], 'Plex and Jellyfin both offer Allow Setting Episode Orders, and neither has it on.');

        $html = $this->apps();
        self::assertStringContainsString('data-save-url="/setup/connections/every-connection"', $html);
        // The choices hold for every connection, so they follow Add Another Connection at the end
        // of the apps, rather than sitting between Your Apps and the apps found on this computer.
        self::assertGreaterThan((int) strpos($html, 'Add Another Connection'), (int) strpos($html, 'Choices for Every Connection'));
        self::assertStringNotContainsString('Differs by connection', $html);
        self::assertStringContainsString('Allow Writing Watch History', $html);
        self::assertMatchesRegularExpression('/name="scan_requests" value="app"[^>]* checked/', $html);
    }

    public function testConnectionsThatDifferSayWhichHaveItOn(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['allowed_changes' => ['watch_history']]),
            self::row('jellyfin', 'jellyfin', []),
            self::row('sonarr', 'sonarr', []),
        ]);

        $rows = $this->service(SetupConnectionDefaults::class)->rows();

        self::assertNotNull($rows['scan']);
        self::assertNull($rows['scan']['shared'], 'Plex and Jellyfin start Off, and Sonarr starts on All Changes.');
        $watch = self::changeRow($rows, ConnectionChange::WatchHistory);
        self::assertSame([null, ['Plex']], [$watch['shared'], $watch['on']]);

        $html = $this->apps();
        $text = strip_tags($html);
        self::assertStringContainsString('Differs by connection. It is on for Plex, and off for Jellyfin.', $text);
        self::assertStringContainsString('Differs by connection. Plex and Jellyfin have Off, and Sonarr has All Changes.', $text);
        self::assertDoesNotMatchRegularExpression('/name="scan_requests" value="\w+"[^>]* checked/', $html, 'No choice is checked while the connections differ.');
        self::assertStringContainsString('name="allow[watch_history]" value=""', $html, 'A switch whose connections differ keeps each as it is until it is touched.');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function importers(): iterable
    {
        yield 'Radarr alone' => [['radarr'], 'such as files that Radarr imports.'];
        yield 'Sonarr alone' => [['sonarr'], 'such as files that Sonarr imports.'];
        yield 'Sonarr and Radarr' => [['sonarr', 'radarr'], 'such as files that Sonarr or Radarr imports.'];
        yield 'two Sonarr connections and Radarr' => [['sonarr', 'sonarr4k', 'radarr'], 'such as files that Sonarr or Radarr imports.'];
        yield 'a media server alone' => [['plex'], 'such as files that you copy into a library yourself.'];
    }

    /**
     * The description of Scan Requests gives as its example of a change a library scan finds an
     * import by a media manager the person connected, and names no app they did not connect.
     *
     * @param list<string> $ids
     */
    #[DataProvider('importers')]
    public function testScanRequestsNamesAnImportByAConnectedApp(array $ids, string $example): void
    {
        $this->connect(array_map(static fn(string $id): array => self::row($id, rtrim($id, '4k'), []), $ids));

        $text = (string) preg_replace('/\s+/', ' ', strip_tags($this->apps()));

        self::assertStringContainsString('also covers the changes that a library scan finds, ' . $example, $text);
        if (!in_array('sonarr', $ids, true)) {
            self::assertStringNotContainsString('Sonarr imports', $text);
        }
    }

    /**
     * The folder watching warning gives the same example of a change from outside Tabularr as
     * the description of Scan Requests, so it names only the media managers the person
     * connected, or a file they copy in themselves when none is connected.
     *
     * @param list<string> $ids
     */
    #[DataProvider('importers')]
    public function testTheFolderWatchingWarningNamesTheConnectedImporters(array $ids, string $example): void
    {
        $this->connect([
            self::row('plex', 'plex', ['scan_requests' => 'app']),
            ...array_map(static fn(string $id): array => self::row($id, rtrim($id, '4k'), []), array_values(array_diff($ids, ['plex']))),
        ]);
        $store = self::createStub(FolderWatchStatusStore::class);
        $store->method('statuses')->willReturn(['plex' => FolderWatchStatus::No]);
        $this->replace(FolderWatchStatusStore::class, $store);

        $scan = $this->service(SetupConnectionDefaults::class)->rows()['scan'];

        self::assertNotNull($scan);
        self::assertStringStartsWith('Files added or moved outside Tabularr, ' . rtrim($example, '.') . ', stay unknown to Plex until its next scan.', $scan['warnings']['app'] ?? '');
        self::assertMatchesRegularExpression('/data-setup-scan-warnings="[^"]*' . preg_quote(htmlspecialchars('Files added or moved outside Tabularr, ' . rtrim($example, '.') . ', stay unknown to Plex', ENT_QUOTES), '/') . '/', $this->apps(), 'The step shows the warning it computed.');
        if (!in_array('sonarr', $ids, true)) {
            self::assertStringNotContainsString('Sonarr', $scan['warnings']['app'] ?? '');
        }
    }

    public function testTheSaveSetsEveryConnectionTheSame(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['allowed_changes' => ['watch_history', 'metadata_locks']]),
            self::row('jellyfin', 'jellyfin', []),
            self::row('sonarr', 'sonarr', ['scan_requests' => 'off']),
            self::row('tmdb', 'themoviedb', []),
        ]);

        [$status, $body] = $this->saveEvery(['scan_requests' => 'app', 'allow' => ['watch_history' => '1', 'metadata_locks' => '0', 'episode_orders' => '']]);

        self::assertSame([200, true], [$status, $this->arrayValue($body)['ok'] ?? null]);
        $registry = $this->service(ConnectionRegistry::class);
        foreach (['plex', 'jellyfin', 'sonarr'] as $id) {
            self::assertSame(ScanRequests::App, $registry->getConnection($id)?->scanRequests, $id);
        }
        self::assertSame(['watch_history'], $registry->getConnection('plex')?->toArray()['allowed_changes'] ?? null, 'Allow Locking Metadata is off, and Allow Setting Episode Orders kept as it was.');
        self::assertSame(['watch_history'], $registry->getConnection('jellyfin')?->toArray()['allowed_changes'] ?? null);
        self::assertSame('own-key', $registry->getConnection('tmdb')?->apiKey, 'A metadata provider is left as it was.');

        [$status] = $this->saveEvery(['scan_requests' => 'everything']);
        self::assertSame(400, $status, 'A value off the list is refused.');
        self::assertSame(ScanRequests::App, $registry->getConnection('plex')?->scanRequests);
    }

    public function testTheMetadataSectionSavesTheProvidersAndNfoReading(): void
    {
        $html = $this->page();
        self::assertStringContainsString('name="metadata.required_series_providers"', $html);
        self::assertStringContainsString('name="metadata.required_movie_providers"', $html);
        self::assertStringContainsString('name="' . SetupConnections::READ_NFO . '"', $html);
        self::assertStringNotContainsString('Hide NFO', $html);

        [$status] = $this->saveMetadata([
            'metadata.provider_language'        => 'en-US',
            'metadata.required_series_providers' => 'both',
            'metadata.required_movie_providers'  => 'tvdb',
            SetupConnections::READ_NFO           => '1',
        ]);

        self::assertSame(200, $status);
        self::assertSame(['both', 'tvdb', '1'], [
            $this->stored('metadata.required_series_providers'),
            $this->stored('metadata.required_movie_providers'),
            $this->stored(SetupConnections::READ_NFO),
        ]);

        [$status] = $this->saveMetadata(['metadata.provider_language' => 'en-US', 'metadata.required_series_providers' => 'imdb']);
        self::assertSame(400, $status, 'A provider off the list is refused.');
        self::assertSame('both', $this->stored('metadata.required_series_providers'));
    }

    public function testTheMetadataSectionPostsItsSettingsOnlyWhenChangedAndKeepsTheLanguageItIsNotSent(): void
    {
        self::assertMatchesRegularExpression(
            '/<form[^>]*data-setup-changed-only="metadata.provider_language metadata.required_series_providers metadata.required_movie_providers library.new_paths_read_nfo details_kept\[thetvdb\] details_kept\[themoviedb\]"[^>]*data-save-url="\/setup\/connections\/save"/',
            $this->page(),
        );
        $this->saveMetadata(['metadata.provider_language' => 'de-DE', 'metadata.required_movie_providers' => 'both']);
        // The next request reads the settings again, as every web request does.
        $this->changeConfig(static fn(array $document): array => $document);

        [$status] = $this->saveMetadata(['metadata.required_series_providers' => 'both']);

        self::assertSame(200, $status, 'A save that sends no language keeps the stored one rather than refusing.');
        self::assertSame(['de-DE', 'both', 'both'], [
            $this->stored('metadata.provider_language'),
            $this->stored('metadata.required_series_providers'),
            $this->stored('metadata.required_movie_providers'),
        ], 'A setting changed in Settings → Metadata since the step opened stays when the step does not send it.');
    }

    public function testTheSectionPostsOnlyTheChoicesThatChanged(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['scan_requests' => 'app', 'allowed_changes' => ['watch_history']]),
            self::row('jellyfin', 'jellyfin', ['scan_requests' => 'app', 'allowed_changes' => ['watch_history']]),
        ]);

        self::assertMatchesRegularExpression(
            '/<form[^>]*data-setup-every-connection[^>]*data-setup-changed-only|<form[^>]*data-setup-changed-only[^>]*data-setup-every-connection/',
            $this->apps(),
            'A shared value the person did not touch is not posted, so an edit made in another tab since the step opened stays.',
        );
    }

    public function testAnUntouchedChoiceLeavesEachConnectionAsItWas(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['scan_requests' => 'all', 'allowed_changes' => ['watch_history']]),
            self::row('jellyfin', 'jellyfin', ['scan_requests' => 'off']),
        ]);

        [$status] = $this->saveEvery(['allow' => ['metadata_locks' => '1', 'watch_history' => '']]);

        self::assertSame(200, $status);
        $registry = $this->service(ConnectionRegistry::class);
        self::assertSame([ScanRequests::All, ScanRequests::Off], [$registry->getConnection('plex')?->scanRequests, $registry->getConnection('jellyfin')?->scanRequests]);
        self::assertSame(['watch_history', 'metadata_locks'], $registry->getConnection('plex')?->toArray()['allowed_changes'] ?? null);
        self::assertSame(['metadata_locks'], $registry->getConnection('jellyfin')?->toArray()['allowed_changes'] ?? null, 'Jellyfin offers Allow Locking Metadata too, and its Allow Writing Watch History, which was off, was not touched.');
    }

    /**
     * A connection added after the step is saved starts with the permissions the section saved,
     * as the owner decided for 486-FILTERS-MENU-AND-SETUP-PERMISSIONS 2, and only those its type
     * offers. Scan Requests is no permission and starts at the type's default.
     */
    public function testAConnectionAddedAfterSetupStartsWithTheSectionsPermissions(): void
    {
        $this->connect([self::row('plex', 'plex', [])]);

        $this->saveEvery(['scan_requests' => 'all', 'allow' => ['watch_history' => '1', 'library_agents' => '1', 'metadata_locks' => '0']]);
        $this->add('jellyfin', 'Jellyfin', 'jellyfin');

        $jellyfin = $this->service(ConnectionRegistry::class)->getConnection('jellyfin');
        self::assertSame([ScanRequests::Off, ['watch_history']], [$jellyfin?->scanRequests, $jellyfin?->toArray()['allowed_changes'] ?? null], 'Jellyfin offers no Allow Changing Library Agents, and Allow Locking Metadata was saved off.');
        self::assertSame(['watch_history' => true, 'library_agents' => true, 'metadata_locks' => false], $this->service(AppSettingsRepository::class)->getByKey('connections.starting_permissions')->getValue()['value'] ?? null);
    }

    /** @return iterable<string, array{ConnectionChange, bool, ConnectionChange, ConnectionChange}> each permission, on or off, with the other two the servers share */
    public static function serverPermissions(): iterable
    {
        foreach ([[ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], [ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks, ConnectionChange::WatchHistory], [ConnectionChange::MetadataLocks, ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders]] as [$change, $first, $second]) {
            yield $change->label() . ' turned on' => [$change, true, $first, $second];
            yield $change->label() . ' turned off' => [$change, false, $first, $second];
        }
    }

    /**
     * Each permission that Plex, Jellyfin, and Emby all offer is one switch, and turning it on or
     * off sets all three servers, while each server's other permissions stay as they were.
     */
    #[DataProvider('serverPermissions')]
    public function testEachServerPermissionSetsPlexJellyfinAndEmby(ConnectionChange $change, bool $on, ConnectionChange $first, ConnectionChange $second): void
    {
        // Each server starts with the opposite value, and with the other permissions differing.
        $start = $on ? [] : [$change->value];
        $this->connect(self::servers(
            [...$start, $first->value, ConnectionChange::LibraryAgents->value],
            [...$start, $second->value],
            $start,
        ));

        [$status, $body] = $this->saveEvery(['allow' => [$change->value => $on ? '1' : '0', $first->value => '', $second->value => '']]);

        self::assertSame([200, true], [$status, $this->arrayValue($body)['ok'] ?? null]);
        $registry = $this->service(ConnectionRegistry::class);
        foreach (['plex', 'jellyfin', 'emby'] as $id) {
            self::assertSame($on, $registry->getConnection($id)?->allows($change), $id . ' takes ' . $change->label() . '.');
        }
        self::assertSame(
            [[true, false, false], [false, true, false]],
            [
                array_map(static fn(string $id): bool => (bool) $registry->getConnection($id)?->allows($first), ['plex', 'jellyfin', 'emby']),
                array_map(static fn(string $id): bool => (bool) $registry->getConnection($id)?->allows($second), ['plex', 'jellyfin', 'emby']),
            ],
            'A permission posted blank keeps each server as it was.',
        );
        self::assertTrue((bool) $registry->getConnection('plex')?->allows(ConnectionChange::LibraryAgents), 'Allow Changing Library Agents was not posted.');

        $row = self::changeRow($this->service(SetupConnectionDefaults::class)->rows(), $change);
        self::assertSame([$on, ['Plex', 'Jellyfin', 'Emby']], [$row['shared'], $row['connections']], 'The switch shows the one value all three now hold.');
        self::assertSame($on, self::switchOn($this->apps(), $change->value), 'The switch is drawn ' . ($on ? 'on.' : 'off.'));
    }

    /** Allow Changing Library Agents is Plex's alone, so its switch sets Plex and leaves Jellyfin and Emby as they were. */
    public function testLibraryAgentsSetsOnlyPlex(): void
    {
        $this->connect(self::servers([], ['watch_history'], ['metadata_locks']));

        [$status] = $this->saveEvery(['allow' => ['library_agents' => '1']]);

        self::assertSame(200, $status);
        $registry = $this->service(ConnectionRegistry::class);
        self::assertSame(
            [['library_agents'], ['watch_history'], ['metadata_locks']],
            array_map(static fn(string $id): mixed => $registry->getConnection($id)?->toArray()['allowed_changes'] ?? null, ['plex', 'jellyfin', 'emby']),
        );
    }

    /**
     * Each row names exactly the servers whose type offers its permission: Plex, Jellyfin, and
     * Emby for the three they share, and Plex alone for Allow Changing Library Agents. No media
     * manager is connected, so Allow Changing File Qualities has no row.
     */
    public function testEachRowNamesTheServersItAppliesTo(): void
    {
        $this->connect(self::servers([], [], []));

        $rows = $this->service(SetupConnectionDefaults::class)->rows();

        self::assertSame(
            ['watch_history' => ['Plex', 'Jellyfin', 'Emby'], 'episode_orders' => ['Plex', 'Jellyfin', 'Emby'], 'library_agents' => ['Plex'], 'metadata_locks' => ['Plex', 'Jellyfin', 'Emby']],
            array_combine(
                array_map(static fn(array $row): string => $row['change']->value, $rows['changes']),
                array_column($rows['changes'], 'connections'),
            ),
        );
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($this->apps()));
        self::assertSame(3, substr_count($text, 'It applies to Plex, Jellyfin, and Emby.'));
        self::assertSame(1, substr_count($text, 'It applies to Plex.'));
        self::assertStringNotContainsString('Differs by connection', $text, 'All three servers start with every permission off.');
    }

    /** A permission whose servers differ says which have it on, and its switch posts blank until it is touched. */
    public function testAServerPermissionWhoseServersDifferSaysSo(): void
    {
        $this->connect(self::servers(['watch_history'], ['watch_history', 'episode_orders'], ['watch_history', 'metadata_locks']));

        $rows = $this->service(SetupConnectionDefaults::class)->rows();

        self::assertSame(
            ['watch_history' => true, 'episode_orders' => null, 'library_agents' => false, 'metadata_locks' => null],
            array_combine(array_map(static fn(array $row): string => $row['change']->value, $rows['changes']), array_column($rows['changes'], 'shared')),
        );
        $html = $this->apps();
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));
        self::assertStringContainsString('Differs by connection. It is on for Jellyfin, and off for Plex and Emby.', $text);
        self::assertStringContainsString('Differs by connection. It is on for Emby, and off for Plex and Jellyfin.', $text);
        self::assertSame(2, substr_count($text, 'Differs by connection.'), 'Allow Writing Watch History is on for all three, and Allow Changing Library Agents off for Plex, its only server.');
        foreach (['episode_orders', 'metadata_locks'] as $value) {
            self::assertStringContainsString('name="allow[' . $value . ']" value=""', $html);
            self::assertFalse(self::switchOn($html, $value), 'The switch of a permission whose servers differ is drawn off.');
        }
    }

    /**
     * A person who turns a switch on and then adds Jellyfin and Emby under Your Apps before saving
     * the step: the step carries the touched switch across the new drawing (app/setup-connections),
     * and the save sets every connection there is when it runs, so the servers added later take
     * the switch too.
     */
    public function testServersAddedBeforeTheStepIsSavedTakeTheSwitch(): void
    {
        $this->connect([self::row('plex', 'plex', [])]);
        self::assertSame(['Plex'], self::changeRow($this->service(SetupConnectionDefaults::class)->rows(), ConnectionChange::EpisodeOrders)['connections']);

        $this->connect(self::servers([], [], []));
        [$status] = $this->saveEvery(['allow' => ['episode_orders' => '1', 'metadata_locks' => '1']]);

        self::assertSame(200, $status);
        $registry = $this->service(ConnectionRegistry::class);
        foreach (['plex', 'jellyfin', 'emby'] as $id) {
            self::assertSame(['episode_orders', 'metadata_locks'], $registry->getConnection($id)?->toArray()['allowed_changes'] ?? null, $id);
        }
    }

    /**
     * A person who saves the step with every switch on and adds Jellyfin and Emby afterwards: the
     * new servers start with the switches' values, so each switch reads On again rather than
     * Differs by connection, and the Connections page's dialog checks them on a new connection.
     */
    public function testServersAddedAfterTheStepIsSavedTakeItsSwitches(): void
    {
        $this->connect([self::row('plex', 'plex', [])]);
        $this->saveEvery(['allow' => ['watch_history' => '1', 'episode_orders' => '1', 'library_agents' => '1', 'metadata_locks' => '1']]);

        $this->add('jellyfin', 'Jellyfin', 'jellyfin');
        $this->add('emby', 'Emby', 'emby');

        $registry = $this->service(ConnectionRegistry::class);
        foreach (['jellyfin', 'emby'] as $id) {
            self::assertSame(['watch_history', 'episode_orders', 'metadata_locks'], $registry->getConnection($id)?->toArray()['allowed_changes'] ?? null, $id);
        }
        $rows = $this->service(SetupConnectionDefaults::class)->rows();
        foreach ([...self::SERVER_CHANGES, ConnectionChange::LibraryAgents] as $change) {
            self::assertTrue(self::changeRow($rows, $change)['shared'], $change->label());
        }
        $html = $this->apps();
        self::assertStringNotContainsString('Differs by connection', (string) preg_replace('/\s+/', ' ', strip_tags($html)));
        foreach (self::SERVER_CHANGES as $change) {
            self::assertTrue(self::switchOn($html, $change->value), $change->label());
        }

        $this->service(\App\Web\Controllers\ConnectionsController::class)->connections(new Request('GET', '/settings/connections'));
        $data = $this->realRenderer->render('partials/settings/connections/dialog-data.php', Cast::toStringKeyedArray($this->rendered['pages/settings/connections.php']));
        self::assertStringContainsString('"startingChanges":["watch_history","episode_orders","library_agents","metadata_locks"]', $data, 'The dialog checks these on a new connection.');
    }

    /**
     * An install whose step was saved before the section kept its choices: a server added now starts
     * with each permission every server that offers it holds, which the switch shows, so the switch
     * still reads On, and a permission the servers differ on starts off.
     */
    public function testAServerAddedBeforeTheChoicesWereKeptStartsWithWhatTheSwitchesShow(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['allowed_changes' => ['watch_history', 'library_agents', 'episode_orders']]),
            self::row('jellyfin', 'jellyfin', ['allowed_changes' => ['watch_history']]),
        ]);

        $this->add('emby', 'Emby', 'emby');

        self::assertSame(['watch_history'], $this->service(ConnectionRegistry::class)->getConnection('emby')?->toArray()['allowed_changes'] ?? null);
        $rows = $this->service(SetupConnectionDefaults::class)->rows();
        self::assertTrue(self::changeRow($rows, ConnectionChange::WatchHistory)['shared']);
        self::assertTrue(self::changeRow($rows, ConnectionChange::LibraryAgents)['shared'], 'Only Plex offers it.');
        self::assertNull(self::changeRow($rows, ConnectionChange::EpisodeOrders)['shared'], 'The servers differed before Emby came.');
    }

    public function testTheScanChoiceWarnsWhenAServerWouldMissChanges(): void
    {
        $this->connect([
            self::row('plex', 'plex', ['scan_requests' => 'app']),
            self::row('jellyfin', 'jellyfin', ['scan_requests' => 'app']),
            self::row('sonarr', 'sonarr', ['scan_requests' => 'app']),
        ]);
        $store = self::createStub(FolderWatchStatusStore::class);
        $store->method('statuses')->willReturn(['plex' => FolderWatchStatus::No, 'jellyfin' => FolderWatchStatus::Yes]);
        $this->replace(FolderWatchStatusStore::class, $store);

        $scan = $this->service(SetupConnectionDefaults::class)->rows()['scan'];

        self::assertNotNull($scan);
        self::assertSame([
            'off' => FolderWatchStatus::No->namedWarning(ScanRequests::Off, 'Plex', 'such as files that Sonarr imports'),
            'app' => FolderWatchStatus::No->namedWarning(ScanRequests::App, 'Plex', 'such as files that Sonarr imports'),
        ], $scan['warnings'], 'Jellyfin watches its folders and Sonarr is no media server, so only Plex is named, and All Changes misses nothing.');
        self::assertStringStartsWith('Files added or moved outside Tabularr, such as files that Sonarr imports, stay unknown to Plex until its next scan. Plex does not watch', $scan['warnings']['app']);

        $html = $this->apps();
        self::assertStringContainsString('data-setup-scan-warnings="', $html);
        self::assertMatchesRegularExpression('/<p[^>]*data-setup-scan-warning[^>]*>Files added or moved outside Tabularr, such as files that Sonarr imports, stay unknown to Plex/', $html, 'The warning of the checked choice shows when the page opens.');
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function row(string $id, string $type, array $extra): array
    {
        return $extra + [
            'id' => $id, 'name' => match ($type) {
                'themoviedb' => 'TMDB',
                default => ucfirst($type),
            }, 'type' => $type, 'enabled' => true, 'address' => $type === 'themoviedb' ? '' : '10.0.0.9',
            'port' => 1000 + strlen($id), 'ssl' => false, 'base_url' => '', 'api_key' => 'own-key',
        ];
    }

    /**
     * Plex, Jellyfin, and Emby, each on its own port, with the permissions each has on.
     *
     * @param list<string> $plex
     * @param list<string> $jellyfin
     * @param list<string> $emby
     * @return list<array<string, mixed>>
     */
    private static function servers(array $plex, array $jellyfin, array $emby): array
    {
        return [
            self::row('plex', 'plex', ['port' => 32400, 'allowed_changes' => $plex]),
            self::row('jellyfin', 'jellyfin', ['port' => 8096, 'allowed_changes' => $jellyfin]),
            self::row('emby', 'emby', ['port' => 8097, 'allowed_changes' => $emby]),
        ];
    }

    /** Whether the section draws the switch of a permission on. */
    private static function switchOn(string $html, string $value): bool
    {
        self::assertSame(1, preg_match('/<input type="checkbox" role="switch" name="allow\[' . preg_quote($value, '/') . '\]"[^>]*>/', $html, $match), 'No switch for ' . $value);

        return str_contains($match[0] ?? '', ' checked');
    }

    /** Adds a connection through the Connections page's dialog, which posts no permission of its own here. */
    private function add(string $id, string $name, string $type): void
    {
        $response = $this->service(\App\Web\Controllers\ConnectionsController::class)->upsertConnection(new Request('POST', '/settings/connections/upsert', [], [], [
            'id' => $id, 'name' => $name, 'type' => $type, 'address' => '10.0.0.9', 'port' => (string) (8000 + strlen($id)), 'api_key' => 'own-key', 'enabled' => '1',
        ]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
    }

    /** @param list<array<string, mixed>> $rows */
    private function connect(array $rows): void
    {
        $this->changeConfig(static function (array $document) use ($rows): array {
            $document['connections'] = $rows;

            return $document;
        });
    }

    /**
     * @param array<string, mixed> $rows
     * @return array<string, mixed>
     */
    private static function changeRow(array $rows, ConnectionChange $change): array
    {
        foreach (Cast::toList($rows['changes'] ?? []) as $row) {
            if (is_array($row) && ($row['change'] ?? null) === $change) {
                return Cast::toStringKeyedArray($row);
            }
        }
        self::fail('No row for ' . $change->value);
    }

    private function apps(): string
    {
        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));

        return $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));
    }

    private function page(): string
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/connections', ['run' => 'first'], [], [], ['step' => 'connections']));
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, mixed}
     */
    private function saveEvery(array $body): array
    {
        return $this->jsonResponse($this->service(SetupConnectionsController::class)->saveEveryConnection($this->post('/setup/connections/every-connection', $body)));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, mixed}
     */
    private function saveMetadata(array $body): array
    {
        return $this->jsonResponse($this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', $body)));
    }

    /** @return array<string, mixed> every stored setting but the bookkeeping of the config.json sync, which each save moves */
    private function settingsBesidesSync(): array
    {
        $all = Cast::toStringKeyedArray($this->service(AppSettingsRepository::class)->getAll()->getValue());

        return array_filter($all, static fn(string $key): bool => !str_starts_with($key, 'config_sync.'), ARRAY_FILTER_USE_KEY);
    }

    private function stored(string $key): string
    {
        $stored = $this->service(AppSettingsRepository::class)->getByKey($key);
        self::assertTrue($stored->isSuccess());

        return Cast::toString($stored->getValue()['value'] ?? '');
    }
}
