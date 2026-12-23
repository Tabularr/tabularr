<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\RootFolderRequest;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/** The shared helpers build URLs from form fields, word test failures, read root folders one service or several at a time, and give identity verdicts. */
final class ConnectionHttpTest extends TestCase
{
    public function testTheBaseUrlComesFromTheFormFields(): void
    {
        self::assertSame(
            ['https://host:8989/sonarr', 'http://host', ''],
            [
                ConnectionHttp::baseUrl(['address' => ' host ', 'ssl' => true, 'port' => 8989, 'base_url' => '/sonarr/']),
                ConnectionHttp::baseUrl(['address' => 'host', 'port' => 0]),
                ConnectionHttp::baseUrl(['address' => ' ']),
            ],
        );
    }

    /** A URL Base is part of a web address, so a backslash typed in one is a slash on every system, before it is saved too. */
    public function testABackslashInTheUrlBaseIsASlash(): void
    {
        self::assertSame('http://host:8989/sonarr', ConnectionHttp::baseUrl(['address' => 'host', 'port' => 8989, 'base_url' => '\\sonarr']));
        self::assertSame(
            ConnectionTarget::of(['type' => 'sonarr', 'address' => 'host', 'port' => 8989, 'base_url' => '/sonarr']),
            ConnectionTarget::of(['type' => 'sonarr', 'address' => 'host', 'port' => 8989, 'base_url' => '\\sonarr']),
        );
    }

    public function testAFixedBaseUrlTypeIgnoresTheAddressFields(): void
    {
        self::assertSame(
            'https://api.themoviedb.org/3',
            ConnectionHttp::baseUrl(['type' => ' TheMovieDB ', 'address' => 'host', 'port' => 8989, 'base_url' => '/x']),
        );
    }

    /** @return iterable<string, array{int, ?string, bool, ?string}> */
    public static function responses(): iterable
    {
        yield 'success' => [200, null, true, null];
        yield 'a redirect' => [302, null, true, 'Fake answered HTTP 302, a redirect, so this address does not reach its API. Check the address, the port, and the URL base.'];
        yield 'the last redirect status' => [399, null, true, 'Fake answered HTTP 399, a redirect, so this address does not reach its API. Check the address, the port, and the URL base.'];
        yield 'no key' => [401, 'Unauthorized', false, 'Fake needs a key (HTTP 401).'];
        yield 'refused key' => [403, 'Forbidden', true, 'Fake at fake.invalid:8989 refused the API key.'];
        yield 'throttled' => [429, 'HTTP 429', true, 'Fake is throttling requests and answered HTTP 429 Too Many Requests. Test again in a few minutes.'];
        yield 'server error' => [500, null, true, 'Fake at fake.invalid:8989 answered with an error of its own.'];
        yield 'proxy error' => [502, null, true, 'Fake at fake.invalid:8989 answered with an error of its own.'];
        yield 'wrong address' => [404, null, true, 'Fake at fake.invalid:8989 answered with an error of its own. Check the address, the port, and the URL base.'];
        yield 'refused connection' => [0, 'Failed to connect to fake.invalid port 8989 after 0 ms: Could not connect to server', true, 'Fake did not answer at fake.invalid:8989; nothing is accepting connections there.'];
    }

    #[DataProvider('responses')]
    public function testATestFailureNamesTheCredentialOrTheReach(int $status, ?string $error, bool $sentKey, ?string $message): void
    {
        $response = Fixture::response('{}', $status, $error);
        $failure = ConnectionHttp::testFailure($response, 'Fake', 'http://fake.invalid:8989/api/v3/system/status', $sentKey, '%s needs a key (HTTP %d).');

        self::assertSame($message, $failure?->getMessage());
        self::assertSame($message === null ? null : 'ConnectionTester', $failure?->getCategory());
    }

