<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Presence;

use App\Config\SettingsRegistry;
use App\Core\Http\SystemCertificateStore;
use App\Core\Models\LogLevel;
use App\Core\Net\PortHolder;
use App\Core\Net\ServerPortCheck;
use App\Core\Utils\PerfTrace;
use App\Realtime\Mercure\MercureJwtSigner;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\Presence\MercurePresenceClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Http\MercureCurlScript;
use Tests\Support\Net\FixedPortSocketTable;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Configuration-gating for the presence client. The live HTTP round-trip against
 * a real hub's subscriptions API is deferred to the Linux deployment (the development host
 * has no hub); here we lock the guards that keep an unconfigured or disabled
 * client from ever touching the network. It must fail fast to "unknown" so the
 * caller's failure policy takes over.
 */
final class MercurePresenceClientTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        MercureCurlScript::reset();
    }

    protected function tearDown(): void
    {
        MercureCurlScript::reset();
        PerfTrace::end();
    }

    private function client(string $url = 'http://127.0.0.1/hub/', ?SettableMonotonicClock $clock = null, ?string $trustedRoots = ''): MercurePresenceClient
    {
        return new MercurePresenceClient(new MercureSettings($url, null, 'pub-key', true, subscriberKey: 'sub-key'), new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)), $clock ?? new SettableMonotonicClock(), $trustedRoots);
    }

    /** Presence authorization uses the subscriber key and an encoded topic segment. */
    public function testPresenceRequestEncodesTopicAndSignsSubscriberClaim(): void
    {
        MercureCurlScript::$responses = [['body' => '{"subscriptions":[{"active":true}]}', 'error' => '', 'code' => 399]];
        $result = $this->client()->hasSubscribers(MercureTopics::taskFiles(17));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
        self::assertCount(1, MercureCurlScript::$requests);
        $options = MercureCurlScript::$requests[0];
        self::assertSame('http://127.0.0.1/hub/subscriptions/exact/%2Ftasks%2F17%2Ffiles', $options[CURLOPT_URL]);
        self::assertTrue($options[CURLOPT_HTTPGET]);
        self::assertTrue($options[CURLOPT_RETURNTRANSFER]);
        self::assertSame(SettingsRegistry::MERCURE_PRESENCE_CONNECT_TIMEOUT_MS, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        self::assertSame(SettingsRegistry::MERCURE_PRESENCE_TIMEOUT_SECONDS, $options[CURLOPT_TIMEOUT]);
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertSame('localhost,127.0.0.1,::1', $options[CURLOPT_NOPROXY]);
        $headers = $options[CURLOPT_HTTPHEADER];
        self::assertIsArray($headers);
        self::assertIsString($headers[0]);
        $parts = explode('.', substr($headers[0], strlen('Authorization: Bearer ')));
        self::assertCount(3, $parts);
        [$header, $payload, $signature] = $parts;
        self::assertSame(MercureJwtSigner::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, 'sub-key', true)), $signature);
        self::assertStringContainsString('"actions":["subscribe"],"topics":[{"match":"*"}]', (string) base64_decode(strtr($payload, '-_', '+/')));
    }

    /** Only strict boolean activity produces a present result. */
    #[DataProvider('presenceBodies')]
    public function testResponseRequiresAStrictlyActiveSubscription(string $body, ?bool $expected): void
    {
        MercureCurlScript::$responses = [['body' => $body, 'error' => '', 'code' => 200]];
        $result = $this->client()->hasSubscribers(MercureTopics::tasks());
        if ($expected === null) {
            self::assertTrue($result->isFailure());
            return;
        }
        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $result->getValue());
    }

    /** @return iterable<string, array{string, bool|null}> */
    public static function presenceBodies(): iterable
    {
        yield 'invalid JSON' => ['{broken', null];
        yield 'scalar' => ['17', null];
        yield 'missing subscriptions' => ['{}', null];
        yield 'null subscriptions' => ['{"subscriptions":null}', null];
        yield 'scalar subscriptions' => ['{"subscriptions":"active"}', null];
        yield 'empty' => ['{"subscriptions":[]}', false];
        yield 'inactive' => ['{"subscriptions":[{"active":false}]}', false];
        yield 'missing active' => ['{"subscriptions":[{}]}', false];
        yield 'integer active' => ['{"subscriptions":[{"active":1}]}', false];
        yield 'string active' => ['{"subscriptions":[{"active":"true"}]}', false];
        yield 'scalar row' => ['{"subscriptions":[true]}', false];
        yield 'later active' => ['{"subscriptions":[null,{"active":false},{"active":true}]}', true];
    }

    /** Connection errors and HTTP rejection never confirm subscriber presence. */
    #[DataProvider('failedResponses')]
    public function testConnectionAndHttpErrorsRemainFailures(string|false $body, string $error, int $code): void
    {
        MercureCurlScript::$responses = [['body' => $body, 'error' => $error, 'code' => $code]];
        self::assertTrue($this->client()->hasSubscribers(MercureTopics::tasks())->isFailure());
        self::assertCount(1, MercureCurlScript::$requests);
    }

    /** @return iterable<string, array{string|false, string, int}> */
    public static function failedResponses(): iterable
    {
        yield 'missing response' => [false, '', 0];
        yield 'error with body' => ['{"subscriptions":[{"active":true}]}', 'reset', 200];
        yield 'HTTP boundary' => ['{"subscriptions":[{"active":true}]}', '', 400];
    }

    /** A refusal from the server's own hub logs at debug, and any other stays a warning. */
    public function testOnlyTheOwnHubRefusingIsQuiet(): void
    {
        $refused = ['body' => false, 'error' => 'Could not connect to server', 'code' => 0, 'errno' => CURLE_COULDNT_CONNECT];
        MercureCurlScript::$responses = [$refused, $refused];

        $own = $this->client('http://127.0.0.1:7676/.well-known/mercure')->hasSubscribers(MercureTopics::tasks());
        $remote = $this->client('https://hub.example.net/.well-known/mercure')->hasSubscribers(MercureTopics::tasks());

        self::assertTrue($own->isFailure());
        self::assertTrue($remote->isFailure());
        self::assertSame(LogLevel::Debug, $own->getLogLevel());
        self::assertSame(LogLevel::Warning, $remote->getLogLevel());
    }

    /** Repeated presence queries retain the connection handle and remote proxy defaults. */
    public function testRemoteHubUsesProxyDefaultsAndReusesHandle(): void
    {
        MercureCurlScript::$responses = [
            ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200],
            ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200],
        ];
        $client = $this->client('https://example.test/hub');
        for ($i = 0; $i < 2; $i++) {
            $result = $client->hasSubscribers(MercureTopics::tasks());
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue());
        }
        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1]);
        self::assertArrayNotHasKey(CURLOPT_PROXY, MercureCurlScript::$requests[0]);
        self::assertArrayNotHasKey(CURLOPT_NOPROXY, MercureCurlScript::$requests[0]);
    }

    /**
     * The reused handle reads the trusted roots again once the supervisor's interval has passed,
     * rather than after libcurl's default of 24 hours, so a root added to or removed from Windows
     * reaches a hub at an https address within a minute or two of the change.
     */
    public function testAReusedHandleReadsTheTrustedRootsAgainAsOftenAsTheSupervisorWritesThem(): void
    {
        MercureCurlScript::$responses = [
            ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200],
            ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200],
        ];
        $client = $this->client('https://example.test/hub');

        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1]);
        foreach (MercureCurlScript::$requests as $options) {
            self::assertSame(SystemCertificateStore::CA_CACHE_SECONDS, $options[CURLOPT_CA_CACHE_TIMEOUT] ?? null);
        }
    }

    /**
     * The presence client replaces its handle once the handle is as old as the trusted roots it
     * read may be, because a resumed TLS session is not checked against the trusted roots again,
     * and a new handle makes the full handshake that is.
     */
    public function testTheHandleIsReplacedOnceItIsAsOldAsTheTrustedRootsMayBe(): void
    {
        MercureCurlScript::$responses = array_fill(0, 4, ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200]);
        $clock = new SettableMonotonicClock();
        $client = $this->client('https://example.test/hub', $clock);

        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        $clock->advance(SystemCertificateStore::CA_CACHE_SECONDS - 0.5);
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        $clock->advance(0.5);
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        $clock->advance(1.0);
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1], 'A handle younger than the interval is kept.');
        self::assertNotSame(MercureCurlScript::$handles[1], MercureCurlScript::$handles[2], 'A handle as old as the interval resumes its TLS session.');
        self::assertSame(MercureCurlScript::$handles[2], MercureCurlScript::$handles[3], 'The new handle is kept for its own interval.');
    }

    /**
     * The presence client replaces its handle as soon as the file of trusted roots is written
     * again, however young the handle is, for the reason the publisher's test gives.
     */
    public function testTheHandleIsReplacedWhenTheTrustedRootsFileIsWrittenAgain(): void
    {
        $roots = $this->createTemporaryFile('trusted-roots', SystemCertificateStore::TRUSTED_ROOTS_FILE);
        file_put_contents($roots, "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
        MercureCurlScript::$responses = array_fill(0, 3, ['body' => '{"subscriptions":[]}', 'error' => '', 'code' => 200]);
        $clock = new SettableMonotonicClock();
        $client = $this->client('https://example.test/hub', $clock, $roots);

        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        $clock->advance(1.0);
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());
        file_put_contents($roots, "-----BEGIN CERTIFICATE-----\nAA\n-----END CERTIFICATE-----\n");
        $clock->advance(1.0);
        self::assertTrue($client->hasSubscribers(MercureTopics::tasks())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1], 'A handle is kept while the file is as it was.');
        self::assertNotSame(MercureCurlScript::$handles[1], MercureCurlScript::$handles[2], 'A handle resumes its TLS session after a root was removed from the file.');
    }

    /** Handle allocation failure returns unknown-presence input without a transfer. */
    public function testInitializationFailureReturnsFailureWithoutTransfer(): void
    {
        MercureCurlScript::$failInitialization = true;
        self::assertTrue($this->client()->hasSubscribers(MercureTopics::tasks())->isFailure());
        self::assertSame([], MercureCurlScript::$requests);
    }

    /** Batch profiling includes presence queries stopped by configuration guards. */
    public function testUnconfiguredPresenceStillRecordsTiming(): void
    {
        PerfTrace::begin();
        self::assertTrue($this->client('')->hasSubscribers(MercureTopics::tasks())->isFailure());
        self::assertStringContainsString('mercure_presence', implode("\n", PerfTrace::reportLines(1.0)));
    }

    public function testFailsWhenPublishingDisabled(): void
    {
        $settings = new MercureSettings(
            hubUrl       : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt          : null,
            publisherKey : null,
            enabled      : false,
            subscriberKey: 'sub-key',
        );

        $result = (new MercurePresenceClient($settings, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)), new SettableMonotonicClock()))->hasSubscribers(MercureTopics::taskFiles(1));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not configured', $result->getMessage());
    }

    public function testFailsWhenNoSubscriberKey(): void
    {
        $settings = new MercureSettings(
            hubUrl       : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt          : null,
            publisherKey : 'pub-key',
            enabled      : true,
            subscriberKey: null,
        );

        self::assertFalse($settings->canQueryPresence());

        $result = (new MercurePresenceClient($settings, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)), new SettableMonotonicClock()))->hasSubscribers(MercureTopics::taskFiles(1));

        self::assertTrue($result->isFailure());
    }

    public function testFailsWhenHubUrlEmpty(): void
    {
        $settings = new MercureSettings(
            hubUrl       : '',
            jwt          : null,
            publisherKey : null,
            enabled      : true,
            subscriberKey: 'sub-key',
        );

        self::assertSame('', $settings->subscriptionsApiUrl());

        $result = (new MercurePresenceClient($settings, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)), new SettableMonotonicClock()))->hasSubscribers(MercureTopics::taskFiles(1));

        self::assertTrue($result->isFailure());
    }

    /** The subscriber token never goes to another program holding the hub's port on this computer. */
    public function testNoQueryIsSentWhenAnotherProgramHoldsTheHubPort(): void
    {
        $settings = new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', null, 'pub-key', true, subscriberKey: 'sub-key');
        $client = new MercurePresenceClient($settings, new ServerPortCheck(new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::OTHER_PROGRAM)), static fn(mixed $_handle): bool => true), new SettableMonotonicClock());
        MercureCurlScript::$responses = [['body' => '{"subscriptions":[{"active":true}]}', 'error' => '', 'code' => 200, 'connect' => ['127.0.0.1', 7676, 50000]]];

        $result = $client->hasSubscribers(MercureTopics::taskFiles(1));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Another program holds port 7676', $result->getMessage());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }
}
