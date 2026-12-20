<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DiscoveryHosts;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Web\Controllers\SetupConnectionsController;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Presenters\DetailsKeptWords;
use App\Web\Presenters\OrDivider;
use App\Web\Services\ConnectionFirstFill;
use App\Web\Services\MetadataProviderBackfill;
use App\Web\Services\ProviderDetailsChange;
use App\Web\Setup\SetupConnections;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\Connections\KeyedTmdbModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The setup's Connections step on a disposable install: the providers and Provider Language it
 * saves, and the apps that answered on this computer, each with what it needs to connect. Every
 * request to a service is a canned answer, so nothing reaches a real one.
 */
final class SetupConnectionsTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** @var list<string> */
    private array $asked = [];

    /** @var array<string, array<string, mixed>> what each address answers, and any other refuses the connection */
    private array $answers = [];

    public function testTheStepDrawsTheProvidersTheLanguageAndTheDialogAndAsksForItsApps(): void
    {
        $html = $this->page(['run' => 'first']);

        self::assertStringContainsString('hx-post="/setup/connections/discover"', $html);
        // The search finds Bazarr too, so the line shown while it runs names it.
        self::assertStringContainsString('Looking for Plex, Sonarr, Radarr, Lidarr, Bazarr, Jellyfin, and Emby on this computer…', $html);
        self::assertStringContainsString('<form class="setup-section" data-setup-form data-setup-changed-only="metadata.provider_language metadata.required_series_providers metadata.required_movie_providers library.new_paths_read_nfo details_kept[thetvdb] details_kept[themoviedb]" data-save-url="/setup/connections/save" data-setup-commit-always>', $html);
        self::assertStringContainsString('data-provider-types="thetvdb themoviedb"', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;metadata.provider_language&quot;', $html);
        self::assertStringContainsString('id="connection-modal"', $html);
        self::assertStringContainsString('id="connection-dialog-data"', $html);
        self::assertStringContainsString('<div id="connection-list" hidden></div>', $html);
        // A checkout carries no provider key, so each provider asks for the user's own.
        self::assertSame(2, substr_count($html, 'Needs a key of your own'));
        self::assertStringContainsString('data-action="setup.add-connection" data-type="themoviedb"', $html);
        self::assertSame([], $this->asked, 'Drawing the step asks no service anything.');

        $again = $this->page([]);
        self::assertStringNotContainsString('data-setup-commit-always', $again);
        self::assertStringContainsString('data-action="setup.save" data-next-url="/setup/libraries" data-setup-unset disabled', $again);
    }

    /**
     * The dialog's Account row says only what the sign-in needs, and the OR line waits right after
     * the second Account row, above the key, for the sign-in that `app/connection-autofill` shows.
     */
    public function testTheDialogShowsTheSignInAndTheKeyAsOneChoice(): void
    {
        $html = $this->page(['run' => 'first']);

        self::assertStringNotContainsString('To use a key of your own instead', $html);
        self::assertStringContainsString('Sign in as an administrator of the Jellyfin server at the address above', $html);
        // In the desktop window plex.tv opens in the web browser, and its page says only that the
        // sign-in succeeded, so the Account row says there, before the click, to come back.
        self::assertStringContainsString('"site":"plex.tv"', $html);
        self::assertStringContainsString('"signInHelpInBrowser":{"plex":"Sign In with Plex opens plex.tv in your web browser. Once plex.tv says that you signed in, come back to this window, where you choose your server.', $html);
        self::assertMatchesRegularExpression(
            '~<div class="field modal-form-row" id="connection-sign-in-row-after" hidden>.*?<div class="modal-form-control" id="connection-sign-in-after"></div>\s*</div>\s*'
                . preg_quote(OrDivider::html(['id' => 'connection-sign-in-or', 'hidden' => true]), '~') . '.*?<div class="field modal-form-row" id="connection-api-key-row">~s',
            $html,
        );
    }

    public function testAProviderWithAConnectionIsARowThatTurnsItOffAndOnAgain(): void
    {
        $this->withTmdb();
        $setup = $this->service(SetupConnections::class);
        $rows = array_column($setup->providers(true), null, 'type');
        self::assertSame([true, true], [$rows['themoviedb']['exists'], $rows['themoviedb']['on']]);
        self::assertStringContainsString('name="provider[themoviedb]" value="1"', $this->page([]));

        [$status, $body] = $this->save(['metadata.provider_language' => 'en-US', 'provider' => ['themoviedb' => '0']]);

        self::assertSame([200, ['ok' => true]], [$status, $body]);
        self::assertFalse($this->connection('tmdb')['enabled']);
        self::assertSame('own-key', $this->connection('tmdb')['api_key'], 'Turning a provider off keeps its connection and its key.');

        $this->save(['metadata.provider_language' => 'en-US', 'provider' => ['themoviedb' => '1']]);
        self::assertTrue($this->connection('tmdb')['enabled']);
    }

    /**
     * With TMDB alone, the provider row says it looks titles up by each folder's name and year, as
     * Title Matching does with no app, and with a Sonarr beside it, by the IDs the apps hold.
     */
    public function testAProviderRowNamesWhatItLooksUpByFromWhatIsConnected(): void
    {
        $this->withTmdb();
        $alone = $this->page([]);
        self::assertStringContainsString('Looks up titles, summaries, and artwork by the name and year of each folder.', $alone);
        self::assertStringNotContainsString('your apps hold', $alone);

        $this->changeConfig(static function (array $document): array {
            $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
            $connections[] = ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];
            $document['connections'] = $connections;

            return $document;
        });
        self::assertStringContainsString('Looks up titles, summaries, and artwork by the IDs your apps hold.', $this->page([]));
    }

    /**
     * A TMDB or TheTVDB row that turns its provider on and off offers Details to Keep, with the
     * words of the connection dialog and the stored choice, and posts it only when it changed. A
     * provider that needs a key of its own and has no connection offers it in its dialog instead.
     */
    public function testAProviderRowOffersDetailsToKeepWithTheDialogsWords(): void
    {
        $this->withTmdb();

        $html = $this->page([]);

        self::assertStringContainsString('data-setup-changed-only="metadata.provider_language metadata.required_series_providers metadata.required_movie_providers library.new_paths_read_nfo details_kept[thetvdb] details_kept[themoviedb]"', $html);
        self::assertMatchesRegularExpression('~<input type="radio" class="segmented-control__input" id="setup-details-themoviedb-standard" name="details_kept\[themoviedb\]" value="standard" checked>~', $html);
        self::assertStringContainsString('name="details_kept[themoviedb]" value="detailed">', $html);
        self::assertStringContainsString(DetailsKeptWords::choicesHtml('themoviedb'), $html);
        self::assertStringContainsString(DetailsKeptWords::addsHtml('themoviedb', 'setup-row__desc'), $html);
        self::assertSame(1, substr_count($html, DetailsKeptWords::LATER), 'Only the connection dialog the step opens says it, because Setup chooses before the first scan fetches anything.');
        self::assertStringNotContainsString('name="details_kept[thetvdb]"', $html, 'TheTVDB needs its own key and has no connection, so its dialog asks.');
    }

    /**
     * The step's save stores Details to Keep on every connection of the provider, refuses a value
     * off its choices before anything is written, and a row whose connection keeps rows of details
     * carries the sentence that the step asks with before Standard deletes them.
     */
    public function testTheSaveStoresDetailsToKeepAndAsksBeforeStandardDeletesDetails(): void
    {
        $this->withTmdb();
        $kept = 0;
        $change = $this->createStub(ProviderDetailsChange::class);
        $change->method('keptRows')->willReturnCallback(static function () use (&$kept): Result {
            return Result::successWithInt($kept, '');
        });
        $change->method('afterSave')->willReturn([]);
        $this->replace(ProviderDetailsChange::class, $change);
        self::assertStringNotContainsString('data-setup-details-drop', $this->page([]), 'A connection that keeps no rows deletes nothing, so nothing asks.');

        [$status, $body] = $this->save(['metadata.provider_language' => 'en-US', 'details_kept' => ['themoviedb' => 'detailed']]);
        self::assertSame([200, ['ok' => true]], [$status, $body]);
        self::assertSame(DetailsKept::Detailed, $this->service(ConnectionRegistry::class)->getConnection('tmdb')?->detailsKept);

        [$status, $body] = $this->save(['metadata.provider_language' => 'en-US', 'details_kept' => ['themoviedb' => 'everything']]);
        self::assertSame([400, 'Choose Details to Keep from its choices.'], [$status, $this->arrayValue($body)['error'] ?? null]);
        self::assertSame(DetailsKept::Detailed, $this->service(ConnectionRegistry::class)->getConnection('tmdb')?->detailsKept);

        $kept = 12400;
        $html = $this->page([]);
        self::assertStringContainsString('data-setup-details-drop="Saving deletes the 12,400 rows of', $html);
        self::assertStringContainsString('and choosing Detailed again fills them in again in the background."', $html);

        [$status] = $this->save(['metadata.provider_language' => 'en-US', 'details_kept' => ['themoviedb' => 'standard']]);
        self::assertSame(200, $status);
        self::assertSame(DetailsKept::Standard, $this->service(ConnectionRegistry::class)->getConnection('tmdb')?->detailsKept);
    }

    /** A package with the keys leaves a connection without one, and a build without them then says what it needs. */
    public function testAProviderWhoseConnectionHoldsNoKeyAsksForOne(): void
    {
        $this->withTmdb('');

        $rows = array_column($this->service(SetupConnections::class)->providers(false), null, 'type');
        self::assertSame([true, true, false], [$rows['themoviedb']['exists'], $rows['themoviedb']['needsOwnKey'], $rows['themoviedb']['holdsKey']]);
        self::assertStringContainsString("Enter it in the connection's settings on the", $this->page([]));

        $this->withTmdb();
        self::assertStringNotContainsString("Enter it in the connection's settings on the", $this->page([]));
    }

    public function testTheSaveStoresTheLanguageAndRefusesOneOffTheList(): void
    {
        [$status, $body] = $this->save(['metadata.provider_language' => 'de-DE', 'provider' => ['themoviedb' => '1']]);

        self::assertSame([200, ['ok' => true]], [$status, $body]);
        self::assertSame('de-DE', $this->storedLanguage());
        self::assertSame([], $this->service(ConnectionRegistry::class)->getConnections(), 'A provider that needs its own key is not added without one.');

        [$status] = $this->save(['metadata_provider_language' => 'fr-FR']);
        self::assertSame(200, $status, 'A multipart post names the setting with an underscore.');
        self::assertSame('fr-FR', $this->storedLanguage());

        [$status, $body] = $this->save(['metadata.provider_language' => 'xx-Nowhere']);

        self::assertSame(400, $status);
        self::assertSame(NameMark::fromStars('Choose a *Provider Language* from the list.'), $this->arrayValue($body)['error'] ?? null);
        self::assertSame('fr-FR', $this->storedLanguage());
    }

    /**
     * A provider turned back on after the library's first scan owes every movie and series title
     * it holds no answer for, so the next plain scan searches those no source names, and it queues
     * Get Latest from it, as an added provider does. A save that leaves it on owes nothing more.
     */
    public function testAProviderTurnedBackOnOwesItsTitlesAndQueuesItsFetch(): void
    {
        $this->withTmdb();
        $this->save(['metadata.provider_language' => 'en-US', 'provider' => ['themoviedb' => '0']]);
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (41, 'Some Film', '/media/Movies/Some Film (2001)', 'movie', '2026-12-03', '2026-12-03'),
            (42, 'Some Show', '/media/Shows/Some Show', 'series', '2026-12-03', '2026-12-03'),
            (43, 'Some Album', '/media/Music/Some Album', 'album', '2026-12-03', '2026-12-03')");
        $backfill = self::createStub(MetadataProviderBackfill::class);
        $backfill->method('queue')->willReturn('Get Latest from TMDB');
        $this->replace(MetadataProviderBackfill::class, $backfill);
        $this->rebuild(ConnectionFirstFill::class, SetupConnections::class, SetupConnectionsController::class);

        $response = $this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', ['metadata.provider_language' => 'en-US', 'provider' => ['themoviedb' => '1']]));
        $again = $this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', ['metadata.provider_language' => 'en-US', 'provider' => ['themoviedb' => '1']]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(
            ['connection-saved' => ['message' => 'TMDB is turned on, and Get Latest from TMDB is queued to fetch every movie and series.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
        self::assertArrayNotHasKey('HX-Trigger', $again->getHeaders(), 'A save that leaves the provider on queues nothing.');
        $connectionId = $this->db->querySingle("SELECT id FROM connections WHERE config_key = 'tmdb'");
        $owed = $this->db->querySingle("SELECT group_concat(subject_id) FROM (SELECT subject_id FROM scan_owed_work_items WHERE reason = 'provider-fetch' AND source = '" . Cast::toInt($connectionId) . "' ORDER BY subject_id)");
        self::assertSame('41,42', $owed, 'The movie and the series are owed, and the album is not.');
    }

    /** A provider added with this build's key queues its first fetch, and the answer says so. */
    public function testAnAddedProviderSaysWhichFetchItQueued(): void
    {
        $backfill = self::createStub(MetadataProviderBackfill::class);
        $backfill->method('queue')->willReturn('Get Latest from TMDB');
        $this->replace(MetadataProviderBackfill::class, $backfill);
        $this->rebuild(ConnectionFirstFill::class, SetupConnections::class, SetupConnectionsController::class);
        ConnectionTypes::install([...array_diff(ConnectionsDefinitions::MODULES, [TmdbModule::class]), KeyedTmdbModule::class]);
        try {
            $response = $this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', ['metadata.provider_language' => 'de-DE', 'provider' => ['themoviedb' => '1']]));
            $again = $this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', ['metadata.provider_language' => 'fr-FR', 'provider' => ['themoviedb' => '1']]));
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(
            ['connection-saved' => ['message' => 'TMDB is added, and Get Latest from TMDB is queued to fetch every movie and series.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
        self::assertArrayNotHasKey('HX-Trigger', $again->getHeaders(), 'A save that adds no provider queues nothing.');
    }

    public function testARefusedProviderLeavesTheLanguageAsItWas(): void
    {
        $this->withTmdb();
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('metadata.provider_language', 'de-DE'));
        $refusing = self::createStub(LibrariesAndConnectionsSave::class);
        $refusing->method('saveConnections')->willReturn(Result::runtimeFailure('The file could not be written.'));
        $this->replace(LibrariesAndConnectionsSave::class, $refusing);

        [$status, $body] = $this->save(['metadata.provider_language' => 'fr-FR', 'provider' => ['themoviedb' => '0']]);

        self::assertSame([500, 'The file could not be written.'], [$status, $this->arrayValue($body)['error'] ?? null]);
        self::assertSame('de-DE', $this->storedLanguage());

        [$status] = $this->save(['metadata.provider_language' => 'fr-FR', 'provider' => ['themoviedb' => '1']]);
        self::assertSame([200, 'fr-FR'], [$status, $this->storedLanguage()], 'A save that changes no provider writes no connection.');
    }

    /**
     * Each app shows the state the monitor holds, and the step asks an app the monitor has not
     * asked yet, such as one just saved, so no row is left without one.
     */
    public function testEveryAppShowsAStateAndTheStepAsksAnAppTheMonitorHasNotAsked(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [];
            foreach (['sonarr' => 1, 'radarr' => 2, 'lidarr' => 3, 'tdarr' => 4] as $type => $port) {
                $document['connections'][] = ['id' => $type, 'name' => ucfirst($type), 'type' => $type, 'enabled' => true, 'address' => '10.0.0.9', 'port' => $port, 'ssl' => false, 'base_url' => '', 'api_key' => 'key-' . $type];
            }

            return $document;
        });
        $this->answer([]);
        $ledger = $this->service(ConnectionHealthLedger::class);
        foreach (['radarr' => [null], 'lidarr' => [null, 'down', 'down']] as $id => $answers) {
            $connection = $this->service(ConnectionRegistry::class)->getConnection($id);
            self::assertNotNull($connection);
            foreach ($answers as $failure) {
                self::assertSucceeded($ledger->observe($id, ConnectionHealthLedger::fingerprint($connection), $failure, '2026-11-23 00:00:00.000', 2));
            }
        }
        $asked = [];
        $monitor = self::createStub(ConnectionMonitoringDuty::class);
        $monitor->method('watches')->willReturn(true);
        $monitor->method('check')->willReturnCallback(static function (Connection $connection) use (&$asked): Result {
            $asked[] = $connection->id;

            return Result::successWithBool($connection->id === 'sonarr');
        });
        $this->replace(ConnectionMonitoringDuty::class, $monitor);

        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $html = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));

        $rows = [];
        foreach (array_slice(explode('<div class="card card--sm setup-conn">', $html), 1) as $row) {
            preg_match('/data-conn-id="(\w+)"/', $row, $id);
            $rows[$id[1] ?? ''] = [str_contains($row, 'Connected'), str_contains($row, 'Not Answering')];
        }
        self::assertSame(['sonarr', 'tdarr'], $asked, 'Only the apps the monitor has not asked are asked.');
        self::assertSame(['sonarr' => [true, false], 'radarr' => [true, false], 'lidarr' => [false, true], 'tdarr' => [false, true]], $rows);
        self::assertSame(4, substr_count($html, '<span class="setup-conn__state">'), 'Every row keeps its state column, so every Edit lines up.');
    }

    /** A server is known by the id it reports, whichever of its addresses the connection holds. */
    public function testAPlexOrJellyfinConnectedByAnotherAddressIsNotOfferedAgain(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.lan', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'a'],
                ['id' => 'jellyfin', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'enabled' => true, 'address' => '192.168.1.30', 'port' => 8096, 'ssl' => false, 'base_url' => 'jf', 'api_key' => 'b'],
            ];

            return $document;
        });
        $plex = static fn(string $id): array => Fixture::response('<MediaContainer size="0" machineIdentifier="' . $id . '" version="1.41.3"/>');
        $jellyfin = static fn(string $id): array => Fixture::response('{"ProductName":"Jellyfin Server","Id":"' . $id . '"}');
        $found = fn(): array => array_column(array_map(static fn($service): array => $service->toArray(), $this->service(SetupConnections::class)->found()), 'type');

        $this->answer([
            'http://127.0.0.1:32400/identity'                  => $plex('f3a9c0e1d2b4a6c8'),
            'http://nas.lan:32400/identity'                    => $plex('f3a9c0e1d2b4a6c8'),
            'http://127.0.0.1:8096/System/Info/Public'         => $jellyfin('9f3c1d2b4a6c8e0f'),
            'http://192.168.1.30:8096/jf/System/Info/Public'   => $jellyfin('9f3c1d2b4a6c8e0f'),
        ]);
        self::assertSame([], $found());

        $this->answers = [
            'http://127.0.0.1:32400/identity'          => $plex('f3a9c0e1d2b4a6c8'),
            'http://nas.lan:32400/identity'            => $plex('0000000011111111'),
            'http://127.0.0.1:8096/System/Info/Public' => $jellyfin('9f3c1d2b4a6c8e0f'),
        ];
        self::assertSame(['plex', 'jellyfin'], $found(), 'Another server, and one whose connection does not answer, are still offered.');
    }

    /**
     * The services found are listed by kind in the order Add Connection lists the kinds: media
     * managers, media servers, metadata providers, subtitle managers, and encoders.
     */
    public function testTheServicesFoundAreListedByKindInTheOrderAddConnectionShows(): void
    {
        $this->answer([
            'http://127.0.0.1:6767/'          => Fixture::response('<title>Bazarr</title>'),
            'http://127.0.0.1:32400/identity' => Fixture::response('<MediaContainer size="0" machineIdentifier="f3a9c0e1d2b4a6c8" version="1.41.3.9314-a0bfb8370"/>'),
            'http://127.0.0.1:7878/login'     => Fixture::response('<title>Login - Radarr</title>'),
        ]);
        $this->replace(DiscoveryHosts::class, new class extends DiscoveryHosts {
            public function __construct() {}

            protected function inContainer(): bool
            {
                return false;
            }
        });

        self::assertSame(['radarr', 'plex', 'bazarr'], array_map(static fn($service): string => $service->type, $this->service(SetupConnections::class)->found()));
    }

    public function testDiscoveryListsWhatAnsweredAndLeavesOutWhatIsAlreadyConnected(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'localhost', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'stored-secret-5f1c'],
            ];

            return $document;
        });
        $this->answer([
            'http://127.0.0.1:8989/login'     => Fixture::response('<title>Login - Sonarr</title>'),
            'http://127.0.0.1:7878/login'     => Fixture::response('<title>Login - Radarr</title>'),
            'http://127.0.0.1:32400/identity' => Fixture::response('<MediaContainer size="0" machineIdentifier="f3a9c0e1d2b4a6c8" version="1.41.3.9314-a0bfb8370"/>'),
        ]);

        // The machine that runs the test can be a container, whose host is asked too.
        $this->replace(DiscoveryHosts::class, new class extends DiscoveryHosts {
            public function __construct() {}

            protected function inContainer(): bool
            {
                return false;
            }
        });

        $found = $this->service(SetupConnections::class)->found();

        self::assertSame([['radarr', '127.0.0.1', 7878], ['plex', '127.0.0.1', 32400]], array_map(static fn($service): array => [$service->type, $service->address, $service->port], $found));
        self::assertContains('http://127.0.0.1:8096/System/Info/Public', $this->asked);
        self::assertSame([], array_filter($this->asked, static fn(string $url): bool => !str_starts_with($url, 'http://127.0.0.1:') && !str_starts_with($url, 'https://127.0.0.1:')), 'Only this computer is asked.');

        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $html = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));

        self::assertStringContainsString('<h3 class="setup-section__title">Your Apps</h3>', $html);
        self::assertStringContainsString('Sonarr at localhost:8989.', $html);
        self::assertStringContainsString('data-action="setup.edit-connection"', $html);
        self::assertStringContainsString('data-conn-has-api-key="1"', $html);
        self::assertStringNotContainsString('stored-secret-5f1c', $html, 'No stored key reaches the page.');
        self::assertStringContainsString('Found on This Computer', $html);
        self::assertStringContainsString('Radarr answered at 127.0.0.1:7878.', $html);
        self::assertStringContainsString('Plex 1.41.3.9314-a0bfb8370 answered at 127.0.0.1:32400.', $html);
        self::assertStringContainsString('data-server-id="f3a9c0e1d2b4a6c8"', $html);
        self::assertStringContainsString('data-action="setup.account-sign-in"', $html);
        self::assertStringContainsString('Sign In with Plex</button>', $html);
        self::assertStringContainsString('<span class="setup-conn__line setup-conn__line--desktop">Sign In with Plex opens plex.tv in your web browser. Once plex.tv says that you signed in, come back to this window.</span>', $html, 'The desktop window says before the click where to go once plex.tv says it is done.');
        self::assertStringContainsString('data-connect-with="account"', $html);
        self::assertStringContainsString('Find the key under Get Info → View XML on any title in Plex Web.', $html, 'A found Plex takes a pasted key too.');
        self::assertStringContainsString('>Visit support.plex.tv</a>', $html);
        self::assertSame(1, substr_count($html, OrDivider::html()), 'Radarr takes its key alone, and Plex its sign-in or its key.');
        self::assertStringContainsString('Add Another Connection', $html);
    }

    public function testWithNothingConnectedAndNothingFoundTheStepIsCalm(): void
    {
        $this->answer([]);

        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $html = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));

        self::assertStringContainsString('No apps answered on this computer', $html);
        self::assertStringContainsString('data-action="setup.add-connection"><i', $html);
        self::assertStringNotContainsString('Found on This Computer', $html);
        self::assertStringNotContainsString('setup-add-more', $html);
    }

    /**
     * The comparison of the apps' settings shows the connected apps first, on the page and in each
     * answer that draws the apps again, so an app connected in the step moves up without a reload.
     */
    public function testTheComparisonShowsTheConnectedAppsFirstOnThePageAndAfterEachDrawing(): void
    {
        $connect = function (string ...$types): void {
            $this->changeConfig(static function (array $document) use ($types): array {
                $document['connections'] = [];
                foreach (array_values($types) as $port => $type) {
                    $document['connections'][] = ['id' => $type, 'name' => ucfirst($type), 'type' => $type, 'enabled' => true, 'address' => '10.0.0.9', 'port' => $port + 1, 'ssl' => false, 'base_url' => '', 'api_key' => 'key-' . $type];
                }

                return $document;
            });
        };
        $this->answer([]);

        $connect('sonarr', 'themoviedb');
        $page = $this->page([]);
        self::assertStringContainsString('<summary>Compare with the Settings of Your Other Apps</summary>', $page);
        self::assertStringContainsString('<div id="setup-match" class="setup-match">', $page);
        self::assertStringContainsString('>Show Plex, Jellyfin, Emby, and Radarr Too</button>', $page);

        $connect('sonarr', 'themoviedb', 'emby');
        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $apps = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));
        self::assertStringContainsString('<div id="setup-match" class="setup-match" hx-swap-oob="true">', $apps);
        self::assertStringContainsString('>Show Plex, Jellyfin, and Radarr Too</button>', $apps);
        self::assertSame(1, substr_count($apps, 'id="setup-match"'));
    }

    /**
     * A found Jellyfin or Emby signs in with an administrator's username and password, and
     * Jellyfin's also with Quick Connect. Each takes a pasted API key in place of its sign-in, with
     * the place the server makes one and a link to that page, and only the key is required while
     * the key shows.
     */
    public function testAFoundJellyfinAndEmbySignInOrTakeAKeyAndSayWhereItIsMade(): void
    {
        $this->answer([
            'http://127.0.0.1:8096/System/Info/Public' => Fixture::response('{"ProductName":"Jellyfin Server","ServerName":"den","Version":"10.10.7","Id":"9f3c1d2b4a6c8e0f"}'),
            'http://127.0.0.1:8097/System/Info/Public' => Fixture::response('{"ServerName":"attic","Version":"4.9.1.80","Id":"4e8a2c6b0d1f3a5c"}'),
        ]);
        $this->replace(DiscoveryHosts::class, new class extends DiscoveryHosts {
            public function __construct() {}

            protected function inContainer(): bool
            {
                return false;
            }
        });

        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $html = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));

        self::assertStringContainsString('Jellyfin 10.10.7 answered at 127.0.0.1:8096 as den.', $html);
        self::assertStringContainsString('Emby 4.9.1.80 answered at 127.0.0.1:8097 as attic.', $html);
        self::assertSame(2, substr_count($html, 'name="api_key"'));
        self::assertSame(0, substr_count($html, 'name="api_key" class="control control--mono" required'), 'Either way connects, so neither is required.');
        self::assertSame(0, substr_count($html, 'data-setup-key-field hidden'), 'The key shows beside the sign-in.');
        self::assertSame(2, substr_count($html, OrDivider::html()), 'The OR line stands between the sign-in and the key.');
        self::assertSame(2, substr_count($html, 'data-setup-connect="sign-in"'));
        self::assertSame(2, substr_count($html, 'data-setup-connect="key"'));
        self::assertSame(2, substr_count($html, 'data-connect-with="login"'));
        self::assertSame(2, substr_count($html, 'name="username"'));
        self::assertSame(2, substr_count($html, 'name="password"'));
        self::assertStringContainsString('Sign in as an administrator of Jellyfin. When the connection is saved, Tabularr creates an API key named Tabularr and stores that key, never your password.', $html);
        self::assertStringContainsString('Sign in as an administrator of Emby.', $html);
        self::assertSame(1, substr_count($html, 'data-action="setup.quick-connect"'), 'Only Jellyfin has Quick Connect.');
        self::assertStringNotContainsString('Instead</button>', $html, 'No button swaps one way for the other.');
        self::assertStringContainsString('Create a key in Jellyfin under ' . SettingsPath::of('Dashboard', 'API Keys') . '.', $html);
        self::assertStringContainsString('href="http://127.0.0.1:8096/web/#/dashboard/keys"', $html);
        self::assertStringContainsString('Create a key in Emby under ' . SettingsPath::of('Settings', 'API Keys') . '.', $html);
        self::assertStringContainsString('href="http://127.0.0.1:8097/web/index.html#!/apikeys"', $html);

        // A browser on another computer opens the link at the host it reached the app by.
        $this->service(SetupConnectionsController::class)->discover(new Request('POST', '/setup/connections/discover', [], ['host' => 'media.lan:7676'], []));
        $remote = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));
        self::assertStringContainsString('href="http://media.lan:8096/web/#/dashboard/keys"', $remote);
        self::assertStringContainsString('value="127.0.0.1:8096"', $remote, 'The address the app connects to stays this computer.');
    }

    /**
     * A found row holds a username, a password, and an API key, and the page's script sends them.
     * The row is still a form that posts, so a submit the script does not take, because it did not
     * load, never writes those fields into the address of the page.
     */
    public function testAFoundRowIsAFormThatPosts(): void
    {
        $this->answer([
            'http://127.0.0.1:8096/System/Info/Public' => Fixture::response('{"ProductName":"Jellyfin Server","ServerName":"den","Version":"10.10.7","Id":"9f3c1d2b4a6c8e0f"}'),
        ]);
        $this->replace(DiscoveryHosts::class, new class extends DiscoveryHosts {
            public function __construct() {}

            protected function inContainer(): bool
            {
                return false;
            }
        });

        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $html = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));

        self::assertSame(1, preg_match_all('~<form\b[^>]*\bdata-setup-found\b[^>]*>~', $html, $rows), 'The test needs a found row.');
        foreach ($rows[0] as $row) {
            self::assertStringContainsString(' method="post"', $row);
        }
        self::assertStringContainsString('name="password"', $html);
    }

    /** Jellyfin and Emby are looked for on their https port, and on the port beside the default once one answers there. */
    public function testJellyfinAndEmbyAreLookedForOnTheirOtherPorts(): void
    {
        $this->answer([]);
        self::assertSucceeded($this->service(ConnectionDetection::class)->detect(''));
        self::assertContains('https://127.0.0.1:8920/System/Info/Public', $this->asked);
        self::assertNotContains('http://127.0.0.1:8097/System/Info/Public', $this->asked, 'Nothing answered at 8096, so 8097 is not asked.');

        $this->asked = [];
        $this->answer(['http://127.0.0.1:8096/System/Info/Public' => Fixture::response('{"ProductName":"Jellyfin Server","Id":"9f3c1d2b4a6c8e0f"}')]);
        $found = $this->service(ConnectionDetection::class)->detect('');
        self::assertTrue($found->isSuccess());

        self::assertContains('http://127.0.0.1:8097/System/Info/Public', $this->asked);
        self::assertSame([['jellyfin', 8096]], array_map(static fn($service): array => [$service->type, $service->port], $found->getValue()));
    }

    /** @return array<string, array{string, string, string}> the type at the default port, the type beside it, and the one connected */
    public static function neighbors(): array
    {
        return [
            'Jellyfin connected, Emby beside it'   => ['jellyfin', 'emby', 'jellyfin'],
            'Emby connected, Jellyfin beside it'   => ['emby', 'jellyfin', 'emby'],
            'Emby beside a connected Jellyfin'     => ['jellyfin', 'emby', 'emby'],
            'Jellyfin beside a connected Emby'     => ['emby', 'jellyfin', 'jellyfin'],
        ];
    }

    /**
     * A Jellyfin and an Emby on one computer, at the default port and at the port beside it, stay
     * in Found on This Computer until each is itself connected, because the server at the default
     * port leads to the one beside it whether or not a connection already holds it.
     */
    #[DataProvider('neighbors')]
    public function testAFoundServerStaysUntilItIsItselfConnected(string $atDefault, string $beside, string $connected): void
    {
        $answer = static fn(string $type, string $id): array => Fixture::response($type === 'jellyfin'
            ? '{"ProductName":"Jellyfin Server","ServerName":"den","Version":"10.11.11","Id":"' . $id . '"}'
            : '{"ServerName":"attic","Version":"4.9.5.0","Id":"' . $id . '"}');
        $ids = [$atDefault => '9f3c1d2b4a6c8e0f', $beside => '4e8a2c6b0d1f3a5c'];
        $ports = [$atDefault => 8096, $beside => 8097];
        $this->answer([
            'http://127.0.0.1:8096/System/Info/Public' => $answer($atDefault, $ids[$atDefault]),
            'http://127.0.0.1:8097/System/Info/Public' => $answer($beside, $ids[$beside]),
        ]);
        $this->replace(DiscoveryHosts::class, new class extends DiscoveryHosts {
            public function __construct() {}

            protected function inContainer(): bool
            {
                return false;
            }
        });
        $found = static fn(array $services): array => array_map(static fn(DetectedService $service): array => [$service->type, $service->port], array_values(array_filter($services, static fn(mixed $service): bool => $service instanceof DetectedService)));
        self::assertSame([[$atDefault, 8096], [$beside, 8097]], $found($this->service(SetupConnections::class)->found()));

        $this->changeConfig(static function (array $document) use ($connected, $ports): array {
            $document['connections'] = [
                ['id' => $connected, 'name' => ucfirst($connected), 'type' => $connected, 'enabled' => true, 'address' => 'localhost', 'port' => $ports[$connected], 'ssl' => false, 'base_url' => '', 'api_key' => 'key-' . $connected],
            ];

            return $document;
        });
        $this->answers['http://localhost:' . $ports[$connected] . '/System/Info/Public'] = $answer($connected, $ids[$connected]);
        $other = $connected === $atDefault ? $beside : $atDefault;

        self::assertSame([[$other, $ports[$other]]], $found($this->service(SetupConnections::class)->found()));
    }

    /**
     * Discovery gets the canned answer for each address it asks, and a refused connection for
     * any other.
     *
     * @param array<string, array<string, mixed>> $answers
     */
    private function answer(array $answers): void
    {
        $this->answers = $answers;
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(function (array $requests): array {
            $responses = [];
            foreach ($requests as $index => $request) {
                $url = Cast::toString(is_array($request) ? ($request['url'] ?? '') : '');
                $this->asked[] = $url;
                $responses[$index] = $this->answers[$url] ?? Fixture::response('', 0, 'Connection refused');
            }

            return $responses;
        });
        $logger = $this->service(LoggerInterface::class);
        $this->replace(ConnectionDetection::class, new ConnectionDetection($this->service(ConnectionDetectorRegistry::class), new ConnectionHttp($http, $logger), $logger));
    }

    /** Connects TMDB with a key of the user's own, or with none. */
    private function withTmdb(string $key = 'own-key'): void
    {
        $this->changeConfig(static function (array $document) use ($key): array {
            $document['connections'] = [
                ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => '', 'port' => 443, 'ssl' => false, 'base_url' => '', 'api_key' => $key],
            ];

            return $document;
        });
    }

    /** @param array<string, string> $query */
    private function page(array $query): string
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/connections', $query, [], [], ['step' => 'connections']));
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, mixed}
     */
    private function save(array $body): array
    {
        return $this->jsonResponse($this->service(SetupConnectionsController::class)->save($this->post('/setup/connections/save', $body)));
    }

    private function storedLanguage(): string
    {
        $stored = $this->service(AppSettingsRepository::class)->getByKey('metadata.provider_language');
        self::assertTrue($stored->isSuccess());

        return Cast::toString($stored->getValue()['value'] ?? '');
    }

    /** @return array<string, mixed> */
    private function connection(string $id): array
    {
        $connection = $this->service(ConnectionRegistry::class)->getConnection($id);
        self::assertNotNull($connection);

        return $connection->toArray();
    }
}
