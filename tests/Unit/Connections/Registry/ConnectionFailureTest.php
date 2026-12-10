<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Servarr\Probes\ServarrConnectionTester;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Every failed request to a connection has one sentence a person reads, which names the
 * connection, its address, and why, and the Test button and the Settings line of a connection
 * the monitor holds unavailable say that same sentence.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ConnectionFailureTest extends TestCase
{
    /** @return iterable<string, array{HttpResponse, ConnectionFailure, string}> */
    public static function failures(): iterable
    {
        yield 'nothing accepts connections' => [
            self::transport(CURLE_COULDNT_CONNECT, 'Failed to connect to 127.0.0.1 port 8989 after 0 ms: Could not connect to server'),
            ConnectionFailure::Refused,
            'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.',
        ];
        yield 'the host name is not found' => [
            self::transport(CURLE_COULDNT_RESOLVE_HOST, 'Could not resolve host: sonarr.lan'),
            ConnectionFailure::HostNotFound,
            'Sonarr did not answer at sonarr.lan:8989; the name sonarr.lan could not be found.',
        ];
        yield 'no connection in time' => [
            self::transport(CURLE_OPERATION_TIMEDOUT, 'Connection timed out after 2001 milliseconds'),
            ConnectionFailure::TimedOut,
            'Sonarr did not answer at 127.0.0.1:8989; the request ran out of time.',
        ];
        yield 'connected and silent' => [
            ['connected' => true] + self::transport(CURLE_OPERATION_TIMEDOUT, 'Operation timed out after 5001 milliseconds with 0 bytes received'),
            ConnectionFailure::Silent,
            'Sonarr did not answer at 127.0.0.1:8989 in time; it accepted the connection and sent nothing back.',
        ];
        yield 'the secure connection fails' => [
            self::transport(CURLE_SSL_PEER_CERTIFICATE, 'SSL certificate problem: self-signed certificate'),
            ConnectionFailure::SecureConnection,
            'Sonarr did not answer at 127.0.0.1:8989; the secure connection failed.',
        ];
        yield 'the API key is refused' => [
            Fixture::response('{"error":"Unauthorized"}', 401),
            ConnectionFailure::CredentialRefused,
            'Sonarr at 127.0.0.1:8989 refused the API key.',
        ];
        yield 'an error of its own' => [
            Fixture::response('{"message":"Database is locked"}', 500),
            ConnectionFailure::ServiceError,
            'Sonarr at 127.0.0.1:8989 answered with an error of its own.',
        ];
        yield 'an unreadable answer' => [
            ['ok' => false, 'errno' => CURLE_ABORTED_BY_CALLBACK, 'error' => 'The answer passed 1 MB.'] + Fixture::response('{"a":', 200),
            ConnectionFailure::Unreadable,
            'Sonarr at 127.0.0.1:8989 sent an answer Tabularr could not read.',
        ];
    }

    /** @param HttpResponse $response */
    #[DataProvider('failures')]
    public function testEachKindOfFailureHasItsOwnSentence(array $response, ConnectionFailure $kind, string $sentence): void
    {
        $address = str_contains($response['error'] ?? '', 'sonarr.lan') ? 'sonarr.lan:8989' : '127.0.0.1:8989';

        self::assertSame($kind, ConnectionFailure::fromResponse($response));
        self::assertSame($sentence, $kind->sentence('Sonarr', $address));
    }

    /**
     * The monitor stores the Test's failure as the reason Settings shows beside an unavailable
     * connection, so the Test button, that line, and a task's message say one sentence.
     *
     * @param HttpResponse $response
     */
    #[DataProvider('failures')]
    public function testTheTestButtonAndTheSettingsLineSayTheSameSentence(array $response, ConnectionFailure $kind, string $sentence): void
    {
        $address = str_contains($response['error'] ?? '', 'sonarr.lan') ? 'sonarr.lan' : '127.0.0.1';
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $tester = new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger));
        $connection = new Connection('sonarr', 'Sonarr', 'sonarr', true, $address, 8989, false, '', 'key', '');

        $test = $tester->test('sonarr', $connection->toArray(), []);

        self::assertSame($sentence, $test->getMessage());
        self::assertSame($kind, ConnectionFailure::of($test));
        self::assertSame($kind->sentence('Sonarr', ConnectionFailure::addressOf($connection)), $test->getMessage());
    }

    public function testASuccessIsNoFailure(): void
    {
        self::assertNull(ConnectionFailure::fromResponse(Fixture::response('{}')));
    }

    public function testTheKindIsReadFromAResultTheFailureWasTranslatedFrom(): void
    {
        $cause = Result::commandFailure('GET failed.')->withFailureReason(ConnectionFailure::Refused);
        $outer = Result::commandFailure('Could not read the tag catalog from Sonarr.', LogLevel::Warning)->withCause($cause);

        self::assertSame(ConnectionFailure::Refused, ConnectionFailure::of($outer));
        self::assertNull(ConnectionFailure::of(Result::commandFailure('No reason.')));
    }

    public function testTheAddressIsTheHostAndThePortTheUrlNames(): void
    {
        self::assertSame(
            ['127.0.0.1:8989', 'api.themoviedb.org', 'not a url'],
            [
                ConnectionFailure::address('http://127.0.0.1:8989/sonarr/api/v3/tag/detail'),
                ConnectionFailure::address('https://api.themoviedb.org/3'),
                ConnectionFailure::address('not a url'),
            ],
        );
    }

    /**
     * A URL with no host is given back as the address, and the sentence and the log line carry
     * it, so a key in its query is taken out first.
     */
    public function testAnAddressWithNoHostCarriesNoKey(): void
    {
        $line = ConnectionFailure::lineFor(['status' => 0, 'error' => 'Could not resolve host'], 'Sonarr', 'GET', '/api/v3/system/status?apikey=secret490', []);

        self::assertStringNotContainsString('secret490', ConnectionFailure::address('/api/v3/system/status?apikey=secret490'));
        self::assertStringNotContainsString('secret490', $line);
    }

    public function testSeveralConnectionsThatFailedOneWayShareOneReason(): void
    {
        self::assertSame(
            [
                'Nothing is accepting connections at 127.0.0.1:8989, 127.0.0.1:7878, or 127.0.0.1:8686.',
                'The names sonarr.lan and radarr.lan could not be found.',
                'The API key was refused at 127.0.0.1:8989 and 127.0.0.1:7878.',
            ],
            [
                ConnectionFailure::Refused->reasonAt(['127.0.0.1:8989', '127.0.0.1:7878', '127.0.0.1:8686']),
                ConnectionFailure::HostNotFound->reasonAt(['sonarr.lan:8989', 'radarr.lan:7878']),
                ConnectionFailure::CredentialRefused->reasonAt(['127.0.0.1:8989', '127.0.0.1:7878']),
            ],
        );
    }

    /** @return HttpResponse */
    private static function transport(int $errno, string $error): array
    {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $error, 'errno' => $errno, 'content_type' => ''];
    }
}
