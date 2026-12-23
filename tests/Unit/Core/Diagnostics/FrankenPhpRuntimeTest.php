<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\FrankenPhpRuntime;
use PHPUnit\Framework\TestCase;

/**
 * Worker-mode detection.
 *
 * The suite runs under the CLI SAPI, where `frankenphp_handle_request()` does not exist, so
 * the environment cases here all settle on `false`, which is the point: no environment value
 * alone can talk a non-FrankenPHP process into reporting itself as a worker pool.
 *
 * What PHPUnit cannot reproduce is the pair of facts this class exists for: that the function
 * *does* exist under classic FrankenPHP, and that the environment marker is *absent* on some
 * builds that really are running workers. Both were verified by running the real app under
 * FrankenPHP 1.12.6. The second by pointing {@see FrankenPhpRuntime::WORKER_ENV} and
 * {@see FrankenPhpRuntime::APP_WORKER_ENV} at names nothing sets and confirming that the
 * server still boots and serves, where the marker-only detector reproduced a large library's
 * "worker web/index.php has not reached frankenphp_handle_request()" exactly.
 */
final class FrankenPhpRuntimeTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $original = [];

    protected function setUp(): void
    {
        foreach ([FrankenPhpRuntime::WORKER_ENV, FrankenPhpRuntime::APP_WORKER_ENV] as $name) {
            $this->original[$name] = getenv($name);
        }
        FrankenPhpRuntime::resetConfirmationForTests();
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $name => $value) {
            if ($value === false) {
                putenv($name);
                continue;
            }
            putenv($name . '=' . $value);
        }
        FrankenPhpRuntime::resetConfirmationForTests();
    }

    public function testTheMarkerAloneIsNotEnough(): void
    {
        // An inherited or hand-set marker must not route a process into the worker loop when
        // the extension that serves it is absent. Calling frankenphp_handle_request() there
        // is a fatal, not a fallback.
        putenv(FrankenPhpRuntime::WORKER_ENV . '=1');
        putenv(FrankenPhpRuntime::APP_WORKER_ENV . '=1');

        self::assertFalse(FrankenPhpRuntime::isWorkerMode());
    }

    /**
     * The CLI, the built-in dev server and PHP-FPM all serve one request per process and must
     * take the direct-handler branch. This suite runs on the first of those.
     */
    public function testANonFrankenPhpSapiIsNeverWorkerMode(): void
    {
        self::assertFalse(FrankenPhpRuntime::extensionAvailable(), 'fixture assumption: CLI SAPI');
        self::assertFalse(FrankenPhpRuntime::isWorkerMode());
    }

    /**
     * The regression this class was rewritten for. A worker whose markers are missing is still
     * a worker, and the entry point finds that out by entering the loop; from that moment the
     * reported mode must follow the observation, not the (absent) marker.
     */
    public function testConfirmationOutranksAnAbsentMarker(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV);
        putenv(FrankenPhpRuntime::APP_WORKER_ENV);
        self::assertFalse(FrankenPhpRuntime::isWorkerMode(), 'no marker, no confirmation yet');

        FrankenPhpRuntime::confirmWorkerMode();

        self::assertTrue(
            FrankenPhpRuntime::isWorkerMode(),
            'Entering the worker loop is proof of worker mode; nothing may override it.',
        );
    }

    /**
     * The other direction, and the reason the banner can be written at boot: the loop
     * being REFUSED before anything was served is proof too, and it has to outrank a
     * marker the same way entering the loop does. Caddy's `env` populates the request
     * environment, so a classic FrankenPHP process really can see the hint.
     */
    public function testARefusedLoopOutranksAPresentMarker(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV . '=1');
        putenv(FrankenPhpRuntime::APP_WORKER_ENV . '=1');

        FrankenPhpRuntime::confirmClassicMode();

        self::assertFalse(FrankenPhpRuntime::isWorkerMode());
        self::assertTrue(FrankenPhpRuntime::modeObserved());
    }

    /**
     *  The window the startup banner is written inside. Under FrankenPHP the two
     * modes are indistinguishable until `frankenphp_handle_request()` is attempted,
     * and the attempt blocks until traffic arrives. So "not yet observed" is a state
     * the banner must be able to report rather than guess its way out of.
     */
    public function testTheModeIsUnobservedUntilTheLoopIsEitherEnteredOrRefused(): void
    {
        self::assertFalse(FrankenPhpRuntime::modeObserved(), 'nothing has been attempted yet');

        FrankenPhpRuntime::confirmWorkerMode();

        self::assertTrue(FrankenPhpRuntime::modeObserved());
    }

    public function testAnAbsentMarkerIsNotAHint(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV);
        putenv(FrankenPhpRuntime::APP_WORKER_ENV);

        self::assertFalse(FrankenPhpRuntime::workerHintPresent());
    }

    public function testAnEmptyMarkerIsTreatedAsAbsent(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV . '=');
        putenv(FrankenPhpRuntime::APP_WORKER_ENV . '=');

        self::assertFalse(FrankenPhpRuntime::workerHintPresent());
    }

    /**
     * Either marker is enough for the hint. FrankenPHP sets the first on the builds that set
     * it at all; the generated Caddyfile sets the second unconditionally, which is what makes
     * the boot-time background-service start independent of the FrankenPHP version.
     */
    public function testEitherMarkerSuppliesTheHint(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV . '=1');
        putenv(FrankenPhpRuntime::APP_WORKER_ENV);
        self::assertTrue(FrankenPhpRuntime::workerHintPresent(), "FrankenPHP's own marker");

        putenv(FrankenPhpRuntime::WORKER_ENV);
        putenv(FrankenPhpRuntime::APP_WORKER_ENV . '=1');
        self::assertTrue(FrankenPhpRuntime::workerHintPresent(), "the Caddyfile's marker");
    }

    /**
     * The hint is advisory. It must never be the thing that decides whether the entry point
     * attempts the loop, because a missing hint on a real worker takes the whole server down.
     * so the gate is the extension, which is present in both modes.
     */
    public function testTheLoopGateIsTheExtensionNotTheHint(): void
    {
        putenv(FrankenPhpRuntime::WORKER_ENV);
        putenv(FrankenPhpRuntime::APP_WORKER_ENV);

        self::assertFalse(FrankenPhpRuntime::workerHintPresent());
        self::assertSame(
            function_exists('frankenphp_handle_request'),
            FrankenPhpRuntime::extensionAvailable(),
            'extensionAvailable() must answer only "can this be called", regardless of markers.',
        );
    }
}
