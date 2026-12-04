<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;

/**
 * The web entry point must start the background services without first asking
 * permission from an environment marker.
 *
 * This reads source text, which is normally a bad way to assert anything. But the
 * failure it fences is unreachable by any other means here. PHPStan does not analyse
 * `web/`, no unit test can boot a FrankenPHP worker, and the bug produced *no* error:
 * `web/index.php` gated the boot start on `FrankenPhpRuntime::workerHintPresent()`,
 * which reads `getenv('APP_FRANKENPHP_WORKER')`. Caddy's `env` directive populates the
 * request environment and a worker's boot pass has no request, so the marker was
 * declared in the deployed Caddyfile and still invisible. Measured on a production server
 * 2026-07-27: the service was restarted at 19:12 and the process logged nothing at all
 * until a curl arrived at 19:23. Eleven minutes with no scheduler, no queue drain and
 * no idle memory release, on a deployment that looked healthy from every angle.
 *
 * The gate also bought nothing. Both supervisors are container singletons that
 * self-throttle per instance, so in classic mode the per-request backstop in
 * {@see \App\Web\WebKernel::dispatchRequest()} is answered by the throttle. Silently,
 * these days. And the process still performs exactly one lease read.
 */
final class WebEntryPointBackgroundServicesTest extends TestCase
{
    private const string ENTRY_POINT = __DIR__ . '/../../../web/index.php';

    private function source(): string
    {
        $source = file_get_contents(self::ENTRY_POINT);
        self::assertIsString($source, 'web/index.php must be readable: ' . self::ENTRY_POINT);

        return $source;
    }

    public function testTheBootStartIsCalledUnconditionallyBeforeTheRequestLoop(): void
    {
        // Column 4 is the FrankenPHP branch's own level. I.e. not nested inside the
        // worker handler (column 12) and not inside any `if`. A call there runs on every
        // process that loads the extension, which is the entire point.
        self::assertMatchesRegularExpression(
            '/^ {4}\$startBackgroundServices\(\);$/m',
            $this->source(),
            'web/index.php must call $startBackgroundServices() unconditionally at the '
            . 'FrankenPHP branch level, before frankenphp_handle_request(). Without it a '
            . 'restarted worker deployment runs no scheduled work until HTTP traffic '
            . 'happens to arrive.',
        );
    }

    public function testTheWorkerEnvHintIsReportedAndNeverBranchedOn(): void
    {
        $source = $this->source();

        self::assertDoesNotMatchRegularExpression(
            '/\bif\s*\([^)]*workerHintPresent/',
            $source,
            'The worker env hint is not visible during a worker\'s boot pass — see '
            . 'FrankenPhpRuntime\'s docblock for the measurement. It may be reported, never '
            . 'branched on.',
        );

        // The original bug wore exactly this disguise: `$workerExpected =
        // FrankenPhpRuntime::workerHintPresent();` and then `if ($workerExpected)` further
        // down, which no search for the call inside an `if` would ever have found. Refusing
        // to let the answer be stored at all is what closes that hole.
        self::assertDoesNotMatchRegularExpression(
            '/=\s*(FrankenPhpRuntime::)?workerHintPresent\s*\(/',
            $source,
            'Do not capture the worker env hint into a variable here — that is how the '
            . 'branch came back last time. Call it inline where the value is reported.',
        );
    }

    public function testWorkerModeIsNotGuessedBeforeTheLoopEither(): void
    {
        $source = $this->source();

        // isWorkerMode() falls back to the same invisible hint until the loop has been
        // entered, so swapping one for the other reproduces the outage exactly.
        self::assertDoesNotMatchRegularExpression(
            '/\bif\s*\([^)]*isWorkerMode/',
            $source,
            'isWorkerMode() answers from the same env hint until the loop has been entered, '
            . 'so gating on it is the original bug under a new name.',
        );
        self::assertDoesNotMatchRegularExpression(
            '/=\s*(FrankenPhpRuntime::)?isWorkerMode\s*\(/',
            $source,
            'isWorkerMode() answers from the same env hint until the loop has been entered, '
            . 'so storing it here is the original bug under a new name.',
        );
    }
}
