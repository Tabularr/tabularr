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
