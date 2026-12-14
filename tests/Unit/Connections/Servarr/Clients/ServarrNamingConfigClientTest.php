<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use App\Core\Net\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Logging\SpyLogger;

/** Pins naming responses and redacted HTTP failures through the real client. */
final class ServarrNamingConfigClientTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<string, mixed>, list<string>}> */
    public static function namingBodies(): iterable
    {
        yield 'sonarr formats' => ['sonarr', 'v3', [
            'standardEpisodeFormat' => 'standard', 'dailyEpisodeFormat' => 'daily',
            'animeEpisodeFormat' => 'anime', 'standardMovieFormat' => 'movie',
        ], ['standard', 'daily', 'anime', 'movie']];
        yield 'radarr missing fields' => ['radarr', 'v3', ['standardMovieFormat' => 'movie'], ['', '', '', 'movie']];
        yield 'lidarr api version' => ['lidarr', 'v1', [], ['', '', '', '']];
        yield 'scalar coercion' => ['sonarr', 'v3', [
            'standardEpisodeFormat' => 12, 'dailyEpisodeFormat' => true,
            'animeEpisodeFormat' => null, 'standardMovieFormat' => [],
        ], ['12', '1', '', '']];
    }

    /**
     * @param array<string, mixed> $body
     * @param array{string, string, string, string} $formats
     */
    #[DataProvider('namingBodies')]
    public function testFormatsKeepTheConnectionIdentity(string $type, string $apiVersion, array $body, array $formats): void
    {
        $calls = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url, array $headers) use (&$calls, $body): array {
            $calls[] = [$url, $headers];
            return ['ok' => true, 'status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR), 'error' => null, 'content_type' => 'application/json'];
        });
        $client = new ServarrNamingConfigClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $result = $client->fetch($this->context($type));
        $value = $result->isSuccess() ? $result->getValue() : null;
        self::assertEquals([
            true,
            new ServarrNamingConfig($type, 'Naming connection', ...$formats),
            [['https://user:password@host.test/api/' . $apiVersion . '/config/naming', ['X-Api-Key: naming-secret']]],
        ], [$result->isSuccess(), $value, $calls]);
    }

    /** The folder formats come with the file formats, and a folder format the answer lacks is left out. */
    public function testTheFolderFormatsComeWithTheFileFormats(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => json_encode([
            'standardEpisodeFormat' => 'standard', 'seriesFolderFormat' => '{Series TitleYear} {tvdb-{TvdbId}}', 'seasonFolderFormat' => 'Season {season:00}',
        ], JSON_THROW_ON_ERROR), 'error' => null, 'content_type' => 'application/json']);

        $naming = (new ServarrNamingConfigClient(new SpyLogger(), $http, new ServarrFetchFailureTracker()))->fetch($this->context('sonarr'))->getValue();

        self::assertInstanceOf(ServarrNamingConfig::class, $naming);
        self::assertSame([
            'standardEpisodeFormat' => 'standard',
            'dailyEpisodeFormat'    => '',
            'animeEpisodeFormat'    => '',
            'seriesFolderFormat'    => '{Series TitleYear} {tvdb-{TvdbId}}',
            'seasonFolderFormat'    => 'Season {season:00}',
        ], $naming->formats());
    }

    /** @return iterable<string, array{int, ?string}> */
    public static function failedResponses(): iterable
    {
        foreach ([401, 403, 404, 429, 500, 503] as $status) {
            yield 'HTTP ' . $status => [$status, null];
        }
        yield 'timeout' => [0, 'Timeout at https://user:password@host.test with X-Api-Key: naming-secret'];
    }

    /** HTTP failures redact the URL and transport details before reporting a reason. */
    #[DataProvider('failedResponses')]
    public function testHttpFailuresRedactCredentials(int $status, ?string $error): void
    {
        $logger = new SpyLogger();
        $tracker = new ServarrFetchFailureTracker();
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => $status, 'body' => '', 'error' => $error, 'content_type' => '']);
        $result = (new ServarrNamingConfigClient($logger, $http, $tracker))->fetch($this->context('sonarr'));
        $url = 'https://user:password@host.test/api/v3/config/naming';
        $why = match (true) {
            $status === 0 => 'Naming connection did not answer at host.test.',
            $status === 401, $status === 403 => 'Naming connection at host.test refused the API key.',
            default => 'Naming connection at host.test answered with an error of its own.',
        };
        self::assertSame([
            false, ResultSubtype::CommandFailure, 'ServarrNamingConfigClient',
            'Could not read naming config from Naming connection (' . UrlRedactor::redact($url) . ').',
            LogLevel::Debug,
            [$why . ' GET ' . UrlRedactor::redact($url) . ': ' . ($error === null ? 'HTTP ' . $status : 'Timeout at https://user:[redacted]@host.test with X-Api-Key: [redacted]')],
            1,
        ], [$result->isSuccess(), $result->getSubtype(), $result->getCategory(), $result->getMessage(), $result->getLogLevel(), $logger->messagesAt(LogLevel::Error), $tracker->count()]);
    }

    /** @return iterable<string, array{array<string, mixed>, ConnectionFailure}> */
    public static function failureKinds(): iterable
    {
        yield 'nothing accepts connections' => [['status' => 0, 'error' => 'Failed to connect to host.test port 443 after 0 ms: Could not connect to server', 'errno' => CURLE_COULDNT_CONNECT], ConnectionFailure::Refused];
        yield 'a refused key' => [['status' => 401, 'error' => null, 'errno' => 0], ConnectionFailure::CredentialRefused];
        yield 'an error of its own' => [['status' => 500, 'error' => null, 'errno' => 0], ConnectionFailure::ServiceError];
        yield 'an unreadable answer' => [['ok' => true, 'status' => 200, 'body' => '{"broken":', 'error' => null, 'errno' => 0], ConnectionFailure::Unreadable];
    }

    /**
     * A failed read carries why it failed, so a task says which connection did not answer and why.
     *
     * @param array<string, mixed> $response
     */
    #[DataProvider('failureKinds')]
    public function testAFailedReadCarriesItsKind(array $response, ConnectionFailure $kind): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn($response + ['ok' => false, 'body' => '', 'content_type' => '']);
        $result = (new ServarrNamingConfigClient(new SpyLogger(), $http, new ServarrFetchFailureTracker()))->fetch($this->context('sonarr'));

        self::assertSame($kind, ConnectionFailure::of($result));
    }

    /** @return iterable<string, array{string, ResultSubtype, string}> */
    public static function invalidBodies(): iterable
    {
        yield 'malformed' => ['{"broken":', ResultSubtype::InvalidJsonFailure, JsonErrorText::of('{"broken":')];
        foreach (['null', 'true', '12', '"text"'] as $body) {
            yield $body => [$body, ResultSubtype::CommandFailure, 'the answer was not a JSON object'];
        }
    }

    /**
     * Invalid JSON and scalar bodies return distinct failure subtypes, and each logs the one line
     * that says the answer could not be read and why.
     */
    #[DataProvider('invalidBodies')]
    public function testInvalidBodiesReturnTypedFailures(string $body, ResultSubtype $subtype, string $why): void
    {
        $logger = new SpyLogger();
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => $body, 'error' => null, 'content_type' => 'application/json']);
        $result = (new ServarrNamingConfigClient($logger, $http, new ServarrFetchFailureTracker()))->fetch($this->context('sonarr'));
        self::assertSame([false, $subtype, 'ServarrNamingConfigClient', ['Naming connection at host.test sent an answer Tabularr could not read. GET https://user:[redacted]@host.test/api/v3/config/naming: ' . $why]], [
            $result->isSuccess(), $result->getSubtype(), $result->getCategory(), $logger->messagesAt(LogLevel::Error),
        ]);
    }

    private function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            self::fail('The fixture requires a supported Servarr type.');
        }
        return new ServarrContext($meta, '/media', 'https://user:password@host.test', 'naming-secret', connectionName: 'Naming connection');
    }
}