    /**
     * A Test that runs out of time says whether the service accepted the connection, rather than
     * repeating the transfer library's own words.
     */
    public function testATimedOutTestSaysWhetherTheServiceAcceptedTheConnection(): void
    {
        $silent = ['errno' => CURLE_OPERATION_TIMEDOUT, 'connected' => true, 'duration_ms' => 20001,
            'error' => 'Operation timed out after 20001 milliseconds with 0 bytes received'] + Fixture::response('', 0, 'timed out');
        $closed = ['errno' => CURLE_OPERATION_TIMEDOUT, 'connected' => false, 'duration_ms' => 10003,
            'error' => 'Connection timed out after 10003 milliseconds'] + Fixture::response('', 0, 'timed out');

        self::assertSame(
            [
                'Fake did not answer at fake.invalid in time; it accepted the connection and sent nothing back.',
                'Fake did not answer at fake.invalid; the request ran out of time.',
            ],
            [
                ConnectionHttp::testFailure($silent, 'Fake', 'https://fake.invalid/status', true, '%s needs a key (HTTP %d).')?->getMessage(),
                ConnectionHttp::testFailure($closed, 'Fake', 'https://fake.invalid/status', true, '%s needs a key (HTTP %d).')?->getMessage(),
            ],
        );
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function versions(): iterable
    {
        yield 'Servarr' => ['4.0.15.2941', '4.0.15.2941'];
        yield 'Plex' => ['1.41.3.9314-a0bfb8370', '1.41.3.9314-a0bfb8370'];
        yield 'padded' => [' 10.10.7 ', '10.10.7'];
        yield 'Unmanic' => ['0.4.1~1c324b8', '0.4.1~1c324b8'];
        yield 'a word' => ['F71-ECHO-meta', ''];
        yield 'a sentence' => ['4 is the version, ask me', ''];
        yield 'too long' => [str_repeat('1', 41), ''];
        yield 'a list' => [['4.0'], ''];
    }

    #[DataProvider('versions')]
    public function testOnlyAVersionsCharactersReachTheTestButton(mixed $value, string $shown): void
    {
        self::assertSame($shown, ConnectionHttp::reportedVersion($value));
    }

    public function testAServerNameIsShortPrintableText(): void
    {
        self::assertSame('Living Room', ConnectionHttp::reportedName(' Living Room '));
        self::assertSame('', ConnectionHttp::reportedName(str_repeat('a', 65)));
        self::assertSame('', ConnectionHttp::reportedName("line\nbreak"));
        self::assertSame('', ConnectionHttp::reportedName(''));
    }

    public function testATransportExceptionIsTheTestButtonsFailure(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), new RuntimeException('Connection refused'));
        $http = new ConnectionHttp($fixture->http, $fixture->logger);

