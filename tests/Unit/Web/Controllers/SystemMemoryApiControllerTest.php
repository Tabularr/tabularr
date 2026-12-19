<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\AllocatorTrimGap;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Controllers\SystemMemoryApiController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The worker-side guard, which is the part of the auto-release that actually protects a
 * hot cache. The caller supplies a threshold and can be wrong about it. Presence has
 * sub-second zero-subscriber windows every time an EventSource reconnects. So these
 * tests pin the refusal cases as hard as the release case.
 */
#[AllowMockObjectsWithoutExpectations]
final class SystemMemoryApiControllerTest extends TestCase
{
    private SystemMemoryReleaserSpy $releaser;
    private SystemMemoryApiControllerFakeClock $clock;
    private WorkerActivity $activity;
    /** @var ApiAuthGuard&\PHPUnit\Framework\MockObject\MockObject */
    private ApiAuthGuard $guard;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->releaser = new SystemMemoryReleaserSpy();
        $this->clock = new SystemMemoryApiControllerFakeClock();
        $this->activity = new WorkerActivity($this->clock);
        $this->guard = $this->createMock(ApiAuthGuard::class);
        $this->logger = new SpyLogger();
    }

    private function controller(): SystemMemoryApiController
    {
        $reclaimer = new MemoryReclaimer(
            $this->releaser,
            // A proc root that does not exist, so readSelf() returns null: these tests
            // are about the decision, not the byte counts (MemoryReclaimerTest owns those).
            new ProcessMemoryReader(sys_get_temp_dir() . '/no-such-proc-' . bin2hex(random_bytes(4))),
            new class implements AllocatorTrimmer {
                public function trim(): ?bool
                {
                    return true;
                }

                public function gap(): ?AllocatorTrimGap
                {
                    return null;
                }
            },
        );

        return new SystemMemoryApiController(
            $this->guard,
            $reclaimer,
            $this->activity,
            new ByteFormatter(),
            $this->logger,
        );
    }

    private function allowAuth(): void
    {
        $token = new ApiToken(
            1,
            'internal',
            'tbr_internal',
            [ApiTokenService::SCOPE_SYSTEM_MEMORY],
            null,
            null,
            '',
            '',
        );
        $this->guard->method('authenticate')->willReturn(ApiAuthResult::success($token));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function releaseWith(array $body): array
    {
        $response = $this->controller()->release(new Request('POST', '/ui/system/memory/idle-release', [], [], $body));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        // Unwrapped deliberately rather than asserted against the flat shape: every
        // /api/v1/* response is the {ok, data, error} envelope, and a test that read the
        // top level would pass against a controller whose payload never arrives.
        self::assertIsArray($decoded['data'] ?? null);

        /** @var array<string, mixed> $data */
        $data = $decoded['data'];

        return $data;
    }

    public function testTheEndpointRequiresTheInternalScopeSpecifically(): void
    {
        // Not hasAnyScope: a token minted for task automation must not be able to drop
        // the web tier's caches.
        $refusal = ApiAuthResult::unauthenticated('no token');
        $this->guard->expects(self::once())
            ->method('authenticate')
            ->with(self::anything(), ApiTokenService::SCOPE_SYSTEM_MEMORY)
            ->willReturn($refusal);
        // The guard answers the refusal too, so the double has to as well. The status is
        // the whole of what this asserts: the endpoint refused and the releaser never ran.
        $this->guard->method('denyResponse')->willReturn(new Response('', $refusal->status));

        $response = $this->controller()->release(new Request('POST', '/ui/system/memory/idle-release'));

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse($this->releaser->called);
    }

    public function testAWorkerInsideTheIdleWindowRefusesWithoutTouchingTheCache(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(60.0);

        $payload = $this->releaseWith(['only_if_idle_seconds' => 1800]);

        self::assertFalse($payload['released']);
        self::assertSame('active', $payload['reason']);
        self::assertFalse($this->releaser->called, 'A busy worker must not even reach the releaser.');
    }

    public function testAWorkerPastTheIdleWindowReleases(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(1800.0);

        $payload = $this->releaseWith(['only_if_idle_seconds' => 1800]);

        self::assertTrue($payload['released']);
        self::assertSame('released', $payload['reason']);
        self::assertTrue($this->releaser->called);
        self::assertSame($this->activity->workerId(), $payload['worker_id']);
    }

    /**
     * Every worker is a thread of the one web server process, so the process's memory before and
     * after a release is the whole web server's, which the other workers releasing at the same
     * moment also move. The worker's line names its own PHP memory as its own and the process's
     * figures as the whole web server's, and the answer carries the worker's own figures.
     */
    public function testTheReleaseLineNamesTheWorkersOwnMemoryApartFromTheWholeWebServers(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(1800.0);

        $payload = $this->releaseWith(['only_if_idle_seconds' => 1800]);

        self::assertIsInt($payload['own_php_bytes_before']);
        self::assertIsInt($payload['own_php_bytes_after']);
        $lines = array_values(array_filter(
            array_map(static fn(array $entry): string => is_string($entry['message'] ?? null) ? $entry['message'] : '', $this->logger->entries),
            static fn(string $message): bool => str_starts_with($message, 'Idle release on worker'),
        ));
        self::assertCount(1, $lines);
        self::assertStringContainsString('its own PHP memory went from', $lines[0]);
        self::assertStringContainsString('The whole web server went from', $lines[0]);
        self::assertStringNotContainsString(': freed ', $lines[0], 'A worker never claims the whole process\'s change as its own.');
    }

    /**
     * Past the idle window, a worker in worker mode restarts once its answer is sent, so the memory
     * it holds goes back to the operating system. A release a person asked for keeps the worker.
     */
    public function testAnIdleReleaseInWorkerModeRestartsTheWorkerAndAPersonsReleaseDoesNot(): void
    {
        $this->allowAuth();
        \App\Core\Diagnostics\FrankenPhpRuntime::confirmWorkerMode();
        try {
            $this->activity->stampRequest();
            $asked = $this->releaseWith([]);
            self::assertTrue($asked['released']);
            self::assertFalse($asked['restarts']);
            self::assertFalse($this->activity->restartAsked());

            $this->activity->stampRequest();
            $this->clock->advance(1800.0);
            $idle = $this->releaseWith(['only_if_idle_seconds' => 1800]);
            self::assertTrue($idle['restarts']);
            self::assertTrue($this->activity->restartAsked());
        } finally {
            \App\Core\Diagnostics\FrankenPhpRuntime::resetConfirmationForTests();
        }
    }

    /** Without workers each request ends its process anyway, so nothing restarts. */
    public function testAnIdleReleaseWithoutWorkersRestartsNothing(): void
    {
        $this->allowAuth();
        \App\Core\Diagnostics\FrankenPhpRuntime::confirmClassicMode();
        try {
            $this->activity->stampRequest();
            $this->clock->advance(1800.0);

            self::assertFalse($this->releaseWith(['only_if_idle_seconds' => 1800])['restarts']);
            self::assertFalse($this->activity->restartAsked());
        } finally {
            \App\Core\Diagnostics\FrankenPhpRuntime::resetConfirmationForTests();
        }
    }

    public function testTheBoundaryIsInclusive(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(1799.0);

        self::assertFalse($this->releaseWith(['only_if_idle_seconds' => 1800])['released']);
    }

    public function testAnOmittedThresholdReleasesUnconditionally(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest(); // idle for zero seconds. As busy as it gets

        // Same semantics as the topbar button: a caller that supplies no threshold has
        // decided already, and this is what keeps the endpoint usable by hand.
        $payload = $this->releaseWith([]);

        self::assertTrue($payload['released']);
        self::assertTrue($this->releaser->called);
    }

    public function testASecondGuardedCallWithNoTrafficBetweenIsARefusal(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(1800.0);

        self::assertTrue($this->releaseWith(['only_if_idle_seconds' => 1800])['released']);
        $this->releaser->called = false;

        // The scheduler asks every 30 seconds all night; only the first ask does work.
        $second = $this->releaseWith(['only_if_idle_seconds' => 1800]);
        self::assertFalse($second['released']);
        self::assertSame('already-released', $second['reason']);
        self::assertFalse($this->releaser->called);
    }

    public function testTrafficAfterAReleaseMakesTheWorkerReleasableAgain(): void
    {
        $this->allowAuth();
        $this->clock->advance(1800.0);
        $this->releaseWith(['only_if_idle_seconds' => 1800]);

        $this->activity->stampRequest();      // somebody browsed. The cache refilled
        $this->clock->advance(1800.0);        // …and then went away again
        $this->releaser->called = false;

        self::assertTrue($this->releaseWith(['only_if_idle_seconds' => 1800])['released']);
    }

    public function testTheAlreadyReleasedDamperNeverBlocksAnUnconditionalCall(): void
    {
        $this->allowAuth();
        $this->clock->advance(1800.0);
        $this->releaseWith(['only_if_idle_seconds' => 1800]);
        $this->releaser->called = false;

        // A human clicking the button after an auto-release must still get a release.
        self::assertTrue($this->releaseWith([])['released']);
        self::assertTrue($this->releaser->called);
    }

    public function testReleasePayloadKeepsFractionalIdleTimeAndMemoryFields(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(1800.26);
        $payload = $this->releaseWith(['only_if_idle_seconds' => 1800]);

        self::assertSame(1800.3, $payload['idle_seconds']);
        self::assertSame(0, $payload['freed_bytes']);
        self::assertSame((new ByteFormatter())->format(0), $payload['freed']);
        self::assertNull($payload['before_bytes']);
        self::assertNull($payload['after_bytes']);
        self::assertTrue($payload['allocator_trimmed']);
    }

    public function testRefusalPayloadKeepsFractionalIdleTime(): void
    {
        $this->allowAuth();
        $this->activity->stampRequest();
        $this->clock->advance(60.26);
        $payload = $this->releaseWith(['only_if_idle_seconds' => 1800]);

        self::assertSame(60.3, $payload['idle_seconds']);
        self::assertSame('active', $payload['reason']);
        self::assertFalse($payload['released']);
        self::assertFalse($this->releaser->called);
    }

    public function testARequestedHoldKeepsTheWorkerBusyBeforeItAnswers(): void
    {
        // The fanout's only way to reach a second worker: a held worker cannot also
        // answer the probes its siblings were sent in the same instant. A refusal
        // otherwise costs about a millisecond, which is why sequential probing kept
        // landing on one worker of two on a production server.
        $this->allowAuth();

        $startedAt = hrtime(true);
        $this->releaseWith(['only_if_idle_seconds' => 1800, 'hold_ms' => 25]);
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        self::assertGreaterThanOrEqual(20.0, $elapsedMs);
    }

    public function testAnOutsizedHoldIsClampedRatherThanObeyed(): void
    {
        // The parameter parks a worker on purpose, so it is a way to occupy the pool.
        // the ceiling is what keeps a caller (or a typo) from doing it for a minute.
        $this->allowAuth();

        $startedAt = hrtime(true);
        $this->releaseWith(['only_if_idle_seconds' => 1800, 'hold_ms' => 60_000]);
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        self::assertLessThan(SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MAX_MS * 3, $elapsedMs);
    }

    public function testAnAbsentHoldIsNoHoldAtAll(): void
    {
        $this->allowAuth();

        $startedAt = hrtime(true);
        $this->releaseWith(['only_if_idle_seconds' => 1800]);
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        // Every other caller of this endpoint. The diagnostic curl, a future one.
        // must not pay for a mechanism only the fanout needs.
        self::assertLessThan(50.0, $elapsedMs);
    }
}

/** Records whether the release actually reached SQLite. */
final class SystemMemoryReleaserSpy implements SqliteMemoryReleaser
{
    public bool $called = false;

    public function releaseCachedMemory(): bool
    {
        $this->called = true;
        return true;
    }
}

/** Monotonic clock the test drives by hand. */
final class SystemMemoryApiControllerFakeClock implements MonotonicClock
{
    public function __construct(private float $t = 0.0) {}

    public function now(): float
    {
        return $this->t;
    }

    public function advance(float $seconds): void
    {
        $this->t += $seconds;
    }
}
