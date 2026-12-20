<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Auth\ApiCallSubject;
use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Auth\AuthAttemptKind;
use App\Auth\LoginAttemptRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Web\Api\ApiAuthGuard;
use App\Web\Http\Request;
use App\Web\Security\ApiTokenFingerprint;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoginRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ApiAuthGuard. Bearer extraction, 401 vs 403 vs 429 mapping, scope
 * enforcement and the failed-token throttle, with a stubbed ApiTokenService.
 *
 * The rate limiter is real, over a real in-memory `login_attempts` table. A stubbed one
 * would assert that the guard calls something and nothing about the rail it is calling
 * about, and the rail is the work order.
 */
final class ApiAuthGuardTest extends TestCase
{
    private const string CLIENT_IP = '203.0.113.9';

    /** @var ApiTokenService&Stub */
    private ApiTokenService $tokenService;
    private ApiAuthGuard $guard;
    private SqliteConnection $db;
    private LoginAttemptRepository $attempts;
    private string $keyPath = '';
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        // The address the throttle counts. AuthPolicyFactory is final and reads the
        // server parameters, as it does in AuthControllerTest, so the address is set here
        // rather than handed to a double.
        $_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $resultHandler = new ResultHandler($logger);
        $this->tokenService = self::createStub(ApiTokenService::class);

        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE login_attempts (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                ip           TEXT    NOT NULL,
                username     TEXT    NOT NULL DEFAULT '',
                succeeded    INTEGER NOT NULL DEFAULT 0,
                kind         TEXT    NOT NULL DEFAULT 'login',
                attempted_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->attempts = new LoginAttemptRepository($mainDatabase, $logger, new SqliteRunnerFactory());

        $this->keyPath = sys_get_temp_dir() . '/api-token-fingerprint-' . bin2hex(random_bytes(6)) . '.key';
        $this->guard = new ApiAuthGuard(
            $this->tokenService,
            $resultHandler,
            new LoginRateLimiter($this->attempts, $resultHandler, $logger),
            new AuthPolicyFactory(self::createStub(Config::class)),
            new ApiTokenFingerprint($this->keyPath),
            $logger,
        );
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        $this->db->close();
        if (is_file($this->keyPath)) {
            unlink($this->keyPath);
        }
    }

    /** @param array<string, mixed> $headers */
    private function request(array $headers): Request
    {
        return new Request('POST', '/api/v1/tasks', [], $headers, []);
    }

    private function token(string ...$scopes): ApiToken
    {
        return new ApiToken(1, 'Sonarr', 'tbr_abc_full', array_values($scopes), null, null, '', '');
    }

    public function testMissingAuthorizationHeaderIsUnauthenticated(): void
    {
        $result = $this->guard->authenticate($this->request([]), 'tasks:run');
        $this->assertFalse($result->ok());
        $this->assertSame(401, $result->status);
    }

