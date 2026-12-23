<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Auth\SystemApiTokenProvider;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\WebServerMemory;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Scheduling\IdleMemoryReleaser;
use App\Scheduling\IdleReleaseOutcome;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The outside half of the idle release: when it declines to act, and how it fans out
 * when it does.
 *
 * The decision is the idle window on the web tier's shared activity stamp. A subscribed
 * browser is not activity and does not stop a release; a request served a moment ago
 * does, whether or not anybody is subscribed.
 */
final class IdleMemoryReleaserTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    /** The port the server of this install serves, which its rendered Caddyfile names and config.json does not. */
    private const int SERVED_PORT = 7690;

    /** @var list<array{url: string, headers: array<array-key, mixed>, body: array<array-key, mixed>}> */
    private array $calls = [];

    /** @var list<int> One entry per concurrent round: how many probes it put in flight. */
    private array $rounds = [];

    /** @var list<array<string, mixed>> Scripted `data` payloads, consumed in order; the last repeats. */
    private array $responses = [];

    /** When true every probe comes back as a transport failure. The web tier is unreachable. */
    private bool $webTierIsDown = false;

    /** When true only the first probe of each round fails. The web tier is there, and busy. */
    private bool $oneProbeOfEachRoundFails = false;

    /** Shared by the presence cache and the releaser, so tests can expire both at once. */
    private IdleReleaseFakeClock $clock;

    /** Kept so tests can change the hub's answer between passes. */
    private IdleReleaseFakeProbe $probe;

    /** Path of the shared activity stamp; absent by default, meaning "never used". */
    private string $stampPath;

    /** Path of the claim code; absent by default, meaning the install is claimed. */
    private string $claimCodePath;

    /** The logger the releaser writes to, or null for one that answers nothing. */
    private ?LoggerInterface $logger = null;

    /** @var list<int|null> The web server's memory each reading returns, in order; the last repeats. */
    private array $webMemory = [300_000_000, 250_000_000];

    /** @var int Readings of the web server's memory taken so far. */
    private int $webReadings = 0;

    /** @var list<int> Every wait the releaser asked for, in microseconds, with the reading count at its start. */
    private array $sleeps = [];

    /** @var list<int> The reading count at the start of each wait. */
    private array $readingsAtSleep = [];

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('idlerel');
        $this->stampPath = $directory . '/idlerel.stamp';
        $this->claimCodePath = $directory . '/claim-code.txt';
        $this->calls = [];
        $this->rounds = [];
        $this->responses = [];
        $this->webTierIsDown = false;
        $this->oneProbeOfEachRoundFails = false;
        $this->clock = new IdleReleaseFakeClock();
        $this->pinTemporaryDataRoot();
        $caddyfile = AppDataRoot::caddyfilePath();
        if (!is_dir(dirname($caddyfile))) {
            mkdir(dirname($caddyfile), 0o777, true);
        }
        file_put_contents($caddyfile, "{
	admin off
}