        self::assertSame(
            ['Request to http://fake.invalid/status failed: Connection refused', 'Request to http://fake.invalid/queue failed: Connection refused'],
            [$http->testGet('http://fake.invalid/status', [], [])->getMessage(), $http->testPost('http://fake.invalid/queue', [], [], [])->getMessage()],
        );
    }

    public function testRootsForUsesTheInteractiveTimeoutsAndWordsEachFailure(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[" /a ","/a"]'), Fixture::response('{}', 401), Fixture::response('null')]);
        $http = new ConnectionHttp($fixture->http, $fixture->logger);
        $request = new RootFolderRequest('http://fake.invalid/a', ['X-Key: k'], 'Fake');

        $found = $http->rootsFor(self::listReader(), $request);
        $refused = $http->rootsFor(self::listReader(), $request);
        $unreadable = $http->rootsFor(self::listReader(), $request);

        self::assertSame(
            [['/a'], 'Fake rejected the API key.', 'Fake returned an unreadable response.', [null, 'warning'],
                ['get', 'http://fake.invalid/a', ['X-Key: k'], [
                    'connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS,
                    'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
                    'log_failure' => false,
                ]]],
            [$found->getValue(), $refused->getMessage(), $unreadable->getMessage(),
                [$refused->getCategory(), $refused->getLogLevel()->value], $fixture->requests[0]],
        );
    }

    public function testRootFoldersAreTrimmedAndDeduplicatedInOrder(): void
    {
        $roots = ConnectionHttp::rootFolders([' /b ', '', '/a', '/b'], 'Read.');

        self::assertSame([true, ['/b', '/a'], 'ConnectionRootFolderProbe'], [$roots->isSuccess(), $roots->getValue(), $roots->getCategory()]);
    }

    /** Every request goes out in one call with the caller's connect timeout, and each answer is read in its own place. */
    public function testRootsForEachSendsEveryRequestAtOnceAndAnswersInOrder(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())->method('getEach')->with(
            [['url' => 'http://a.invalid/r', 'headers' => ['X-Key: a']], ['url' => 'http://b.invalid/r', 'headers' => []], ['url' => 'http://c.invalid/r', 'headers' => []], ['url' => 'http://d.invalid/r', 'headers' => []]],
            ['connect_timeout' => 2, 'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS, 'log_failure' => false],
        )->willReturn([Fixture::response('["/a"]'), Fixture::response('', 0, 'Operation timed out'), Fixture::response('{}', 403), Fixture::response('{}', 404)]);
        $client->expects(self::never())->method('get');
        $reader = self::listReader();

        $answers = (new ConnectionHttp($client, new SpyLogger()))->rootsForEach([
            [$reader, new RootFolderRequest('http://a.invalid/r', ['X-Key: a'], 'A')],
            [$reader, new RootFolderRequest('http://b.invalid/r', [], 'B')],
            [$reader, new RootFolderRequest('http://c.invalid/r', [], 'C')],
            [$reader, new RootFolderRequest('http://d.invalid/r', [], 'D')],
        ], 2);

        self::assertSame(
            [[true, ['/a']], [false, 'B could not be reached.'], [false, 'C rejected the API key.'], [false, 'D answered HTTP 404. Check the address, the port, and the URL base.']],
            array_map(static fn(Result $answer): array => [$answer->isSuccess(), $answer->isSuccess() ? $answer->getValue() : $answer->getMessage()], $answers),
        );
    }

    /** The libraries of each answer are read from the same requests, and a library left with no folder is dropped. */
    public function testLibrariesForEachReadsEachAnswerAsLibraries(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())->method('getEach')->with(
            [['url' => 'http://a.invalid/r', 'headers' => []], ['url' => 'http://b.invalid/r', 'headers' => []]],
            ['connect_timeout' => 3, 'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS, 'log_failure' => false],
        )->willReturn([Fixture::response('[" /tv ","/tv",""]'), Fixture::response('{}', 401)]);
        $reader = self::listReader();

        $answers = (new ConnectionHttp($client, new SpyLogger()))->librariesForEach([
            [$reader, new RootFolderRequest('http://a.invalid/r', [], 'A')],
            [$reader, new RootFolderRequest('http://b.invalid/r', [], 'B')],
        ], 3);

        $libraries = $answers[0]->getValue();
        self::assertSame(
            [1, 'Shows', MediaKind::Series, ['/tv'], 'B rejected the API key.'],
            [count($libraries), $libraries[0]->name, $libraries[0]->kind, $libraries[0]->folders, $answers[1]->getMessage()],
        );
    }

    public function testRootsForEachTurnsATransportExceptionIntoAnUnreachableAnswerForEach(): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('getEach')->willThrowException(new RuntimeException('Transport unavailable at https://user:' . Fixture::SECRET . '@a.invalid/r'));
        $logger = new SpyLogger();

        $answers = (new ConnectionHttp($client, $logger))->rootsForEach([
            [self::listReader(), new RootFolderRequest('https://user:' . Fixture::SECRET . '@a.invalid/r', [], 'A')],
            [self::listReader(), new RootFolderRequest('http://b.invalid/r', [], 'B')],
        ], 2);

        self::assertSame(
            ['A could not be reached.', 'B could not be reached.', 'ConnectionRootFolderProbe'],
            [$answers[0]->getMessage(), $answers[1]->getMessage(), $logger->entries[0]['category'] ?? null],
        );
        self::assertStringNotContainsString(Fixture::SECRET, (string) json_encode($logger->entries));
    }

    public function testNoAnswerIsNullAndIsLoggedRedactedUnderTheCallersCategory(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), new RuntimeException('Transport unavailable'));
        $answer = (new ConnectionHttp($fixture->http, $fixture->logger))->interactiveGet('https://user:' . Fixture::SECRET . '@fake.invalid', [], 'FakeCategory');

        self::assertSame(
            [null, ['https://user:[redacted]@fake.invalid failed: Transport unavailable'], 'FakeCategory'],
            [$answer, $fixture->diagnostics(), $fixture->logger->entries[0]['category'] ?? null],
        );
    }

    /** A reader whose answer is a JSON list of folder strings. */
    private static function listReader(): ConnectionRootFolders
    {
        return new class implements ConnectionRootFolders {
            public function types(): array
            {
                return ['fake'];
            }

            public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): RootFolderRequest
            {
                return new RootFolderRequest($baseUrl, [], 'Fake');
            }

            public function read(array $decoded): Result
            {
                return ConnectionHttp::rootFolders(array_values(array_map(Cast::toString(...), $decoded)), 'Read.');
            }

            public function libraries(array $decoded): Result
            {
                $folders = array_values(array_map(Cast::toString(...), $decoded));

                return ConnectionHttp::heldLibraries([new HeldLibrary(' Shows ', MediaKind::Series, $folders), new HeldLibrary('Empty', null, [' '])], 'Read.');
            }
        };
    }

    public function testTheIdentityVerdictsCarryTheirSentences(): void
    {
        self::assertSame(
            [WebUrlIdentityVerdict::Unknown, WebUrlIdentityVerdict::Confirmed, WebUrlIdentityVerdict::Mismatch, true, false, ['a' => 1], []],
            [
                ConnectionHttp::unreachableWebUrl()['verdict'],
                ConnectionHttp::authRefusedWebUrl()['verdict'],
                ConnectionHttp::mismatch('Radarr', 'Sonarr')['verdict'],
                ConnectionHttp::isAuthRefusal(403),
                ConnectionHttp::isAuthRefusal(404),
                ConnectionHttp::decode('{"a":1}'),
                ConnectionHttp::decode('<html>'),
            ],
        );
    }

    public function testMalformedIdentityJsonHasNoFields(): void
    {
        self::assertSame([], ConnectionHttp::decode('{broken'));
    }

}
