<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Config\SettingsRegistry;
use App\Core\Http\SystemCertificateStore;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Net\PortHolder;
use App\Core\Net\ServerPortCheck;
use App\Core\Utils\PerfTrace;
use App\Realtime\Mercure\MercureJwtSigner;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\MercureTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Http\MercureCurlScript;
use Tests\Support\Net\FixedPortSocketTable;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MercureTransportTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private LoggerInterface $logger;
    private \Tests\Support\Clock\SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        MercureCurlScript::reset();
        $this->clock = new \Tests\Support\Clock\SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        MercureCurlScript::reset();
        PerfTrace::end();
    }

    private function transport(string $url = 'http://127.0.0.1/hub', ?string $jwt = ' token ', ?string $key = 'key', ?string $trustedRoots = ''): MercureTransport
    {
        return new MercureTransport($this->clock, new MercureSettings($url, $jwt, $key, true), $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)), $trustedRoots);
    }

    /** @return array<string, mixed> */
    private function event(): array
    {
        return \App\Realtime\RowMutation\RowMutationEvent::replace(42)->toArray();
    }

    /** A shared update names both consumers without duplicate POSTs. */
    public function testOneRequestCarriesRepeatedTopicsAndEncodedUnicodePayload(): void
    {
        MercureCurlScript::$responses = [['body' => 'accepted', 'error' => '', 'code' => 200]];
        $event = $this->event();
        $event['label'] = 'Música / & +';
        $topics = [MercureTopics::tasks(), MercureTopics::task(17)];
        $result = $this->transport()->publish($topics, $event);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, MercureCurlScript::$requests);
        $options = MercureCurlScript::$requests[0];
        self::assertSame('topic=%2Ftasks&topic=%2Ftasks%2F17&data=' . urlencode((string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '&type=row.mutation', $options[CURLOPT_POSTFIELDS]);
        self::assertSame('http://127.0.0.1/hub', $options[CURLOPT_URL]);
        self::assertTrue($options[CURLOPT_POST]);
        self::assertTrue($options[CURLOPT_RETURNTRANSFER]);
        self::assertSame(['Authorization: Bearer token', 'Content-Type: application/x-www-form-urlencoded'], $options[CURLOPT_HTTPHEADER]);
        self::assertSame(SettingsRegistry::MERCURE_TRANSPORT_CONNECT_TIMEOUT_MS, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        self::assertSame(SettingsRegistry::MERCURE_TRANSPORT_TIMEOUT_SECONDS, $options[CURLOPT_TIMEOUT]);
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertSame('localhost,127.0.0.1,::1', $options[CURLOPT_NOPROXY]);
    }

    /**
     * The publisher keeps one cURL handle for every publish, and libcurl keeps the trusted roots it
     * read for that handle for 24 hours by default, so a root added to or removed from Windows would
     * reach a hub at an https address only a day after the supervisor wrote it into the file. Each
     * publish asks libcurl to read the file again once the supervisor's interval has passed.
     */
    public function testAReusedHandleReadsTheTrustedRootsAgainAsOftenAsTheSupervisorWritesThem(): void
    {
        MercureCurlScript::$responses = [
            ['body' => 'accepted', 'error' => '', 'code' => 200],
            ['body' => 'accepted', 'error' => '', 'code' => 200],
        ];
        $transport = $this->transport('https://hub.example.test/hub');

        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1]);
        foreach (MercureCurlScript::$requests as $options) {
            self::assertSame(SystemCertificateStore::CA_CACHE_SECONDS, $options[CURLOPT_CA_CACHE_TIMEOUT] ?? null);
        }
    }

    /**
     * The publisher replaces its handle once the handle is as old as the trusted roots it read may
     * be. libcurl resumes the TLS session a handle already holds with the hub, and a resumed session
     * is not checked against the trusted roots again, so a hub whose root was removed from Windows
     * would stay trusted on that handle for as long as it resumes. A new handle makes the full
     * handshake, which checks the hub against the roots as they are now.
     */
    public function testTheHandleIsReplacedOnceItIsAsOldAsTheTrustedRootsMayBe(): void
    {
        MercureCurlScript::$responses = array_fill(0, 4, ['body' => 'accepted', 'error' => '', 'code' => 200]);
        $transport = $this->transport('https://hub.example.test/hub');

        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        $this->clock->advance(SystemCertificateStore::CA_CACHE_SECONDS - 0.5);
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        $this->clock->advance(0.5);
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        $this->clock->advance(1.0);
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1], 'A handle younger than the interval is kept.');
        self::assertNotSame(MercureCurlScript::$handles[1], MercureCurlScript::$handles[2], 'A handle as old as the interval resumes its TLS session.');
        self::assertSame(MercureCurlScript::$handles[2], MercureCurlScript::$handles[3], 'The new handle is kept for its own interval.');
    }

    /**
     * The publisher replaces its handle as soon as the file of trusted roots is written again,
     * however young the handle is. The supervisor writes the file within a minute of a root being
     * removed from Windows, so the hub stops being trusted within about a minute rather than up to
     * two, the supervisor's minute and then the handle's.
     */
    public function testTheHandleIsReplacedWhenTheTrustedRootsFileIsWrittenAgain(): void
    {
        $roots = $this->createTemporaryFile('trusted-roots', SystemCertificateStore::TRUSTED_ROOTS_FILE);
        file_put_contents($roots, "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
        MercureCurlScript::$responses = array_fill(0, 3, ['body' => 'accepted', 'error' => '', 'code' => 200]);
        $transport = $this->transport('https://hub.example.test/hub', trustedRoots: $roots);

        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        $this->clock->advance(1.0);
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        file_put_contents($roots, "-----BEGIN CERTIFICATE-----\nAA\n-----END CERTIFICATE-----\n");
        $this->clock->advance(1.0);
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isSuccess());

        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1], 'A handle is kept while the file is as it was.');
        self::assertNotSame(MercureCurlScript::$handles[1], MercureCurlScript::$handles[2], 'A handle resumes its TLS session after a root was removed from the file.');
    }

    /** A blank prebuilt token selects the configured publisher signing key. */
    public function testBlankPrebuiltJwtFallsBackToPublisherSignature(): void
    {
        MercureCurlScript::$responses = [['body' => '', 'error' => '', 'code' => 200]];
        self::assertTrue($this->transport(jwt: " \t ")->publish([MercureTopics::tasks()], $this->event())->isSuccess());
        $headers = MercureCurlScript::$requests[0][CURLOPT_HTTPHEADER];
        self::assertIsArray($headers);
        self::assertIsString($headers[0]);
        $jwt = substr($headers[0], strlen('Authorization: Bearer '));
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);
        [$header, $payload, $signature] = $parts;
        self::assertSame(MercureJwtSigner::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, 'key', true)), $signature);
        self::assertStringContainsString('"actions":["publish"],"topics":[{"match":"*"}]', (string) base64_decode(strtr($payload, '-_', '+/')));
    }

    /** Generic events omit a type field and remote hubs retain proxy defaults. */
    public function testMissingEventTypeOmitsTypeFieldAndRemoteHubKeepsProxyDefaults(): void
    {
        MercureCurlScript::$responses = [['body' => '', 'error' => '', 'code' => 399]];
        $event = $this->event();
        unset($event['event_type']);
        self::assertTrue($this->transport('https://example.test/hub')->publish([MercureTopics::tasks()], $event)->isSuccess());
        $options = MercureCurlScript::$requests[0];
        self::assertIsString($options[CURLOPT_POSTFIELDS]);
        self::assertStringNotContainsString('&type=', $options[CURLOPT_POSTFIELDS]);
        self::assertArrayNotHasKey(CURLOPT_PROXY, $options);
        self::assertArrayNotHasKey(CURLOPT_NOPROXY, $options);
    }

    /** A value JSON has no form for produces a failure before the adapter attempts delivery. */
    public function testInvalidJsonFailsBeforeAnyTransfer(): void
    {
        $event = $this->event();
        $event['invalid'] = INF;
        $result = $this->transport()->publish([MercureTopics::tasks()], $event);
        self::assertTrue($result->isFailure());
        self::assertSame([], MercureCurlScript::$requests);
    }

    /** A file's name on Linux is bytes, and one that is not UTF-8 costs the update that name alone. */
    public function testANameThatIsNotUtf8IsShownWithoutItsBytes(): void
    {
        MercureCurlScript::$responses = [['body' => 'accepted', 'error' => '', 'code' => 200]];
        $event = $this->event();
        $event['current_file'] = "/media/vid\xFF.mkv";

        self::assertTrue($this->transport()->publish([MercureTopics::tasks()], $event)->isSuccess());

        $fields = MercureCurlScript::$requests[0][CURLOPT_POSTFIELDS];
        self::assertIsString($fields);
        self::assertStringContainsString(urlencode("/media/vid\u{FFFD}.mkv"), $fields);
    }

    /** Handle allocation failure remains a best-effort publish failure. */
    public function testInitializationFailureReturnsFailureWithoutTransfer(): void
    {
        MercureCurlScript::$failInitialization = true;
        self::assertTrue($this->transport()->publish([MercureTopics::tasks()], $this->event())->isFailure());
        self::assertSame([], MercureCurlScript::$requests);
    }

    /** A retry preserves the body while its status selects the delivery outcome. */
    #[DataProvider('retryCases')]
    public function testSlashRetryPreservesTheRequestAndReturnsItsStatus(string $url, int $code, string|false $body, string $error, int $retryCode, bool $success): void
    {
        MercureCurlScript::$responses = [
            ['body' => 'first', 'error' => '', 'code' => $code],
            ['body' => $body, 'error' => $error, 'code' => $retryCode],
        ];
        $result = $this->transport($url)->publish([MercureTopics::tasks()], $this->event());
        self::assertSame($success, $result->isSuccess());
        self::assertCount(2, MercureCurlScript::$requests);
        self::assertSame(str_ends_with($url, '/') ? rtrim($url, '/') : $url . '/', MercureCurlScript::$requests[1][CURLOPT_URL]);
        self::assertSame(MercureCurlScript::$requests[0][CURLOPT_POSTFIELDS], MercureCurlScript::$requests[1][CURLOPT_POSTFIELDS]);
        self::assertSame(MercureCurlScript::$handles[0], MercureCurlScript::$handles[1]);
    }

    /** @return iterable<string, array{string, int, string|false, string, int, bool}> */
    public static function retryCases(): iterable
    {
        yield '404 adds slash' => ['http://127.0.0.1/hub', 404, 'ok', '', 200, true];
        yield '405 removes slash' => ['http://127.0.0.1/hub/', 405, 'ok', '', 399, true];
        yield '400 retry fails' => ['http://127.0.0.1/hub', 404, 'rejected', '', 400, false];
        yield 'transport failure' => ['http://127.0.0.1/hub', 405, false, '', 0, false];
        yield 'error with body' => ['http://127.0.0.1/hub', 404, 'partial', 'reset', 200, false];
    }

    public function testHttp400FailsWithoutSlashRetry(): void
    {
        MercureCurlScript::$responses = [['body' => 'denied', 'error' => '', 'code' => 400]];
        self::assertTrue($this->transport()->publish([MercureTopics::tasks()], $this->event())->isFailure());
        self::assertCount(1, MercureCurlScript::$requests);
    }

    /** Cooldown expiry permits a probe and restarts the full failure threshold. */
    public function testCircuitOpensAtThresholdAndRecoversAtCooldownBoundary(): void
    {
        $this->clock->now = 1_000.0;
        $transport = $this->transport();
        for ($i = 0; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        }
        self::assertCount(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD, MercureCurlScript::$requests);
        $this->clock->now += SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS - 0.01;
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isNoOp());
        self::assertCount(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD, MercureCurlScript::$requests);
        $this->clock->now = 1_000.0 + SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS;
        self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        self::assertCount(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD + 2, MercureCurlScript::$requests);
        for ($i = 2; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        }
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isNoOp());
    }

    /** Clock steps leave the circuit cooldown governed by elapsed time. */
    public function testWallClockStepsDoNotEndOrExtendTheCircuitCooldown(): void
    {
        MercureCurlScript::$now = 1_000.0;
        $transport = $this->transport();
        for ($i = 0; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        }
        MercureCurlScript::$now = 100_000.0;
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isNoOp());
        MercureCurlScript::$now = -100_000.0;
        $this->clock->advance(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS);
        self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        self::assertCount(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD + 1, MercureCurlScript::$requests);
    }

    /** Healthy HTTP replies restart failure counting even when the hub rejects delivery. */
    #[DataProvider('healthyResponses')]
    public function testHttpResponseResetsConnectivityFailures(int $code, bool $retry): void
    {
        $transport = $this->transport();
        for ($i = 1; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        }
        MercureCurlScript::$responses = [['body' => 'response', 'error' => '', 'code' => $code]];
        if ($retry) {
            MercureCurlScript::$responses[] = ['body' => 'accepted', 'error' => '', 'code' => 200];
        }
        $result = $transport->publish([MercureTopics::tasks()], $this->event());
        self::assertSame($code < 400 || $retry, $result->isSuccess());
        for ($i = 0; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            self::assertFailed($transport->publish([MercureTopics::tasks()], $this->event()));
        }
        self::assertTrue($transport->publish([MercureTopics::tasks()], $this->event())->isNoOp());
        self::assertCount(2 * SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD + ($retry ? 1 : 0), MercureCurlScript::$requests);
        self::assertCount(1, array_unique(array_map(static fn(\CurlHandle $handle): int => spl_object_id($handle), MercureCurlScript::$handles)));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function healthyResponses(): iterable
    {
        yield 'success' => [200, false];
        yield 'rejection' => [500, false];
        yield 'slash retry' => [404, true];
    }

    /**
     * The server's own hub refusing a connection is a start or a stop, and logs at debug,
     * while a remote hub's refusal and a loopback timeout stay warnings.
     */
    #[DataProvider('refusals')]
    public function testOnlyTheOwnHubRefusingIsQuiet(string $url, int $errno, LogLevel $level): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with($level, self::stringContains('cURL publish failure'));
        MercureCurlScript::$responses = [['body' => false, 'error' => 'Could not connect to server', 'code' => 0, 'errno' => $errno]];

        $result = (new MercureTransport($this->clock, new MercureSettings($url, 'token', 'key', true), $logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null))))
            ->publish([MercureTopics::events()], $this->event());

        self::assertTrue($result->isFailure());
        self::assertSame($level, $result->getLogLevel());
    }

    /** @return iterable<string, array{string, int, LogLevel}> */
    public static function refusals(): iterable
    {
        yield 'own hub refuses' => ['http://127.0.0.1:7676/.well-known/mercure', CURLE_COULDNT_CONNECT, LogLevel::Debug];
        yield 'own hub over IPv6 refuses' => ['http://[::1]:7676/.well-known/mercure', CURLE_COULDNT_CONNECT, LogLevel::Debug];
        yield 'own hub times out' => ['http://127.0.0.1:7676/.well-known/mercure', CURLE_OPERATION_TIMEDOUT, LogLevel::Warning];
        yield 'remote hub refuses' => ['https://hub.example.net/.well-known/mercure', CURLE_COULDNT_CONNECT, LogLevel::Warning];
    }

    /**
     * The background runner sends several updates in the moment before the server of a start listens.
     * They opened the circuit, which wrote a warning and dropped the live updates of the next 30 seconds.
     */
    public function testAnOwnHubThatIsStillStartingLeavesTheCircuitClosed(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $transport = new MercureTransport($this->clock, new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', 'token', 'key', true), $logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));
        for ($i = 0; $i < 2 * SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            MercureCurlScript::$responses = [['body' => false, 'error' => 'refused', 'code' => 0, 'errno' => CURLE_COULDNT_CONNECT]];
            self::assertTrue($transport->publish([MercureTopics::events()], $this->event())->isFailure());
        }

        $this->clock->advance(1.0);
        MercureCurlScript::$responses = [['body' => 'accepted', 'error' => '', 'code' => 200]];
        self::assertTrue($transport->publish([MercureTopics::events()], $this->event())->isSuccess(), 'The first update after the start goes out.');
    }

    /** An own hub that stays down still opens the circuit, which warns. */
    public function testAnOwnHubThatStaysDownStillWarnsThroughTheCircuit(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('Circuit opened'));
        $transport = new MercureTransport($this->clock, new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', 'token', 'key', true), $logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));
        for ($i = 0; $i < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD; $i++) {
            if ($i === SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD - 1) {
                $this->clock->advance(SettingsRegistry::MERCURE_TRANSPORT_OWN_HUB_START_SECONDS);
            }
            MercureCurlScript::$responses = [['body' => false, 'error' => 'refused', 'code' => 0, 'errno' => CURLE_COULDNT_CONNECT]];
            self::assertSame(LogLevel::Debug, $transport->publish([MercureTopics::events()], $this->event())->getLogLevel());
        }
    }

    /**
     * Another program holding the hub's port on this computer, as it can while the Server
     * restarts, gets neither the signed token nor the update. The transfer stops after the
     * connect, and the failure says why.
     */
    public function testNothingIsSentWhenAnotherProgramHoldsTheHubPort(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(LogLevel::Warning, self::stringContains('Another program holds port 7676'));
        $transport = new MercureTransport($this->clock, new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', 'token', 'key', true), $logger, new ServerPortCheck(new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::OTHER_PROGRAM)), static fn(mixed $_handle): bool => true));
        MercureCurlScript::$responses = [['body' => 'accepted', 'error' => '', 'code' => 200, 'connect' => ['127.0.0.1', 7676, 50000]]];

        $result = $transport->publish([MercureTopics::events()], $this->event());

        self::assertTrue($result->isFailure());
        self::assertSame(CURLE_ABORTED_BY_CALLBACK, MercureCurlScript::$last['errno'] ?? 0);
    }

    /** The Server holding its own port gets the publish, through the same check. */
    public function testThePublishGoesWhenTheServerHoldsTheHubPort(): void
    {
        $transport = new MercureTransport($this->clock, new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', 'token', 'key', true), $this->logger, new ServerPortCheck(new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::SERVER)), static fn(mixed $_handle): bool => true));
        MercureCurlScript::$responses = [['body' => 'accepted', 'error' => '', 'code' => 200, 'connect' => ['127.0.0.1', 7676, 50000]]];

        self::assertTrue($transport->publish([MercureTopics::events()], $this->event())->isSuccess());
    }

    /** A partial response cannot conceal a connection failure. */
    public function testBodyWithCurlErrorCountsAsConnectivityFailure(): void
    {
        MercureCurlScript::$responses = [['body' => 'partial', 'error' => 'reset', 'code' => 200]];
        self::assertTrue($this->transport()->publish([MercureTopics::tasks()], $this->event())->isFailure());
    }

    /** Batch profiling includes publishes that exit through a configuration guard. */
    public function testEarlyReturnStillRecordsPublishTiming(): void
    {
        PerfTrace::begin();
        self::assertTrue($this->transport()->publish([], $this->event())->isNoOp());
        self::assertStringContainsString('mercure_publish', implode("\n", PerfTrace::reportLines(1.0)));
    }

    public function testPublishNoOpsWhenDisabled(): void
    {
        $settings = new MercureSettings('http://localhost:7676/.well-known/mercure', null, 'key', false);
        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));

        /** @phpstan-ignore mercure.inlinePayload */
        $result = $transport->publish(['/test'], ['event_type' => 'test.event']);

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishNoOpsWhenHubUrlEmpty(): void
    {
        $settings = new MercureSettings('', null, 'key', true);
        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));

        /** @phpstan-ignore mercure.inlinePayload */
        $result = $transport->publish(['/test'], ['event_type' => 'test.event']);

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('Hub URL not configured', $result->getMessage());
    }

    public function testPublishNoOpsWhenNoJwtOrKey(): void
    {
        $settings = new MercureSettings('http://localhost:7676/.well-known/mercure', null, null, true);
        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));

        /** @phpstan-ignore mercure.inlinePayload */
        $result = $transport->publish(['/test'], ['event_type' => 'test.event']);

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('No JWT or publisher key', $result->getMessage());
    }

    public function testPublishNoOpsWhenHubUrlEmptyAndDisabled(): void
    {
        // disabled check happens first
        $settings = new MercureSettings('', null, null, false);
        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));

        /** @phpstan-ignore mercure.inlinePayload */
        $result = $transport->publish(['/test'], ['event_type' => 'test.event']);

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishNoOpsWithNoTopic(): void
    {
        // Every topic of a shared payload can be suppressed by its own presence gate, and
        // an update naming none of them would be a POST the hub delivers to nobody.
        $settings = new MercureSettings('http://localhost:7676/.well-known/mercure', null, 'key', true);
        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $this->logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));

        /** @phpstan-ignore mercure.inlinePayload */
        $result = $transport->publish([], ['event_type' => 'test.event']);

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('No topic', $result->getMessage());
    }
}
