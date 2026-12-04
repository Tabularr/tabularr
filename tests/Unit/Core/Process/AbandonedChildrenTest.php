<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use PHPUnit\Framework\TestCase;

final class AbandonedChildrenTest extends TestCase
{
    /** A child that ends when killed is closed within the grace, and nothing is held. */
    public function testAChildThatEndsWhenKilledIsClosedAtOnce(): void
    {
        $process = $this->spawn('sleep(30);');
        $started = hrtime(true);

        $ended = AbandonedChildren::end($process);

        self::assertSame(
            [true, true, 0],
            [$ended, (hrtime(true) - $started) / 1e9 < 2.0, AbandonedChildren::reap()],
        );
    }

    /**
     * A child held while it still runs is reaped once it ends, so it never stays a zombie. A
     * Windows child is released at once, because Windows keeps no zombie.
     */
    public function testAHeldChildIsReapedOnceItEnds(): void
    {
        // The child runs until the pipe to it closes, and the pipe from it ends when it does.
        $process = proc_open([PHP_BINARY, '-n', '-r', 'fgets(STDIN);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];

        AbandonedChildren::hold($process);
        $whileRunning = AbandonedChildren::reap();
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        // An ended process closes its pipes a moment before it reads as ended, and tells nobody.
        $deadline = hrtime(true) + 60_000_000_000;
        while (($afterItEnded = AbandonedChildren::reap()) > 0 && hrtime(true) < $deadline) {
            usleep(10_000);
        }

        $windows = HostPlatform::current() === HostPlatform::Windows;
        self::assertSame([$windows ? 0 : 1, 0], [$whileRunning, $afterItEnded]);
        if (HostPlatform::current() === HostPlatform::Linux) {
            self::assertFileDoesNotExist('/proc/' . $pid, 'A reaped child leaves no zombie entry.');
        }
    }

    /** @return resource */
    private function spawn(string $code)
    {
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [], $pipes);
        self::assertIsResource($process);

        return $process;
    }
}
