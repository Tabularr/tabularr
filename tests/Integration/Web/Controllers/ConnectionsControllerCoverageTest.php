<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Web\Controllers\ConnectionsController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Pins connection responses through fake HTTP and isolated configuration.
 */
final class ConnectionsControllerCoverageTest extends SettingsControllerFixture
{
    private const string KEY = 'wo50-private-connection-key';

    /** Seeds two saved connections to distinguish address binding and key selection. */
    private function seedConnections(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => self::KEY],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => false,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => ''],
            ];
            return $document;
        });
    }

    public function testConnectionsPageUsesTheSavedConnectionsAndEmptyLibraryList(): void
    {
        $this->seedConnections();
        $response = $this->service(ConnectionsController::class)->connections(new Request('GET', '/settings/connections'));
        $page = $this->rendered['pages/settings/connections.php'];
        $layout = $this->rendered['layout.php'];
        self::assertSame([200, 'rendered:layout.php', [], ['sonarr', 'radarr'], 'Connection Settings', 'connections', 'rendered:pages/settings/connections.php'], [
            $response->getStatusCode(), $response->getBody(), $page['libraries'], array_column($this->arrayValue($page['connections']), 'id'),
            $layout['pageTitle'], $layout['activeNav'], $layout['contentHtml'],
        ]);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: string, 4?: array<string, string>}> */
    public static function refusals(): array
    {
        return [
            'reveal without id' => ['revealConnectionKey', [], 400, 'Connection ID is required.'],
            'reveal empty key' => ['revealConnectionKey', ['id' => 'radarr'], 404, 'This connection has no stored API key.'],
            'delete without id' => ['deleteConnection', [], 400, 'Connection ID is required.'],
            'type change' => ['upsertConnection', ['id' => 'sonarr', '_prev_id' => 'sonarr', 'type' => 'plex', 'address' => 'sonarr.invalid', 'port' => 8989], 400,
                'A connection type cannot be changed after it is created. Delete this connection and add a new one.'],
            'duplicate rename' => ['upsertConnection', ['id' => 'radarr', '_prev_id' => 'sonarr', 'type' => 'sonarr', 'address' => 'sonarr.invalid', 'port' => 8989], 409,
                'This name is too close to Radarr, another connection\'s name. Choose another, such as Sonarr 4K.', ['field' => 'name']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $extra Further keys of the refusal, such as the field it marks.
     */
    #[DataProvider('refusals')]
    public function testRefusalsKeepTheConfigurationAndReturnJson(string $action, array $body, int $status, string $message, array $extra = []): void
    {
        $this->seedConnections();
        $before = file_get_contents($this->root . '/config.json');
        $controller = $this->service(ConnectionsController::class);
        $request = $this->post('/settings/connections', $body);
        $response = match ($action) {
            'revealConnectionKey' => $controller->revealConnectionKey($request),
            'deleteConnection' => $controller->deleteConnection($request),
            'upsertConnection' => $controller->upsertConnection($request),
            default => self::fail('Unknown connection refusal fixture.'),
        };
        self::assertSame([$status, ['ok' => false, 'error' => $message, ...$extra]], $this->jsonResponse($response));
        self::assertSame([$before, 0], [file_get_contents($this->root . '/config.json'), $this->http->executeCount]);
    }

    /** @return array<string, array{string}> */
    public static function failedSaves(): array
    {
        return ['upsert' => ['upsertConnection'], 'delete' => ['deleteConnection']];
    }

    #[DataProvider('failedSaves')]
    public function testFailedPersistenceReturnsTheServiceFailure(string $action): void
    {
        $this->seedConnections();
        $sync = self::createStub(LibrariesAndConnectionsSave::class);
        $sync->method('saveConnections')->willReturn(Result::databaseFailure('connection storage refused'));
        $this->replace(LibrariesAndConnectionsSave::class, $sync);
        $controller = $this->service(ConnectionsController::class);
        $request = $this->post('/settings/connections', [
            'id' => 'sonarr', '_prev_id' => 'sonarr', 'type' => 'sonarr', 'address' => 'sonarr.invalid', 'port' => 8989,
        ]);
        $response = match ($action) {
            'deleteConnection' => $controller->deleteConnection($request),
            'upsertConnection' => $controller->upsertConnection($request),
            default => self::fail('Unknown connection write fixture.'),
        };
        self::assertSame([400, ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]], $this->jsonResponse($response));
    }

    /** @return array<string, array{string, string, string}> */
    public static function webVerdicts(): array
    {
        return [
            'confirmed' => ['{"appName":"Sonarr"}', 'dir-status--ok', 'Answers as Sonarr.'],
            'mismatch' => ['{"appName":"Radarr"}', 'dir-status--error', 'Radarr'],
            'unknown' => ['{}', 'dir-status--ok', 'Links will open here.'],
        ];
    }

    #[DataProvider('webVerdicts')]
    public function testWebUrlVerdictsUseFakeHttpWithoutTheStoredKey(string $body, string $tone, string $message): void
    {
        $this->seedConnections();
        $this->http->body = $body;
        $response = $this->service(ConnectionsController::class)->validateWebUrl($this->post('/settings/connections/validate-web-url', [
            'id' => 'sonarr', 'type' => 'sonarr', 'web_url' => 'https://browser.invalid',
        ]));
        self::assertSame([200, true, true, 1, false], [
            $response->getStatusCode(), str_contains($response->getBody(), $tone), str_contains($response->getBody(), $message),
            $this->http->executeCount, str_contains(json_encode($this->http->option(CURLOPT_HTTPHEADER), JSON_THROW_ON_ERROR), self::KEY),
        ]);
    }

    public function testBlankAndInvalidWebUrlsAvoidHttp(): void
    {
        $controller = $this->service(ConnectionsController::class);
        $blank = $controller->validateWebUrl($this->post('/settings/connections/validate-web-url'));
        $invalid = $controller->validateWebUrl($this->post('/settings/connections/validate-web-url', ['web_url' => 'browser.invalid']));
        self::assertSame([200, '', 200, true, 0], [
            $blank->getStatusCode(), $blank->getBody(), $invalid->getStatusCode(),
            str_contains($invalid->getBody(), 'dir-status--error'), $this->http->executeCount,
        ]);
    }

    public function testConnectionTestUsesTheSavedKeyOnlyAtItsSavedAddress(): void
    {
        $this->seedConnections();
        $this->http->body = '{"version":"4.0"}';
        $controller = $this->service(ConnectionsController::class);
        $response = $controller->testConnection($this->post('/settings/connections/test', [
            'id' => 'sonarr', 'type' => 'sonarr', 'address' => 'sonarr.invalid', 'port' => 8989,
        ]));
        self::assertSame([200, ['ok' => true, 'message' => 'Connected to Sonarr 4.0.']], $this->jsonResponse($response));
        self::assertSame(['X-Api-Key: ' . self::KEY], $this->http->option(CURLOPT_HTTPHEADER));
        $this->http->options = [];
        $controller->testConnection($this->post('/settings/connections/test', [
            'id' => 'sonarr', 'type' => 'sonarr', 'address' => 'another.invalid', 'port' => 8989,
        ]));
        self::assertNull($this->http->option(CURLOPT_HTTPHEADER));
    }

    /** @return array<string, array{int, string|false, string, int, string}> */
    public static function connectionFailures(): array
    {
        return [
            'invalid credential' => [401, '{}', '', CURLE_OK, 'Sonarr at sonarr.invalid:8989 refused the API key.'],
            'timeout' => [0, false, 'Operation timed out', CURLE_OPERATION_TIMEDOUT, 'Sonarr did not answer at sonarr.invalid:8989; the request ran out of time.'],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function testConnectionFailuresUseFakeHttpAndExcludeTheKey(int $status, string|false $body, string $error, int $errno, string $message): void
    {
        $this->seedConnections();
        $this->http->status = $status;
        $this->http->body = $body;
        $this->http->error = $error;
        $this->http->errno = $errno;
        $response = $this->service(ConnectionsController::class)->testConnection($this->post('/settings/connections/test', [
            'id' => 'sonarr', 'type' => 'sonarr', 'address' => 'sonarr.invalid', 'port' => 8989,
        ]));
        self::assertSame([[400, ['ok' => false, 'error' => $message]], 1, false], [
            $this->jsonResponse($response), $this->http->executeCount,
            str_contains($response->getBody() . $this->logs(), self::KEY),
        ]);
    }
}
