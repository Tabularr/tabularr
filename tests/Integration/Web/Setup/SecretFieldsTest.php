<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Auth\UserRepository;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\SetupConnectionsController;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Setup\SetupSecurityStep;
use App\Web\Setup\SetupStep;
use Tests\Support\AssertsResults;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * No page of Setup or Settings → Connections carries a saved key or password. A field that
 * holds one says so in its placeholder, and Show asks for the key on its own.
 */
final class SecretFieldsTest extends SettingsControllerFixture
{
    use AssertsResults;

    private const array KEYS = [
        'sonarr' => 'sonarr-key-7f3a9c2e51d84b06',
        'plex' => 'plex-token-Qx8vR2mN4kLp',
        'tmdb' => 'tmdb-key-0b5e7d9a3c1f4862',
    ];

    private const string PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$c2FsdHNhbHQ$aGFzaGhhc2hoYXNo';

    /** The switch that keeps every request on this machine, set for the whole test. */
    private const string NO_REQUESTS = 'APP_DISABLE_OUTBOUND_REQUESTS';

    protected function setUp(): void
    {
        putenv(self::NO_REQUESTS . '=1');
        parent::setUp();
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => self::KEYS['sonarr']],
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => self::KEYS['plex']],
                ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => '', 'port' => 443, 'ssl' => false, 'base_url' => '', 'api_key' => self::KEYS['tmdb']],
            ];

            return $document;
        });
        self::assertSucceeded($this->service(UserRepository::class)->upsertCredential('owner', self::PASSWORD_HASH));
        $monitor = self::createStub(ConnectionMonitoringDuty::class);
        $monitor->method('watches')->willReturn(true);
        $monitor->method('check')->willReturn(Result::successWithBool(true));
        $this->replace(ConnectionMonitoringDuty::class, $monitor);
        // Discovery asks the usual ports of this computer, so every answer is a refusal here.
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(static fn(array $requests): array => array_map(static fn(): array => Fixture::response('', 0, 'Connection refused'), $requests));
        $logger = $this->service(LoggerInterface::class);
        $this->replace(ConnectionDetection::class, new ConnectionDetection($this->service(ConnectionDetectorRegistry::class), new ConnectionHttp($http, $logger), $logger));
    }

    protected function tearDown(): void
    {
        putenv(self::NO_REQUESTS);
        parent::tearDown();
    }

    public function testNoSetupStepAndNoConnectionsPageCarriesASavedSecret(): void
    {
        $pages = [];
        foreach (SetupStep::cases() as $step) {
            foreach ([['run' => 'first'], []] as $query) {
                $response = $this->service(SetupController::class)->show(new Request('GET', $step->url(), $query, ['host' => '192.168.1.10:7676'], [], ['step' => $step->value]));
                self::assertSame(200, $response->getStatusCode());
                $pages[$step->value . ' ' . http_build_query($query)] = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
            }
        }
        $this->service(SetupConnectionsController::class)->discover($this->post('/setup/connections/discover'));
        $pages['the apps'] = $this->realRenderer->render('partials/setup/connections-apps.php', Cast::toStringKeyedArray($this->rendered['partials/setup/connections-apps.php']));
        $this->service(ConnectionsController::class)->connections(new Request('GET', '/settings/connections'));
        $pages['Settings → Connections'] = $this->realRenderer->render('pages/settings/connections.php', Cast::toStringKeyedArray($this->rendered['pages/settings/connections.php']));

        foreach ($pages as $name => $html) {
            self::assertNotSame('', $html, $name);
            foreach ([...array_values(self::KEYS), self::PASSWORD_HASH, 'c2FsdHNhbHQ'] as $secret) {
                self::assertStringNotContainsString($secret, $html, $name . ' carries a saved secret.');
            }
        }
        self::assertStringContainsString('data-conn-has-api-key="1"', $pages['the apps']);
    }

    public function testThePasswordFieldSaysAPasswordIsSaved(): void
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/security', [], [], [], ['step' => 'security']));
        self::assertSame(200, $response->getStatusCode());
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertMatchesRegularExpression(
            '/<input type="password" class="control" id="setup-password" name="password" autocomplete="new-password" placeholder="' . preg_quote(SetupSecurityStep::SAVED_SIGN_IN_HINT, '/') . '"/u',
            $html,
        );
        self::assertStringNotContainsString('value="' . self::PASSWORD_HASH, $html);
    }

    public function testEveryKeyFieldAsksForANewSecretSoNoBrowserFillsASavedSignIn(): void
    {
        $this->service(SetupController::class)->show(new Request('GET', '/setup/connections', [], [], [], ['step' => 'connections']));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertSame(1, preg_match_all('/<input type="password" id="connection-api-key"[^>]*>/', $html, $fields));
        self::assertStringContainsString('autocomplete="new-password"', $fields[0][0]);
        self::assertStringNotContainsString('value=', $fields[0][0]);
    }
}
