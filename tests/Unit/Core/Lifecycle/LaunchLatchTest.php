<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\LaunchId;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Process\ProcessBootLatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One process of a launch wins a key, every later claim in that launch loses, and a new
 * launch wins it again. A run with no launch id claims every time.
 */
final class LaunchLatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        LaunchId::overrideForTests(null);
    }

    public function testTheFirstClaimOfALaunchWinsAndTheRestLose(): void
    {
        $latch = new LaunchLatch($this->createTemporaryDirectory('launch-latch') . '/latches');
        LaunchId::overrideForTests('launch-a');

        self::assertTrue($latch->claim('silent-media-paths /media/Movies'));
        self::assertFalse($latch->claim('silent-media-paths /media/Movies'));
        self::assertFalse((new LaunchLatch($this->directoryOf($latch)))->claim('silent-media-paths /media/Movies'), 'another process of the launch');
        self::assertTrue($latch->claim('silent-media-paths /media/Series'), 'each key has its own claim');

        LaunchId::overrideForTests('launch-b');
        self::assertTrue($latch->claim('silent-media-paths /media/Movies'), 'a new launch reports again');
    }

    public function testARunWithNoLaunchIdClaimsEveryTime(): void
    {
        $directory = $this->createTemporaryDirectory('launch-latch') . '/latches';
        $latch = new LaunchLatch($directory);
        LaunchId::overrideForTests('');

        self::assertTrue($latch->claim('key'));
        self::assertTrue($latch->claim('key'));
        self::assertDirectoryDoesNotExist($directory, 'nothing is written for an unknown launch');
    }

    /**
     * The launch work runs once for each launch: a worker that boots again in the same launch
     * skips it, a new launch runs it, and work that did not finish runs again at the next boot.
     */
    public function testWorkRunsOnceForEachLaunchAndAgainWhenItDidNotFinish(): void
    {
        $latch = new LaunchLatch($this->createTemporaryDirectory('launch-latch') . '/latches');
        $runs = 0;
        $work = static function () use (&$runs): bool {
            $runs++;

            return true;
        };
        LaunchId::overrideForTests('launch-a');

        self::assertTrue($latch->once('launch work', $work));
        self::assertFalse($latch->once('launch work', $work), 'a worker that boots again in the launch');
        self::assertFalse((new LaunchLatch($this->directoryOf($latch)))->once('launch work', $work), 'another process of the launch');
        self::assertSame(1, $runs);

        LaunchId::overrideForTests('launch-b');
        self::assertTrue($latch->once('launch work', $work), 'a new launch runs it');
        self::assertSame(2, $runs);

        LaunchId::overrideForTests('launch-c');
        self::assertTrue($latch->once('launch work', static function () use (&$runs): bool {
            $runs++;

            return false;
        }));
        self::assertTrue($latch->once('launch work', $work), 'work that did not finish runs again');
        self::assertFalse($latch->once('launch work', $work));
        self::assertSame(4, $runs);

        LaunchId::overrideForTests('');
        self::assertTrue($latch->once('launch work', $work));
        self::assertTrue($latch->once('launch work', $work), 'a run with no launch id runs it every time');
        self::assertSame(6, $runs);
    }

    /**
     * A worker that boots while another worker of the launch runs the work waits for it to end,
     * rather than serving a page before the work is done, and then skips it. The other worker is a
     * process of its own here, which holds the work for one second.
     */
    public function testAWorkerThatBootsDuringTheWorkWaitsForItAndSkipsIt(): void
    {
        $root = $this->createTemporaryDirectory('launch-latch');
        $directory = $root . '/latches';
        $started = $root . '/started';
        $script = $root . '/holder.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . '\App\Core\Lifecycle\LaunchId::overrideForTests("launch-a");'
            . '(new \App\Core\Lifecycle\LaunchLatch(' . var_export($directory, true) . '))->once("launch work", static function (): bool {'
            . 'file_put_contents(' . var_export($started, true) . ', "1"); usleep(1000000); return true; });');
        $holder = proc_open([PHP_BINARY, $script], [], $pipes);
        self::assertIsResource($holder);
        try {
            $deadline = microtime(true) + 20;
            while (!is_file($started) && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($started, 'the other worker began the work');

            LaunchId::overrideForTests('launch-a');
            $runs = 0;
            $begin = microtime(true);
            $ran = (new LaunchLatch($directory))->once('launch work', static function () use (&$runs): bool {
                $runs++;

                return true;
            });

            self::assertFalse($ran);
            self::assertSame(0, $runs);
            self::assertGreaterThan(0.5, microtime(true) - $begin, 'it waited for the other worker to finish');
        } finally {
            proc_close($holder);
        }
    }

    public function testTheBootLatchClaimsAnyIdentityOnce(): void
    {
        $latch = new ProcessBootLatch($this->createTemporaryDirectory('boot-latch') . '/marker');

        self::assertTrue($latch->claimAs('launch-a'));
        self::assertFalse($latch->claimAs('launch-a'));
        self::assertTrue($latch->claimAs('launch-b'));
        self::assertTrue($latch->claim(42), 'a pid is one more identity');
        self::assertFalse($latch->claim(42));
    }

    private function directoryOf(LaunchLatch $latch): string
    {
        $directory = (new \ReflectionProperty(LaunchLatch::class, 'directory'))->getValue($latch);
        self::assertIsString($directory);

        return $directory;
    }
}
