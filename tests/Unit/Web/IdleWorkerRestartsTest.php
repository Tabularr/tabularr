<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Core\Diagnostics\WorkerActivity;
use App\Web\WebKernel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * When Idle Timeout passes with no page or action, each idle web worker restarts itself, so the
 * memory it holds goes back to the operating system, because Idle Memory Release says the memory
 * is released. The idle release asks the worker to restart once its answer is sent, the worker's
 * request loop ends after that request, and FrankenPHP starts the script again. The checks read
 * what the entry point does rather than run FrankenPHP, which no test here can start.
 */
final class IdleWorkerRestartsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The loop ends after the request the restart was asked in, and nothing else ends it early. */
    public function testTheWorkerLoopEndsAfterTheRequestThatAskedForARestart(): void
    {
        $entry = file_get_contents(self::ROOT . '/web/index.php');
        self::assertIsString($entry);

        self::assertMatchesRegularExpression(
            '/while \(frankenphp_handle_request\(\$workerHandler\)\) \{(?:\s*\/\/[^\n]*)*\s*if \(\$kernel->workerRestartAsked\(\)\) \{\s*break;\s*\}\s*\}/',
            $entry,
        );
        // The events the worker holds still land before its script ends.
        self::assertLessThan(strpos($entry, '$kernel->flushEventsBeforeExit();'), strpos($entry, '$kernel->workerRestartAsked()'));
    }

    /** The kernel reads the worker's own record, and a worker that has not booted never restarts. */
    public function testTheKernelAsksTheWorkersOwnRecord(): void
    {
        $method = new \ReflectionMethod(WebKernel::class, 'workerRestartAsked');
        $file = $method->getFileName();
        self::assertIsString($file);
        $body = implode('', array_slice((array) file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString('$this->booted &&', $body);
        self::assertStringContainsString('WorkerActivity::class)->restartAsked()', $body);
    }

    /**
     * A worker that restarted has served nothing, so it holds only what its start built, and the
     * next idle probe finds nothing to release rather than restart it again while Tabularr sits idle.
     */
    public function testARestartedWorkerIsNotRestartedAgainUntilItServesAPage(): void
    {
        $clock = new SettableMonotonicClock();
        $restarted = new WorkerActivity($clock);
        $clock->advance(3600.0);

        self::assertTrue($restarted->hasReleasedSinceLastRequest());
        self::assertFalse($restarted->restartAsked());

        $restarted->stampRequest();
        self::assertFalse($restarted->hasReleasedSinceLastRequest(), 'A page makes it releasable again.');
        $restarted->askRestart();
        self::assertTrue($restarted->restartAsked());
    }
}
