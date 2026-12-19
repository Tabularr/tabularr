<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppAddress;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\HostNameGuard;
use App\Web\Security\RefusedHostNames;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\UnusedTempPath;

/** The kernel's refusal of a request under a name that is not the app's own, and the names it learns. */
#[AllowMockObjectsWithoutExpectations]
final class HostNameGuardTest extends TestCase
{
    private string $configPath;

    private string $refusedPath;

    private string $trustedProxies = '';

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $this->configPath = UnusedTempPath::with('host-names-config-', '.json');
        $this->refusedPath = UnusedTempPath::with('refused-host-names-', '.json');
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => ['data_dir' => '', 'log_dir' => '/tmp', 'db_dir' => '/tmp', AppHostNames::SETTING => 'nas'],
            'connections'    => [],
            'libraries'      => [],
        ]));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        UnusedTempPath::sweep($this->configPath);
        UnusedTempPath::sweep($this->refusedPath);
    }

    /** One of the app's names goes on, and the session is never read. */
    public function testAnOwnNameGoesOnWithoutReadingTheSession(): void
    {
        $asked = false;
        $signedIn = static function () use (&$asked): bool {
            $asked = true;

            return true;
        };

        self::assertNull($this->guard()->refusalFor($this->request('nas:7676'), $signedIn, null));
        self::assertNull($this->guard()->refusalFor($this->request('192.168.1.56:7676'), $signedIn, null));
        self::assertFalse($asked);
    }

    /** An unknown name without a signed-in session is refused, recorded for the notice, and warned about once. */
    public function testAnUnknownNameIsRefusedAndWarnedAboutOnce(): void
    {
        $guard = $this->guard();

        $first = $guard->refusalFor($this->request('app.sa.test:7676'), static fn(): bool => false, null);
        $second = $guard->refusalFor($this->request('app.sa.test:7676'), static fn(): bool => false, null);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame(403, $first->getStatusCode());
        self::assertSame(['app.sa.test'], (new RefusedHostNames($this->refusedPath))->names());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('app.sa.test', $this->warnings[0]);
        self::assertSame([], $this->events);
    }

    /**
     * Past the limit a new name still reaches the notice, which counts the one it replaced, and
     * logs at Debug, so a client that sends a new name on every request adds no more Events rows.
     */
    public function testANameAfterAFullNoticeIsListedAndCountedWithoutAWarning(): void
    {
        $guard = $this->guard();
        for ($i = 0; $i < SettingsRegistry::REFUSED_HOST_NAMES_LIMIT; $i++) {
            $guard->refusalFor($this->request('n' . $i . '.example'), static fn(): bool => false, null);
        }
        self::assertCount(SettingsRegistry::REFUSED_HOST_NAMES_LIMIT, $this->warnings);

        $refusal = $guard->refusalFor($this->request('real.example:7676'), static fn(): bool => false, null);

        self::assertNotNull($refusal);
        self::assertSame(403, $refusal->getStatusCode());
        self::assertCount(SettingsRegistry::REFUSED_HOST_NAMES_LIMIT, $this->warnings);
        self::assertContains('real.example', $guard->refusedNames());
        self::assertSame(1, $guard->olderRefusedNameCount());
    }

    /** A signed-in session under an unknown name proves the name, which joins the list and leaves the notice. */
    public function testASignedInSessionAddsItsName(): void
    {
        (new RefusedHostNames($this->refusedPath))->record('tabularr.example.com');

        self::assertNull($this->guard()->refusalFor($this->request('Tabularr.Example.com'), static fn(): bool => true, null));

        self::assertSame('nas, tabularr.example.com', $this->storedList());
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
        self::assertCount(1, $this->events);
        self::assertStringContainsString('tabularr.example.com', $this->events[0]);
    }

    /**
     * A caller with a valid API token is served under any name, and neither adds the name nor
     * leaves it on the notice. Its session is never read, so a cookie beside the token proves nothing.
     */
    public function testAValidApiTokenIsServedUnderAnyNameAndAddsNone(): void
    {
        $refusal = $this->guard()->refusalFor(
            $this->request('tabularr:7676'),
            static fn(): bool => self::fail('The session was read.'),
            static fn(): bool => true,
        );

        self::assertNull($refusal);
        self::assertSame('nas', $this->storedList());
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
        self::assertSame([], $this->warnings);
        self::assertSame([], $this->events);
    }

    /** A refused call to the API gets its reason as the words alone, because the program that reads it draws no name. */
    public function testARefusedApiCallGetsItsReasonAsTheWordsAlone(): void
    {
        $refusal = $this->guard()->refusalFor(new Request('GET', '/api/v1/tasks', [], ['Host' => 'app.sa.test']), static fn(): bool => false, null);

        self::assertNotNull($refusal);
        $body = json_decode($refusal->getBody(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $error = $body['error'] ?? null;
        self::assertIsString($error);
        self::assertStringContainsString('Allowed Host Names', $error);
        self::assertDoesNotMatchRegularExpression('/[\x{2061}\x{2062}]/u', $error);
    }

    /** A token that is not valid earns nothing: the name is refused and recorded as without one. */
    public function testAnInvalidApiTokenIsRefusedLikeNone(): void
    {
        $refusal = $this->guard()->refusalFor($this->request('tabularr:7676'), static fn(): bool => false, static fn(): bool => false);

        self::assertNotNull($refusal);
        self::assertSame(403, $refusal->getStatusCode());
        self::assertSame('nas', $this->storedList());
        self::assertSame(['tabularr'], (new RefusedHostNames($this->refusedPath))->names());
    }

    /** An own name never asks about a token, which costs a database read. */
    public function testAnOwnNameDoesNotAskAboutAToken(): void
    {
        self::assertNull($this->guard()->refusalFor(
            $this->request('nas:7676'),
            static fn(): bool => self::fail('The session was read.'),
            static fn(): bool => self::fail('The token was checked.'),
        ));
    }

    /** While a migration holds the database nothing is learned or recorded, and the name is still refused. */
    public function testWithoutASessionReaderNothingIsLearnedOrRecorded(): void
    {
        $refusal = $this->guard()->refusalFor($this->request('app.sa.test'), null, null);

        self::assertNotNull($refusal);
        self::assertSame('nas', $this->storedList());
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
        self::assertSame([], $this->warnings);
    }

    /** A Host that is not a host name is refused without reading the session or recording anything. */
    public function testAnUnreadableHostIsRefusedWithoutReadingTheSession(): void
    {
        $refusal = $this->guard()->refusalFor($this->request('<script>'), static fn(): bool => self::fail('The session was read.'), null);

        self::assertNotNull($refusal);
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
    }

    /** A listed trusted proxy's request is served under the name it forwards, and another peer's is not. */
    public function testATrustedProxysForwardedNameIsServed(): void
    {
        $this->trustedProxies = '192.168.1.2';
        $_SERVER['REMOTE_ADDR'] = '192.168.1.2';
        self::assertNull($this->guard()->refusalFor($this->request('media.example.net'), static fn(): bool => false, null));

        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        self::assertNotNull($this->guard()->refusalFor($this->request('media.example.net'), static fn(): bool => false, null));
    }

    /** @return iterable<string, array{Request, non-empty-string}> */
    public static function refusalShapes(): iterable
    {
        yield 'a page' => [new Request('GET', '/settings/security', [], ['Host' => 'app.sa.test']), 'text/html'];
        yield 'an HTMX request' => [new Request('POST', '/settings/security/save', [], ['Host' => 'app.sa.test', 'HX-Request' => 'true']), 'application/json'];
        yield 'the API' => [new Request('GET', '/api/v1/tasks', [], ['Host' => 'app.sa.test']), 'application/json'];
        yield 'the uptime probe' => [new Request('GET', '/api/health', [], ['Host' => 'app.sa.test']), 'application/json'];
    }

    /**
     * The refusal reads in the client's shape and carries no token, no app data and no address.
     *
     * @param non-empty-string $contentType
     */
    #[DataProvider('refusalShapes')]
    public function testTheRefusalCarriesNothingOfTheApp(Request $request, string $contentType): void
    {
        $refusal = $this->guard()->refusalFor($request, static fn(): bool => false, null);

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
        self::assertStringStartsWith($contentType, $refusal->getHeaders()['Content-Type'] ?? '');
        self::assertSame('no-store', $refusal->getHeaders()['Cache-Control'] ?? null);
        $body = $refusal->getBody();
        self::assertStringContainsString('IP address', $body);
        self::assertStringContainsString('Allowed Host Names', $body);
        self::assertDoesNotMatchRegularExpression('/csrf|192\.168|nas|Tabularr/i', $body);
    }

    /** A save asks whether the page's own name survives lists it has not written. */
    public function testServesUnderAsksAboutUnsavedLists(): void
    {
        $guard = $this->guard();
        $request = $this->request('nas:7676');

        self::assertTrue($guard->servesUnder($request, 'nas, other', ''));
        self::assertFalse($guard->servesUnder($request, 'other', ''));
        self::assertTrue($guard->servesUnder($request, 'other', '192.168.1.20'), 'through a listed proxy');
    }

    /** An address is never added, because every address names the app already. */
    public function testAnAddressIsNotAdded(): void
    {
        self::assertTrue($this->guard()->allow('10.0.0.5')->isFailure());
        self::assertSame('nas', $this->storedList());
    }

    private function guard(): HostNameGuard
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getSecurityTrustedProxies')->willReturnCallback(fn(): string => $this->trustedProxies);
        $config->method('fileSettingString')->willReturnCallback(
            fn(string $key): string => $key === AppHostNames::SETTING ? $this->storedList() : '',
        );

        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $events = $this->createMock(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            self::assertSame(EventType::SettingsChanged, $type);
            $this->events[] = $message;
        });

        return new HostNameGuard(
            new AppHostNames(
                new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['debian13', '192.168.1.56']),
                $config,
                new AppAddress($config),
                false,
            ),
            new AuthPolicyFactory($config),
            $config,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, self::createStub(ResultHandler::class)),
            new RefusedHostNames($this->refusedPath),
            $events,
            $logger,
            self::createStub(ResultHandler::class),
        );
    }

    private function request(string $host): Request
    {
        return new Request('GET', '/', [], ['Host' => $host]);
    }

    private function storedList(): string
    {
        $document = json_decode((string) file_get_contents($this->configPath), true);
        $value = is_array($document) && is_array($document['global_config'] ?? null) ? ($document['global_config'][AppHostNames::SETTING] ?? '') : '';

        return is_string($value) ? $value : '';
    }
}