    #[DataProvider('refusalRequests')]
    public function testRefusalsNameTheReasonWithoutCredentials(string $path, bool $presented, string $reason): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));
        $request = new Request('GET', $path, [], $presented ? ['Authorization' => 'Basic ' . base64_encode('token:tbr_rejected_secret')] : []);
        $auth = $this->guard->authenticate($request, 'triggers:fire', allowBasicToken: true);

        $response = $this->guard->denyResponse($request, $auth);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['API token refused from ' . self::CLIENT_IP . ': 401 unauthorized for GET ' . $path . ': ' . $reason], $this->warnings);
        self::assertStringNotContainsString('rejected_secret', implode('\n', $this->warnings));
        self::assertStringNotContainsString(base64_encode('token:tbr_rejected_secret'), implode('\n', $this->warnings));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function refusalRequests(): iterable
    {
        yield 'Bazarr test without credentials' => ['/hooks/stats', false, "no API token was sent. Save Bazarr's webhook settings before pressing Test."];
        yield 'Bazarr test with invalid Basic credentials' => ['/hooks/stats', true, 'the API token is invalid, revoked, or expired.'];
        yield 'another route without credentials' => ['/api/v1/tasks', false, 'no API token was sent.'];
        yield 'another route with invalid credentials' => ['/api/v1/tasks', true, 'the API token is invalid, revoked, or expired.'];
    }

    public function testMalformedAuthorizationHeaderIsUnauthenticated(): void
    {
        $result = $this->guard->authenticate($this->request(['Authorization' => 'Basic dXNlcjpwYXNz']), 'tasks:run');
        $this->assertFalse($result->ok());
        $this->assertSame(401, $result->status);
    }

    public function testInvalidTokenIsUnauthenticated(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));

        $result = $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');
        $this->assertFalse($result->ok());
        $this->assertSame(401, $result->status);
    }

    public function testValidTokenWithScopeSucceeds(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:run', 'tasks:read')));

        $result = $this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run');
        $this->assertTrue($result->ok());
        $this->assertSame(200, $result->status);
        $this->assertNotNull($result->token);
        $this->assertSame('Sonarr', $result->token->label);
    }

    public function testValidTokenMissingScopeIsForbidden(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:read')));

        $result = $this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run');
        $this->assertFalse($result->ok());
        $this->assertSame(403, $result->status);
    }

    public function testBearerSchemeIsCaseInsensitive(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:read')));

        $result = $this->guard->authenticate($this->request(['Authorization' => 'bearer good']), 'tasks:read');
        $this->assertTrue($result->ok());
    }
    /**
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $query
     */
    private function requestWith(array $headers, array $query): Request
    {
        return new Request('POST', '/api/v1/tasks', $query, $headers, []);
    }

    /**
     * A token in the query string is never read or checked, on the hooks or anywhere else.
     *
     * A sender stores that URL and every proxy log and browser history it passes through
     * keeps it. The answer and the log line say to send the token as a header instead.
     */
    public function testAQueryTokenIsNeverRead(): void
    {
        $verified = 0;
        $this->tokenService->method('verify')->willReturnCallback(function () use (&$verified): Result {
            $verified++;

            return Result::successWithObject($this->token('triggers:fire'));
        });
        $request = new Request('POST', '/hooks/triggers/12', ['token' => 'tbr_query_secret'], [], []);

        $hook = $this->guard->authenticate($request, 'triggers:fire', allowBasicToken: true);
        $api = $this->guard->authenticate($this->requestWith([], ['token' => 'tbr_query_secret']), 'triggers:fire');
        $this->guard->logRefusal($request, $hook);

        self::assertSame([401, 401], [$hook->status, $api->status]);
        self::assertSame([ApiAuthGuard::QUERY_TOKEN, ApiAuthGuard::QUERY_TOKEN], [$hook->error, $api->error]);
        self::assertSame(0, $verified, 'a query token reached the token service.');
        self::assertSame(['API token refused from ' . self::CLIENT_IP . ': 401 unauthorized for POST /hooks/triggers/12: ' . ApiAuthGuard::QUERY_TOKEN_ADVICE], $this->warnings);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function routesWithTextOfTheCaller(): iterable
    {
        yield 'a trigger by its id' => ['/hooks/triggers/12', ['id' => '12'], '/hooks/triggers/12'];
        yield 'a trigger by its id and a name' => ['/hooks/triggers/12/any-text', ['id' => '12', 'name' => 'any-text'], '/hooks/triggers/12/{name}'];
        yield 'an id that is text' => ['/hooks/triggers/any-text', ['id' => 'any-text'], '/hooks/triggers/{id}'];
        yield 'a key in the middle' => ['/api/v1/tasks/any-text/options', ['key' => 'any-text'], '/api/v1/tasks/{key}/options'];
        yield 'a name like a fixed part' => ['/hooks/triggers/12/triggers', ['id' => '12', 'name' => 'triggers'], '/hooks/triggers/12/{name}'];
        yield 'a trailing slash' => ['/hooks/triggers/12/any-text/', ['id' => '12', 'name' => 'any-text'], '/hooks/triggers/12/{name}'];
        yield 'no part of its own' => ['/hooks/stats', [], '/hooks/stats'];
    }

    /**
     * The line names the route and no text its caller chose, so a caller with no token writes
     * one line for a route however many paths it makes up.
     *
     * @param array<string, mixed> $routeParams
     */
    #[DataProvider('routesWithTextOfTheCaller')]
    public function testTheRefusalLineNamesTheRoute(string $path, array $routeParams, string $named): void
    {
        $request = (new Request('POST', $path, [], [], []))->withRouteParams($routeParams);

        $this->guard->logRefusal($request, $this->guard->authenticate($request, 'triggers:fire', allowBasicToken: true));

        self::assertCount(1, $this->warnings);
        self::assertStringStartsWith('API token refused from ' . self::CLIENT_IP . ': 401 unauthorized for POST ' . $named . ': ', $this->warnings[0]);
    }

    /** A query token spends none of the address's allowance, because nothing was checked. */
    public function testAQueryTokenDoesNotFillTheBucket(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:run')));

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD + 5; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->requestWith([], ['token' => 'tbr_guess_' . $i]), 'tasks:run')->status);
        }

        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok());
    }

    public function testBasicTokenIsIgnoredUnlessTheEndpointOptsIn(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:run')));
        $header = 'Basic ' . base64_encode('token:good');

        self::assertFalse($this->guard->authenticate(
            $this->request(['Authorization' => $header]),
            'tasks:run',
        )->ok());
        self::assertTrue($this->guard->authenticate(
            $this->request(['Authorization' => $header]),
            'tasks:run',
            allowBasicToken: true,
        )->ok());
    }

    public function testBasicTokenRequiresTheIntegrationUsernameAndPassesOnlyThePassword(): void
    {
        $seen = [];
        $this->tokenService->method('verify')->willReturnCallback(
            function (string $presented) use (&$seen): Result {
                $seen[] = $presented;

                return Result::successWithObject($this->token('tasks:run'));
            },
        );

        $wrongUser = $this->guard->authenticate(
            $this->request(['Authorization' => 'Basic ' . base64_encode('bazarr:secret')]),
            'tasks:run',
            allowBasicToken: true,
        );
        $accepted = $this->guard->authenticate(
            $this->request(['Authorization' => 'Basic ' . base64_encode('token:secret')]),
            'tasks:run',
            allowBasicToken: true,
        );

        self::assertFalse($wrongUser->ok());
        self::assertTrue($accepted->ok());
        self::assertSame(['secret'], $seen);
    }

    public function testMalformedBasicTokenIsUnauthenticated(): void
    {
        $lookups = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function () use (&$lookups): Result {
                $lookups++;
                return Result::invalidArgumentFailure('unexpected lookup');
            },
        );

        foreach (['Basic !!!', 'Basic ' . base64_encode('token-without-password')] as $header) {
            self::assertFalse($this->guard->authenticate(
                $this->request(['Authorization' => $header]),
                'tasks:run',
                allowBasicToken: true,
            )->ok());
        }
        self::assertSame(0, $lookups);
    }

    /**
     * THE STRING HANDED TO THE TOKEN SERVICE IS THE CREDENTIAL AND NOTHING ELSE.
     *
     * Every test above stubs `verify()` to succeed whatever it is given, so the guard
     * could hand it the whole `Authorization` header, the scheme word, or the query
     * parameter it was told not to read, and all of them would pass. Asserting the
     * argument is what makes the extraction testable at all. And it holds the header
     * against a query token that must lose, an anchored scheme, and the padding a proxy
     * leaves behind.
     *
     * Kills `ApiAuthGuard.php:82:DecrementInteger`, `:73:UnwrapTrim`,
     * `:78:PregMatchRemoveCaret`, `:78:PregMatchRemoveDollar` and `:47:Identical`.
     */
    public function testOnlyTheCredentialItselfReachesTheTokenService(): void
    {
        $seen = [];
        $this->tokenService->method('verify')->willReturnCallback(
            function (string $presented) use (&$seen): Result {
                $seen[] = $presented;

                return $presented === 'tbr_the_credential'
                    ? Result::successWithObject($this->token('tasks:read'))
                    : Result::invalidArgumentFailure('bad');
            },
        );

        // Padding a proxy left on the header.
        self::assertTrue(
            $this->guard->authenticate($this->request(['Authorization' => "  Bearer tbr_the_credential  "]), 'tasks:read')->ok(),
            'a padded header',
        );

        // A header token is read, and a query token beside it is ignored.
        self::assertTrue(
            $this->guard->authenticate(
                $this->requestWith(['Authorization' => 'Bearer tbr_the_credential'], ['token' => 'tbr_something_else']),
                'tasks:read',
            )->ok(),
            'the header wins',
        );

        self::assertSame(['tbr_the_credential', 'tbr_the_credential'], $seen);
    }

    /**
     * The eleventh bad token from one address is refused before the lookup.
     *
     * Ten is the rail, so the tenth still reaches the service and is answered 401, and the
     * eleventh is answered 429 with `Retry-After` and never reaches the service at all.
     * Both halves matter: a throttle that engaged one request early would refuse a caller
     * inside its allowance, and one that still did the lookup would be a rail on the answer
     * rather than on the work.
     */
    public function testTheEleventhBadTokenIsThrottled(): void
    {
        $lookups = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function () use (&$lookups): Result {
                $lookups++;

                return Result::invalidArgumentFailure('bad');
            },
        );

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            $result = $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');
            self::assertSame(401, $result->status, 'attempt ' . $i);
        }
        self::assertSame(SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD, $lookups);

        $throttled = $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');

        self::assertSame(429, $throttled->status);
        self::assertSame('too_many_requests', $throttled->errorCode);
        self::assertSame(SettingsRegistry::API_TOKEN_LOCKOUT_SECONDS, $throttled->retryAfterSeconds);
        self::assertSame(
            SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD,
            $lookups,
            'a throttled request must not reach the token service',
        );
    }

    /**
     * A token refused ten times is refused before the lookup, from any address, while a good
     * token and another wrong token from the same address are still looked up, so a stale
     * token stops only itself.
     */
    public function testAStaleTokenLocksOnlyItself(): void
    {
        $lookups = [];
        $this->tokenService->method('verify')->willReturnCallback(
            function (string $presented) use (&$lookups): Result {
                $lookups[] = $presented;

                return $presented === 'good' ? Result::successWithObject($this->token('tasks:run')) : Result::invalidArgumentFailure('bad');
            },
        );
        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            $_SERVER['REMOTE_ADDR'] = $i % 2 === 0 ? self::CLIENT_IP : '198.51.100.7';
            self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer stale']), 'tasks:run')->status, 'attempt ' . $i);
        }
        $_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;

        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer stale']), 'tasks:run')->status);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer stale']), 'tasks:run')->status, 'The token is locked at every address.');
        $_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;
        self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer other']), 'tasks:run')->status);
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok());
        self::assertSame(SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD, count(array_filter($lookups, static fn(string $token): bool => $token === 'stale')));
    }

    /**
     * Wrong tokens that each differ lock their address only at the higher count, and then every
     * call from that address is refused before the lookup, a good token's too, so guessing from
     * one address stays slow.
     */
    public function testManyWrongTokensLockTheirAddressAtTheHigherCount(): void
    {
        $lookups = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function (string $presented) use (&$lookups): Result {
                $lookups++;

                return $presented === 'good' ? Result::successWithObject($this->token('tasks:run')) : Result::invalidArgumentFailure('bad');
            },
        );
        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer guess-' . $i]), 'tasks:run')->status, 'attempt ' . $i);
        }

        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->status);
        self::assertSame(SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD, $lookups);
        self::assertCount(1, $this->warnings);
        self::assertStringStartsWith('Sign-in locked for ' . self::CLIENT_IP . ' after 50 failed API token attempts in 15 minutes.', $this->warnings[0]);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok(), 'Another address is not locked.');
    }

    /** Nothing a refused token leaves behind, in the table or in the log, holds the token or a part of it. */
    public function testTheCountOfARefusedTokenKeepsNoPartOfIt(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));
        $secret = 'tbr_0f1e2d3c4b5a69788796a5b4c3d2e1f0';
        for ($i = 0; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            $this->guard->authenticate($this->request(['Authorization' => 'Bearer ' . $secret]), 'tasks:run');
        }

        $stored = '';
        $rows = $this->db->query('SELECT ip, username FROM login_attempts');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $stored .= Cast::toString($row['ip'] ?? '') . "\n" . Cast::toString($row['username'] ?? '') . "\n";
        }
        self::assertStringContainsString(ApiTokenFingerprint::BUCKET_PREFIX, $stored, 'The token was counted by its fingerprint.');
        foreach (str_split($secret, 8) as $part) {
            self::assertStringNotContainsString($part, $stored . implode("\n", $this->warnings));
        }
        self::assertStringNotContainsString(substr(hash('sha256', $secret), 0, 16), $stored, 'The fingerprint is keyed, so a plain hash of the token is not it.');
    }

    /**
     * The lock warning says what the refused calls asked for and what a person does about
     * them, so a program that still calls a trigger of an earlier installation can be found
     * from the Events page. It names neither the token nor the trigger address that was called.
     */
    public function testTheLockWarningSaysWhatTheRefusedCallsAskedFor(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));
        $call = new Request('GET', '/hooks/triggers/0123456789abcdef0123456789abcdef', [], ['Authorization' => 'Basic ' . base64_encode('token:tbr_old_secret')], []);
        $unknownTrigger = static fn(): ApiCallSubject => ApiCallSubject::UnknownTrigger;
        for ($i = 0; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            $this->guard->authenticate($call, 'triggers:fire', true, $unknownTrigger);
        }

        self::assertSame([
            'Tabularr refuses one API token for up to 15 minutes, because 10 calls with it were refused in 15 minutes. '
            . 'The last call came from ' . self::CLIENT_IP . ', and calls with any other token are still answered. '
            . 'The refused calls asked for a trigger address that no trigger of this Tabularr has. '
            . 'A program at that address, such as Sonarr, Radarr, or a script, still calls a trigger of an earlier installation '
            . 'with its old token, so remove that call where it is set up, such as in a webhook of Sonarr or Radarr or in a custom script.',
        ], $this->warnings);
        self::assertStringNotContainsString('0123456789abcdef', implode("\n", $this->warnings));
        self::assertStringNotContainsString('tbr_old_secret', implode("\n", $this->warnings));
    }

    /** Calls of several kinds are counted by kind, the most first, and the path decides the kind when the caller does not. */
    public function testTheLockWarningCountsEachKindOfRefusedCall(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));
        for ($i = 0; $i < 6; $i++) {
            $this->guard->authenticate(new Request('POST', '/api/v1/tasks', [], ['Authorization' => 'Bearer nope'], []), 'tasks:run');
        }
        for ($i = 0; $i < 3; $i++) {
            $this->guard->authenticate(new Request('GET', '/hooks/stats', [], ['Authorization' => 'Bearer nope'], []), 'triggers:fire', true);
        }
        $this->guard->authenticate(new Request('POST', '/hooks/triggers/0123456789abcdef0123456789abcdef', [], ['Authorization' => 'Bearer nope'], []), 'triggers:fire', true);
        $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');

        self::assertCount(1, $this->warnings);
        self::assertStringEndsWith(
            "Of the refused calls, 6 asked for Tabularr's API, 3 asked for the address that Bazarr's Test button calls, "
            . 'and 1 asked for the address of a trigger of this Tabularr. '
            . 'A program at that address calls the API with a token that is invalid, revoked, or expired, '
            . 'so give it a token from the ' . NameMark::of('API Tokens') . ' section of ' . NameMark::of("Settings\u{00A0}→\u{00A0}Security") . '.',
            $this->warnings[0],
        );
    }

    /**
     * A 429 carries `Retry-After` and no challenge header.
     *
     * A caller told to stop and not told for how long retries on its own schedule, which is
     * the storm the status exists to end. `WWW-Authenticate` would invite the opposite.
     */
    public function testTheThrottledResponseSaysWhenToComeBack(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::invalidArgumentFailure('bad'));
        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');
        }

        $request = $this->request(['Authorization' => 'Bearer nope']);
        $response = $this->guard->denyResponse($request, $this->guard->authenticate($request, 'tasks:run'));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(
            (string) SettingsRegistry::API_TOKEN_LOCKOUT_SECONDS,
            $response->getHeaders()['Retry-After'] ?? null,
        );
        self::assertArrayNotHasKey('WWW-Authenticate', $response->getHeaders());
    }

    /**
     * A missing header is not a guess, so it does not spend the allowance.
     *
     * An integration nobody has finished wiring up sends no header at all, repeatedly. If
     * that counted, one unconfigured client would throttle every caller sharing its address
     * behind a reverse proxy, which is every caller on a typical install.
     */
    public function testAMissingTokenDoesNotFillTheBucket(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:run')));

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD + 5; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->request([]), 'tasks:run')->status);
        }

        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok());
    }

    /**
     * A token that verifies clears only the refusals its own fingerprint earned, and leaves the
     * refusals of other tokens at its address to age out of the window.
     *
     * A working script and a guesser can share an address, behind a reverse proxy or a home
     * router, and the script's calls must not wipe the guesser's count each time it calls.
     */
    public function testAGoodTokenLeavesTheRefusalsOfOtherTokensAtItsAddress(): void
    {
        $this->tokenService->method('verify')->willReturnCallback(
            fn(string $presented): Result => $presented === 'good'
                ? Result::successWithObject($this->token('tasks:run'))
                : Result::invalidArgumentFailure('bad'),
        );

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD - 1; $i++) {
            $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');
        }

        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok());
        self::assertSame(
            SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD - 1,
            $this->attempts->countRecentFailures(self::CLIENT_IP, 15, AuthAttemptKind::ApiToken)->getValue(),
        );
    }

    /**
     * Wrong tokens from an address where a good token also calls still lock that address at the
     * higher count, so a guesser gains nothing by sharing an address with a working script. A token
     * that verified inside the window is not held by the address lock, so a working script behind
     * the same address, such as every caller behind a reverse proxy, goes on, and a token that has
     * not verified there, a guess or a good one that has not called yet, is held.
     */
    public function testAGuesserBesideAWorkingScriptReachesTheAddressLockAndTheScriptGoesOn(): void
    {
        $this->tokenService->method('verify')->willReturnCallback(
            fn(string $presented): Result => in_array($presented, ['good', 'other-good'], true)
                ? Result::successWithObject($this->token('tasks:run'))
                : Result::invalidArgumentFailure('bad'),
        );

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer guess-' . $i]), 'tasks:run')->status, 'guess ' . $i);
            if ($i < SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD) {
                self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok(), 'good call after guess ' . $i);
            }
        }

        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer guess-next']), 'tasks:run')->status);
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok(), 'the working token goes on');
        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer other-good']), 'tasks:run')->status, 'a token that has not verified in the window is held');
    }

    /**
     * A working token keeps one mark that it verified, however long it calls, so a script that
     * calls every minute for the 30 days a sign-in attempt is kept leaves one row and not 43,200.
     * The test moves the mark back a minute and a half before each call, as a minute passing does.
     */
    public function testAWorkingTokenKeepsOneMarkThatItVerified(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:run')));

        for ($minute = 0; $minute < 20; $minute++) {
            self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok(), 'call ' . $minute);
            $this->db->exec("UPDATE login_attempts SET attempted_at = datetime(attempted_at, '-90 seconds')");
        }

        self::assertSame(1, Cast::toInt($this->db->querySingle("SELECT COUNT(*) FROM login_attempts WHERE succeeded = 1 AND kind = 'api_token'")));
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run')->ok(), 'the mark still lets it on');
    }

    /** A token that verified is still held by its own lock of ten refusals, from any address. */
    public function testATokenThatVerifiedIsStillHeldByItsOwnLock(): void
    {
        // The token verifies once and is revoked after it.
        $calls = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function () use (&$calls): Result {
                $calls++;

                return $calls === 1 ? Result::successWithObject($this->token('tasks:run')) : Result::invalidArgumentFailure('revoked');
            },
        );
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer revoked-later']), 'tasks:run')->ok());

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer revoked-later']), 'tasks:run')->status, 'refusal ' . $i);
        }

        self::assertSame(429, $this->guard->authenticate($this->request(['Authorization' => 'Bearer revoked-later']), 'tasks:run')->status);
    }

    /**
     * A token that was refused and then verifies, because it was refused at a moment it was not
     * valid, starts again with no refusals of its own.
     */
    public function testAGoodTokenClearsItsOwnRefusals(): void
    {
        $calls = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function () use (&$calls): Result {
                $calls++;

                return $calls === SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD ? Result::successWithObject($this->token('tasks:run')) : Result::invalidArgumentFailure('bad');
            },
        );
        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD - 1; $i++) {
            $this->guard->authenticate($this->request(['Authorization' => 'Bearer later']), 'tasks:run');
        }
        self::assertTrue($this->guard->authenticate($this->request(['Authorization' => 'Bearer later']), 'tasks:run')->ok());
        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD - 1; $i++) {
            self::assertSame(401, $this->guard->authenticate($this->request(['Authorization' => 'Bearer later']), 'tasks:run')->status, 'refusal ' . $i . ' after the good call');
        }
    }

    /**
     * An expired token is refused, and refused indistinguishably from an unknown one.
     *
     * The service says which of the three it was, for the log. The guard flattens all three
     * into one answer, because telling an unauthenticated caller whether a token exists, and
     * whether it once worked, is a question it has no business asking. The two refusals are
     * compared to each other rather than to a literal, so a future wording change cannot
     * split them apart while both tests still pass.
     */
    public function testAnExpiredTokenIsRefusedAsAnyOtherBadOne(): void
    {
        $this->tokenService->method('verify')->willReturnCallback(
            fn(string $presented): Result => Result::invalidArgumentFailure(
                $presented === 'stale' ? 'API token has expired.' : 'Unknown API token.',
            ),
        );

        $expired = $this->guard->authenticate($this->request(['Authorization' => 'Bearer stale']), 'tasks:run');
        $unknown = $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');

        self::assertSame(401, $expired->status);
        self::assertSame($unknown->status, $expired->status);
        self::assertSame($unknown->errorCode, $expired->errorCode);
        self::assertSame($unknown->error, $expired->error);
    }

    /**
     * The scheme is anchored at both ends: `NotBearer <token>` names a scheme this app
     * does not implement, and a header carrying an embedded newline is malformed by
     * construction rather than a credential with a comment after it.
     *
     * Kills `ApiAuthGuard.php:78:PregMatchRemoveCaret` and `:78:PregMatchRemoveDollar`.
     */
    public function testOnlyTheBearerSchemeAndOnlyOnOneLine(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:read')));

        foreach (['NotBearer good', "Bearer good\nX-Injected: 1"] as $header) {
            $result = $this->guard->authenticate($this->request(['Authorization' => $header]), 'tasks:read');

            self::assertFalse($result->ok(), $header);
            self::assertSame(401, $result->status, $header);
        }
    }

    /**
     * The 403 body is the only thing telling an integrator which scope to add to the
     * token they minted; "API token lacks the required scope:." is a support ticket.
     *
     * Kills the five `ApiAuthGuard.php:61` `Concat`/`ConcatOperandRemoval` mutants.
     */
    public function testTheForbiddenMessageNamesTheMissingScope(): void
    {
        $this->tokenService->method('verify')->willReturn(Result::successWithObject($this->token('tasks:read')));

        $result = $this->guard->authenticate($this->request(['Authorization' => 'Bearer good']), 'tasks:run');

        self::assertSame(403, $result->status);
        self::assertSame('API token lacks the required scope: tasks:run.', $result->error);
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function tokenCarriers(): iterable
    {
        yield 'a Bearer token on the API' => ['/api/v1/system/status', ['Authorization' => 'Bearer good'], true];
        yield 'a Bearer token on a hook' => ['/hooks/stats', ['Authorization' => 'Bearer good'], true];
        yield 'Basic with the username token on a hook' => ['/hooks/stats', ['Authorization' => 'Basic ' . base64_encode('token:good')], true];
        yield 'Basic with the username token on the API' => ['/api/v1/system/status', ['Authorization' => 'Basic ' . base64_encode('token:good')], false];
        yield 'Basic with another username on a hook' => ['/hooks/stats', ['Authorization' => 'Basic ' . base64_encode('owner:good')], false];
        yield 'no header' => ['/api/v1/system/status', [], false];
    }

    /**
     * The token is read from the header the API reads it from on that path, and nowhere else.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('tokenCarriers')]
    public function testCarriesAValidTokenReadsTheHeaderThePathTakes(string $path, array $headers, bool $carries): void
    {
        $this->tokenService->method('verify')->willReturnCallback(
            fn(string $presented): Result => $presented === 'good'
                ? Result::successWithObject($this->token('system:read'))
                : Result::invalidArgumentFailure('bad'),
        );

        self::assertSame($carries, $this->guard->carriesAValidToken(new Request('GET', $path, [], $headers)));
    }

    /** A wrong token counts against the address, so the question is no faster to guess with than the API. */
    public function testCarriesAValidTokenCountsAWrongOneAndHonorsTheThrottle(): void
    {
        $lookups = 0;
        $this->tokenService->method('verify')->willReturnCallback(
            function () use (&$lookups): Result {
                $lookups++;

                return Result::invalidArgumentFailure('bad');
            },
        );

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            self::assertFalse($this->guard->carriesAValidToken($this->request(['Authorization' => 'Bearer nope'])));
        }
        self::assertFalse($this->guard->carriesAValidToken($this->request(['Authorization' => 'Bearer nope'])));
        self::assertSame(SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD, $lookups, 'a throttled question must not reach the token service');

        $throttled = $this->guard->authenticate($this->request(['Authorization' => 'Bearer nope']), 'tasks:run');
        self::assertSame(429, $throttled->status);
    }
}