:" . self::SERVED_PORT . " {
	root * /app/web
}
");
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
    }

    /** The web tier served a counted request this many seconds ago. */
    private function servedRequest(int $secondsAgo = 0): void
    {
        touch($this->stampPath, time() - $secondsAgo);
        clearstatcache(true, $this->stampPath);
    }

    /**
     * @param array<string, mixed> $settings db-store settings
     * @param array<string, mixed> $fileSettings config.json settings
     */
    private function releaser(
        ?bool $presenceAnswer,
        array $settings = [],
        array $fileSettings = [],
    ): IdleMemoryReleaser {
        $logger = $this->logger ?? self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        $settings += ['memory.auto_release_enabled' => true, 'memory.auto_release_idle_minutes' => 30];
        $fileSettings += ['server.worker_mode' => true, 'server.worker_count' => 2, 'server.port' => 7676];

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => Cast::toBool($settings[$key] ?? false),
        );
        $config->method('settingInt')->willReturnCallback(
            static fn(string $key): int => Cast::toInt($settings[$key] ?? 0),
        );
        $config->method('fileSettingBool')->willReturnCallback(
            static fn(string $key): bool => Cast::toBool($fileSettings[$key] ?? false),
        );
        $config->method('fileSettingInt')->willReturnCallback(
            static fn(string $key): int => Cast::toInt($fileSettings[$key] ?? 0),
        );

        // The presence gate is a real CachedMercurePresence over a scripted probe:
        // mocking the gate itself would test nothing about how failure is classified.
        $this->probe = new IdleReleaseFakeProbe($presenceAnswer);
        $presence = new CachedMercurePresence($this->probe, $this->clock, $resultHandler, $logger);

        $tokenProvider = self::createStub(SystemApiTokenProvider::class);
        $tokenProvider->method('memoryReleaseToken')->willReturn(Result::successWithString('tbr_internal'));

        $httpClient = self::createStub(HttpClient::class);
        // postConcurrent(), not post(): reaching a second worker is entirely a matter of
        // the probes being in flight together, so a test that let the releaser call
        // post() in a loop would be asserting against the shape that failed live.
        $httpClient->method('postConcurrent')->willReturnCallback(
            /**
             * @param array<int, string> $headers
             * @param array<string, mixed> $body
             * @return list<array{ok: bool, status: int, body: string, error: ?string, content_type: string}>
             */
            function (string $url, int $copies, array $headers = [], array $body = []): array {
                $this->rounds[] = $copies;

                $responses = [];
                for ($i = 0; $i < $copies; $i++) {
                    $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

                    if ($this->webTierIsDown || ($this->oneProbeOfEachRoundFails && $i === 0)) {
                        // The live shape of an unreachable web tier: the transfer times
                        // out with nothing received, so there is no status and no body.
                        $responses[] = [
                            'ok'           => false,
                            'status'       => 0,
                            'body'         => '',
                            'error'        => 'Operation timed out after 5001 milliseconds with 0 bytes received',
                            'content_type' => '',
                        ];
                        continue;
                    }

                    $index = min(count($this->calls) - 1, count($this->responses) - 1);
                    $data = $this->responses[$index] ?? ['released' => false, 'worker_id' => 'w', 'worker_mode' => true];

                    $responses[] = [
                        'ok'           => true,
                        'status'       => 200,
                        'body'         => (string) json_encode(['ok' => true, 'data' => $data, 'error' => null]),
                        'error'        => null,
                        'content_type' => 'application/json',
                    ];
                }

                return $responses;
            },
        );

        return new IdleMemoryReleaser(
            $config,
            $presence,
            $tokenProvider,
            $httpClient,
            // The real stamp over a temp path: the reading is a file mtime, and a double
            // would be asserting against a shape the scheduler never sees.
            new WebTierActivityStamp($this->stampPath, $this->clock),
            new ClaimCodeFile($this->claimCodePath),
            $this->clock,
            new ByteFormatter(),
            $this->webServerMemory(),
            $resultHandler,
            $logger,
            function (int $microseconds): void {
                $this->sleeps[] = $microseconds;
                $this->readingsAtSleep[] = $this->webReadings;
                $this->clock->advance($microseconds / 1_000_000);
            },
        );
    }

    /** A web server whose memory reads as {@see $webMemory} says, one value after another. */
    private function webServerMemory(): WebServerMemory
    {
        $memory = self::createStub(WebServerMemory::class);
        $memory->method('read')->willReturnCallback(function (): ?array {
            $bytes = $this->webMemory[min($this->webReadings, count($this->webMemory) - 1)];
            $this->webReadings++;

            return $bytes === null ? null : ['bytes' => $bytes, 'metric' => MemoryMetric::Pss];
        });

        return $memory;
    }

    /**
     * @param array{released?: bool, reason?: string, worker_id?: string, worker_mode?: bool, freed_bytes?: int} ...$payloads
     */
    private function scriptResponses(array ...$payloads): void
    {
        foreach ($payloads as $payload) {
            $this->responses[] = $payload + ['released' => true, 'worker_id' => 'w1', 'worker_mode' => true, 'freed_bytes' => 0];
        }
    }

    /**
     * The first pass of a runner whose server does not answer, which reports nothing because the
     * server may still be starting, and the stand-down after it.
     */
    private function passTheStart(IdleMemoryReleaser $releaser): void
    {
        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);
        $this->clock->advance((float) SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS);
    }

    /** @phpstan-impure */
    private function outcomeOf(IdleMemoryReleaser $releaser): IdleReleaseOutcome
    {
        $result = $releaser->releaseIfIdle();
        self::assertTrue($result->isSuccess(), 'Expected a success Result, got: ' . $result->getMessage());

        $outcome = $result->getValue();
        self::assertInstanceOf(IdleReleaseOutcome::class, $outcome);

        return $outcome;
    }

    public function testDisabledDoesNothingAtAllNotEvenAPresenceQuery(): void
    {
        $releaser = $this->releaser(presenceAnswer: false, settings: ['memory.auto_release_enabled' => false]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_DISABLED, $outcome->reason);
        self::assertSame([], $this->calls);
    }

    public function testAClassicDeploymentIsSkippedBeforeAnyNetworkCall(): void
    {
        // Nothing persists between requests there, so every call would be pure overhead.
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_mode' => false]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_NOT_WORKER_MODE, $outcome->reason);
        self::assertSame([], $this->calls);
    }

    /**
     * A data root no server of this install renders a Caddyfile into, such as a development data
     * root, asks nothing. Its config.json names the default port, 7676, which is the port of the
     * Tabularr installed on the same computer, whose workers are not this install's.
     */
    public function testADataRootNoServerOfThisInstallServesAsksNothing(): void
    {
        unlink(AppDataRoot::caddyfilePath());
        $releaser = $this->releaser(presenceAnswer: false);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_NO_SERVER, $outcome->reason);
        self::assertSame([], $this->calls);
    }

    /**
     * The claim gate redirects the probe to the claim page, which reads as a malformed body, so
     * a pass before the claim asks nothing and warns of nothing.
     */
    public function testAnUnclaimedInstallIsAskedNothingAndTheFirstPassAfterTheClaimReleases(): void
    {
        $claimCode = new ClaimCodeFile($this->claimCodePath);
        self::assertTrue($claimCode->mint()->isSuccess());
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::never())->method('warning');
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false);

        self::assertSame(IdleReleaseOutcome::REASON_UNCLAIMED, $this->outcomeOf($releaser)->reason);
        self::assertSame([], $this->calls);
        self::assertSame([], $this->probe->queriedTopics, 'Presence is not asked either.');

        self::assertTrue($claimCode->complete()->isSuccess());
        $outcome = $this->outcomeOf($releaser);
        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertSame(2, $outcome->workersReleased);
    }

    /** A claimed install whose web tier is down reports it once the pass that may meet a starting server is over. */
    public function testAWebTierThatIsDownIsStillReportedOnceTheInstallIsClaimed(): void
    {
        $claimCode = new ClaimCodeFile($this->claimCodePath);
        self::assertTrue($claimCode->mint()->isSuccess());
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false);
        self::assertSame(IdleReleaseOutcome::REASON_UNCLAIMED, $this->outcomeOf($releaser)->reason);
        self::assertTrue($claimCode->complete()->isSuccess());
        $this->passTheStart($releaser);

        $failure = $releaser->releaseIfIdle();

        self::assertTrue($failure->isFailure());
        self::assertSame('Could not reach the web tier to release idle memory.', $failure->getMessage());
    }

    /**
     * The change this class was rebuilt for. A tab left open on a dashboard subscribes to
     * the hub and serves no request, so it holds nothing and must not hold the memory.
     */
    public function testASubscribedBrowserThatIsIdleStillReleases(): void
    {
        $this->servedRequest(secondsAgo: 45 * 60);
        $this->scriptResponses(['worker_id' => 'w1', 'freed_bytes' => 400], ['worker_id' => 'w2', 'freed_bytes' => 600]);
        $releaser = $this->releaser(presenceAnswer: true, settings: ['memory.auto_release_idle_minutes' => 30]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertSame(2, $outcome->workersReleased);
    }

    /**
     * The other half of the same gate: nobody is subscribed, but somebody was using the
     * app a minute ago, so the caches are warm and the pass must not touch them.
     */
    public function testRecentActivityHoldsTheReleaseEvenWithNobodySubscribed(): void
    {
        $this->servedRequest(secondsAgo: 60);
        $releaser = $this->releaser(presenceAnswer: false, settings: ['memory.auto_release_idle_minutes' => 30]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_RECENT_ACTIVITY, $outcome->reason);
        self::assertSame([], $this->calls, 'a held pass must make no HTTP calls at all');
    }

    /** A hub that cannot answer no longer decides anything, so the pass goes ahead. */
    public function testAnUnreachableHubDoesNotHoldTheRelease(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: null);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertSame(2, $outcome->workersReleased);
    }

    public function testItProbesTheTopicEveryPageSubscribesTo(): void
    {
        $probe = new IdleReleaseFakeProbe(true);
        $logger = self::createStub(LoggerInterface::class);
        $presence = new CachedMercurePresence($probe, new IdleReleaseFakeClock(), new ResultHandler($logger), $logger);

        $presence->presenceOf(MercureTopics::mem(), \App\Realtime\Mercure\Presence\PresenceTopicClass::Browser);

        // /mem is in every page's subscribe list, so presence on it answers
        // "does anyone have the app open?". A page-specific topic would not.
        self::assertSame([MercureTopics::mem()], $probe->queriedTopics);
    }

    public function testItSendsTheConfiguredIdleWindowInSecondsWithTheBearerToken(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, settings: ['memory.auto_release_idle_minutes' => 45]);

        $this->outcomeOf($releaser);

        self::assertNotSame([], $this->calls);
        self::assertSame(45 * 60, $this->calls[0]['body']['only_if_idle_seconds']);
        self::assertContains('Authorization: Bearer tbr_internal', $this->calls[0]['headers']);
        self::assertSame('http://127.0.0.1:' . self::SERVED_PORT . '/ui/system/memory/idle-release', $this->calls[0]['url']);
    }

    public function testItStopsOnceEveryWorkerHasAnswered(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $outcome = $this->outcomeOf($releaser);

        self::assertCount(2, $this->calls);
        self::assertSame(2, $outcome->workersAsked);
        self::assertSame(2, $outcome->workersReleased);
    }

    public function testAWholeRoundGoesOutAtOnceRatherThanOneCallAtATime(): void
    {
        // The mechanism, pinned. A worker serves one request at a time, so probes that
        // overlap in time are the only thing that can reach a second worker; probes sent
        // one after another are all answered by whichever worker just went free. Live
        // 2026-07-27: 8 sequential probes per pass, all answered by the same worker of 2.
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->outcomeOf($releaser);

        self::assertSame([2], $this->rounds, 'One round, both probes in flight together.');
    }

    public function testEachProbeAsksItsWorkerToStayBusySoTheOthersLandElsewhere(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->outcomeOf($releaser);

        // Occupancy is what keeps the sibling probes off this worker: without it a
        // refusal costs about a millisecond and the pool can serve the whole round from
        // one worker before any other is considered.
        self::assertSame(SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MS, $this->calls[0]['body']['hold_ms']);
    }

    public function testASingleWorkerDeploymentIsNotAskedToWaitForNobody(): void
    {
        $this->scriptResponses(['worker_id' => 'w1']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 1]);

        $this->outcomeOf($releaser);

        self::assertArrayNotHasKey('hold_ms', $this->calls[0]['body']);
    }

    public function testARoundThatTurnsUpNobodyNewSettlesThePassInsteadOfProbingForever(): void
    {
        // The bug this fanout was rebuilt for: `server.worker_count` says 2, only one
        // worker can be reached, and requiring the config's number to be met meant the
        // drained damper never latched. Every 30-second tick re-ran the whole loop, for
        // hours, each probe writing a `last_used_at` row.
        $this->scriptResponses(['worker_id' => 'w1', 'released' => false, 'reason' => 'already-released']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(1, $outcome->workersAsked);
        self::assertSame([2, 2], $this->rounds, 'A second round confirms; a third would learn nothing.');

        $this->clock->advance(30.0);

        // The pool answered as fully as it can be made to answer, and every answer was a
        // drained one. So the next pass must ask nothing at all.
        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $this->outcomeOf($releaser)->reason);
        self::assertCount(4, $this->calls);
    }

    public function testTheProbeCountIsReportedAlongsideTheWorkerCount(): void
    {
        // "0 of 1 worker released" reads as "nothing to do"; the probe count next to it
        // is what makes a fanout stuck on one worker visible in the log.
        $this->scriptResponses(['worker_id' => 'w1', 'released' => false, 'reason' => 'already-released']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(4, $outcome->probes);
        self::assertSame(1, $outcome->workersAsked);
    }

    /**
     * The line gives the web server's memory before the release and after the restarts, read of
     * the whole process. Every worker is a thread of that one process, so each worker's answer
     * held the same drop, and adding the answers up wrote "the allocator trim freed 67.72 MB" on
     * a Debian 13 guest whose web server went from 304.89 MB to 271.04 MB.
     */
    public function testTheLineGivesTheWebServersMemoryBeforeTheReleaseAndAfterTheRestarts(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => true, 'freed_bytes' => 33_850_000, 'restarts' => true],
            ['worker_id' => 'w2', 'released' => true, 'freed_bytes' => 33_850_000, 'restarts' => true],
            ['worker_id' => 'n1', 'released' => false, 'reason' => 'active'],
            ['worker_id' => 'n2', 'released' => false, 'reason' => 'active'],
        );
        $this->webMemory = [334_000_000, 282_000_000];
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $result = $releaser->releaseIfIdle();

        $format = new ByteFormatter();
        self::assertSame(
            'Idle release: 2 of 2 workers released their caches, and 2 workers restart to give the rest back to the system, in 2 probes. '
            . 'The web server held ' . $format->format(334_000_000) . ' before the release and ' . $format->format(282_000_000) . ' after the restarts.',
            $result->getMessage(),
        );
        self::assertSame([334_000_000, 282_000_000], [$result->getValue()->webBytesBefore, $result->getValue()->webBytesAfter]);
        self::assertSame(2, $result->getValue()->workersRestarting);
        self::assertSame(2, $this->webReadings, 'The first reading is taken before the probes and the second once the workers are back.');
    }

    /**
     * The second reading waits until every worker that restarts answers again, because a worker
     * that is still starting holds less than it will once it serves. On a Debian 13 guest whose
     * restarted workers took 9 s to come back, a reading 5 s after the release wrote 229.11 MB,
     * while the server held 249.1 MB once they were back. A worker that answers is a new one,
     * because a restarted worker answers with an ID the release has not met.
     */
    public function testTheSecondReadingWaitsUntilTheWorkersThatRestartAnswerAgain(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => true, 'restarts' => true],
            ['worker_id' => 'w2', 'released' => true, 'restarts' => true],
            // The first round after the release meets only one of the restarted workers.
            ['worker_id' => 'n1', 'released' => false, 'reason' => 'active'],
            ['worker_id' => 'n1', 'released' => false, 'reason' => 'active'],
            ['worker_id' => 'n1', 'released' => false, 'reason' => 'active'],
            ['worker_id' => 'n2', 'released' => false, 'reason' => 'active'],
        );
        $this->webMemory = [300_000_000, 250_000_000];

        $outcome = $this->outcomeOf($this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]));

        self::assertSame([2, 2, 2], $this->rounds, 'One round releases, and two rounds wait until both new workers answer.');
        self::assertSame([1], $this->readingsAtSleep, 'Only the round that met one worker is followed by a pause, and nothing is read before both are back.');
        self::assertSame(2, $this->webReadings);
        self::assertSame(250_000_000, $outcome->webBytesAfter);
        foreach (array_slice($this->calls, 2) as $call) {
            self::assertSame(30 * 60, $call['body']['only_if_idle_seconds'] ?? null, 'A worker that is asked whether it is back is asked with the idle window, so a new worker refuses to release.');
        }
    }

    /**
     * A worker that does not come back within the wait leaves the second reading unknown, because a
     * reading taken while it starts says less than the server will hold.
     */
    public function testWorkersThatDoNotComeBackLeaveTheSecondReadingUnknown(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => true, 'restarts' => true],
            ['worker_id' => 'w2', 'released' => true, 'restarts' => true],
        );
        $this->webMemory = [300_000_000, 250_000_000];

        $result = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2])->releaseIfIdle();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $this->webReadings, 'No second reading is taken.');
        self::assertNull($result->getValue()->webBytesAfter);
        self::assertStringEndsWith('The web server\'s memory could not be read, so what the release gave back is not known.', $result->getMessage());
        self::assertLessThanOrEqual(
            SettingsRegistry::IDLE_RELEASE_RESTART_WAIT_SECONDS * 1_000_000,
            array_sum($this->sleeps),
            'The pauses together stay within the wait.',
        );
    }

    /** A release without a restart reads the web server again at once, and an unreadable server is named. */
    public function testAReleaseWithoutARestartWaitsForNothingAndAnUnreadableServerIsNamed(): void
    {
        $this->scriptResponses(['worker_id' => 'w1', 'released' => true], ['worker_id' => 'w2', 'released' => true]);
        $this->webMemory = [null];

        $result = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2])->releaseIfIdle();

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'Idle release: 2 of 2 workers released their caches, in 2 probes. The web server\'s memory could not be read, so what the release gave back is not known.',
            $result->getMessage(),
        );
        self::assertSame([], $this->sleeps);
    }

    /**
     * A pass that released or restarted a worker is written at info, where a person reading the
     * log sees that leaving the app alone gave its memory back. A pass whose workers had all
     * released already is the quiet state of an idle app and stays at debug.
     */
    public function testTheLineIsAtInfoWhenAWorkerReleasedAndAtDebugWhenNoneDid(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => true, 'freed_bytes' => 0, 'restarts' => true],
            ['worker_id' => 'w2', 'released' => false, 'reason' => 'already-released'],
        );
        $released = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2])->releaseIfIdle();
        self::assertTrue($released->isSuccess());
        self::assertSame(LogLevel::Info, $released->getLogLevel());

        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => false, 'reason' => 'already-released'],
            ['worker_id' => 'w2', 'released' => false, 'reason' => 'already-released'],
        );
        $quiet = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2])->releaseIfIdle();
        self::assertTrue($quiet->isSuccess());
        self::assertSame(0, $quiet->getValue()->workersReleased);
        self::assertSame(LogLevel::Debug, $quiet->getLogLevel());
    }

    public function testAWorkerThatRefusesIsCountedAsAskedButNotAsReleased(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => true, 'freed_bytes' => 400],
            ['worker_id' => 'w2', 'released' => false, 'freed_bytes' => 0],
        );
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(2, $outcome->workersAsked);
        self::assertSame(1, $outcome->workersReleased);
    }

    public function testARuntimeThatReportsItselfNonWorkerEndsTheFanoutAfterOneRound(): void
    {
        // The backstop for a config.json that claims worker mode while the server was
        // actually started without it. There is no pool to cover. Each request is its
        // own process. So the round that heard it is the last one, and the pass counts
        // as settled: leaving it unsettled would put the fanout back on the wire every
        // 30 seconds against a deployment that can never have anything to release.
        $this->scriptResponses(['worker_id' => 'w1', 'worker_mode' => false]);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 4]);

        $this->outcomeOf($releaser);

        self::assertSame([4], $this->rounds);

        $this->clock->advance(30.0);
        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $this->outcomeOf($releaser)->reason);
        self::assertCount(4, $this->calls);
    }

    public function testOnceEveryWorkerIsDrainedTheNextPassSkipsTheFanoutEntirely(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $this->outcomeOf($releaser)->reason);

        $this->clock->advance(30.0);
        $outcome = $this->outcomeOf($releaser);

        // Without this, an idle night is ~2,800 30-second ticks, each fanning out to
        // every worker and each probe writing a `last_used_at` row. For an app whose
        // whole idle posture is supposed to be "quiet".
        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $outcome->reason);
        self::assertCount(2, $this->calls, 'The drained pass must make no HTTP calls at all.');
    }

    public function testAnActiveRefusalKeepsTheNextPassProbing(): void
    {
        $this->scriptResponses(
            ['worker_id' => 'w1', 'released' => false, 'reason' => 'already-released'],
            ['worker_id' => 'w2', 'released' => false, 'reason' => 'active'],
        );
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->outcomeOf($releaser);
        $callsAfterFirstPass = count($this->calls);

        $this->clock->advance(30.0);
        $outcome = $this->outcomeOf($releaser);

        // w2 refused because it is still inside its idle window. It becomes eligible
        // when that window elapses, and only the fanout coming back can catch it.
        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertGreaterThan($callsAfterFirstPass, count($this->calls));
    }

    /**
     * The damper's re-arm. Without it a worker refilled after the proof waits out
     * {@see SettingsRegistry::IDLE_RELEASE_REPROBE_SECONDS} before anybody asks again.
     */
    public function testANewerActivityStampRearmsADrainedPool(): void
    {
        $this->servedRequest(secondsAgo: 45 * 60);
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(
            presenceAnswer: false,
            settings: ['memory.auto_release_idle_minutes' => 30],
            fileSettings: ['server.worker_count' => 2],
        );

        $this->outcomeOf($releaser); // Drains the pool.
        $callsAfterDrain = count($this->calls);

        // Somebody browses, then leaves it alone again for longer than the window.
        $this->servedRequest(secondsAgo: 31 * 60);
        $this->clock->advance(30.0);
        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertGreaterThan($callsAfterDrain, count($this->calls));
    }

    /** A stamp no newer than the proof leaves the damper holding. */
    public function testAnUnchangedActivityStampLeavesTheDamperHolding(): void
    {
        $this->servedRequest(secondsAgo: 45 * 60);
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(
            presenceAnswer: false,
            settings: ['memory.auto_release_idle_minutes' => 30],
            fileSettings: ['server.worker_count' => 2],
        );

        $this->outcomeOf($releaser);
        $callsAfterDrain = count($this->calls);

        $this->clock->advance(30.0);

        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $this->outcomeOf($releaser)->reason);
        self::assertCount($callsAfterDrain, $this->calls);
    }

    public function testADrainedPoolIsReprobedOnceTheCeilingElapses(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->outcomeOf($releaser); // Drains the pool.

        // Webhook traffic (/api/v1/*) refills caches without ever showing in presence,
        // and a restarted web tier replaces the whole pool behind the scheduler's back
        // The ceiling bounds how long either can go unnoticed.
        $this->clock->advance((float) SettingsRegistry::IDLE_RELEASE_REPROBE_SECONDS);
        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertGreaterThan(2, count($this->calls));
    }

    /**
     * The background runner starts beside the web server, so its first pass meets a server that
     * does not listen yet. A warning then put rows on the Events page at an ordinary start.
     */
    public function testAServerThatIsStillStartingIsNoWarning(): void
    {
        $this->webTierIsDown = true;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $this->logger = $logger;
        $releaser = $this->releaser(presenceAnswer: false);

        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);
        self::assertNotSame([], $this->calls, 'The pass asked the server.');
    }

    /** A server that is still silent once the stand-down is over is down, and says so. */
    public function testAServerThatStaysSilentAfterTheFirstPassIsReported(): void
    {
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false);
        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);

        $this->clock->advance((float) SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS);

        self::assertSame('Could not reach the web tier to release idle memory.', $releaser->releaseIfIdle()->getMessage());
    }

    public function testAWebTierThatAnsweredNothingStandsTheFanoutDownInsteadOfRetryingEveryTick(): void
    {
        // Live 2026-08-21: the web tier was unreachable from 18:15 to 18:27 and every
        // 30-second tick spent the whole timeout blocked in cURL and wrote five log
        // lines. For twelve minutes, to reclaim memory from an app that was not running.
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->passTheStart($releaser);
        $failure = $releaser->releaseIfIdle();
        self::assertTrue($failure->isFailure(), 'A failing pass of a server that was up still reports.');
        $callsAfterFailure = count($this->calls);
        self::assertGreaterThan(0, $callsAfterFailure);

        $this->clock->advance(30.0);
        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $outcome->reason);
        self::assertCount($callsAfterFailure, $this->calls, 'A stood-down pass makes no calls at all.');
    }

    public function testTheStandDownEndsOnceItsWindowElapses(): void
    {
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->passTheStart($releaser);
        $failure = $releaser->releaseIfIdle();
        self::assertTrue($failure->isFailure());
        $callsAfterFailure = count($this->calls);

        // A web tier that never comes back costs one blocked pass per window rather than
        // one per tick. And a restarted one is picked up within the same window.
        $this->clock->advance((float) SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS);
        $this->webTierIsDown = false;
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);

        $outcome = $this->outcomeOf($releaser);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $outcome->reason);
        self::assertGreaterThan($callsAfterFailure, count($this->calls));
    }

    public function testABrowserComingBackEndsTheStandDownEarly(): void
    {
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->passTheStart($releaser);
        $failure = $releaser->releaseIfIdle();
        self::assertTrue($failure->isFailure());
        $callsAfterFailure = count($this->calls);

        // A subscribed browser is a page the web tier just served: the tier is back, so
        // the stand-down ends and the very next pass goes on the wire.
        $this->webTierIsDown = false;
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $this->probe->answer = true;
        $this->clock->advance(5.0);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $this->outcomeOf($releaser)->reason);
        self::assertGreaterThan($callsAfterFailure, count($this->calls));
    }

    public function testAnUnreachableHubDoesNotShortenAStandDownARealOutageEarned(): void
    {
        $this->webTierIsDown = true;
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $this->passTheStart($releaser);
        $failure = $releaser->releaseIfIdle();
        self::assertTrue($failure->isFailure());
        $callsAfterFailure = count($this->calls);

        // Presence going Unknown is the hub failing to answer, which says nothing at all
        // about whether the PHP side is back. Unlike Present it is not evidence of a
        // served request, so it must not put the fanout back on the wire.
        $this->probe->answer = null;
        $this->clock->advance(5.0);
        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);

        $this->probe->answer = false;
        $this->clock->advance(5.0);

        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);
        self::assertCount($callsAfterFailure, $this->calls);
    }

    public function testAPassWhereOneProbeAnsweredIsNotAnUnreachableWebTier(): void
    {
        // Half a round failing means the web tier is there and busy, not gone. Standing
        // down on that would silence the fanout against a pool that still has memory to
        // give back, which is the whole job. So the test is "nobody answered", not
        // "something failed".
        $this->oneProbeOfEachRoundFails = true;
        $this->scriptResponses(['worker_id' => 'w1', 'released' => true, 'freed_bytes' => 400]);
        $releaser = $this->releaser(presenceAnswer: false, fileSettings: ['server.worker_count' => 2]);

        $outcome = $this->outcomeOf($releaser);
        self::assertSame(1, $outcome->errors);
        self::assertSame(1, $outcome->workersReleased);
        $callsAfterPass = count($this->calls);

        $this->clock->advance(30.0);

        self::assertSame(IdleReleaseOutcome::REASON_FANNED_OUT, $this->outcomeOf($releaser)->reason);
        self::assertGreaterThan($callsAfterPass, count($this->calls));
    }
    /** Verifies elapsed-time backoffs with a nonzero monotonic clock. */
    public function testDrainAndOutageBackoffsUseElapsedTimeFromANonzeroClock(): void
    {
        $this->clock->advance(100000.0);
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(false);
        $this->outcomeOf($releaser);
        $this->clock->advance(30.0);
        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $this->outcomeOf($releaser)->reason);
        $this->webTierIsDown = true;
        $releaser = $this->releaser(false);
        $this->passTheStart($releaser);
        self::assertTrue($releaser->releaseIfIdle()->isFailure());
        $this->clock->advance(30.0);
        self::assertSame(IdleReleaseOutcome::REASON_UNREACHABLE, $this->outcomeOf($releaser)->reason);
    }

    /** Verifies missing-field defaults in worker release responses. */
    public function testMissingPayloadFieldsDoNotInventReleasedMemory(): void
    {
        $this->responses = [['worker_id' => 'w1'], ['worker_id' => 'w2', 'released' => true]];
        $outcome = $this->outcomeOf($this->releaser(false));
        self::assertSame([2, 1, 0], [$outcome->workersAsked, $outcome->workersReleased, $outcome->errors]);
    }

    /** Verifies one worker probe when the configured count is zero. */
    public function testWorkerCountClampsToOneProbe(): void
    {
        $this->scriptResponses(['worker_id' => 'w1']);
        $outcome = $this->outcomeOf($this->releaser(false, fileSettings: ['server.worker_count' => 0]));
        self::assertSame(1, $outcome->workersAsked);
        self::assertSame([1], $this->rounds);
    }

    /** Verifies that later active answers preserve an earlier drain proof. */
    public function testALaterActiveAnswerDoesNotEraseAnEarlierDrainProof(): void
    {
        $this->scriptResponses(['worker_id' => 'w1'], ['worker_id' => 'w1', 'released' => false, 'reason' => 'recent-activity'], ['worker_id' => 'w2']);
        $releaser = $this->releaser(false);
        $this->outcomeOf($releaser);
        $this->clock->advance(30.0);
        self::assertSame(IdleReleaseOutcome::REASON_DRAINED, $this->outcomeOf($releaser)->reason);
    }

}

/** Presence probe answering yes / no / "could not tell" (null); mutable between passes. */
final class IdleReleaseFakeProbe implements MercurePresenceProbe
{
    public int $closed = 0;

    public function closeConnection(): void
    {
        $this->closed++;
    }

    /** @var list<string> */
    public array $queriedTopics = [];

    public function __construct(public ?bool $answer) {}

    public function hasSubscribers(string $topic): Result
    {
        $this->queriedTopics[] = $topic;

        if ($this->answer === null) {
            return Result::runtimeFailure('hub unreachable')->withCategory('Test');
        }

        return Result::successWithBool($this->answer);
    }
}

/**
 * Monotonic clock the test drives by hand. Left at zero it freezes time (every presence
 * read inside one pass shares the cache window); advancing past the Browser presence
 * TTL (1 s) forces the next pass to re-query the hub.
 */
final class IdleReleaseFakeClock implements MonotonicClock
{
    private float $t = 0.0;

    public function now(): float
    {
        return $this->t;
    }

    public function advance(float $seconds): void
    {
        $this->t += $seconds;
    }
}
