<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Streaming\HlsProcessSupervisor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\FakeHlsProcessSupervisor;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Holds cancellation and lock ownership without real detached processes. */
final class HlsProcessSupervisorMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testCanceledLaunchReleasesOnlyTheLockItAcquires(): void
    {
        $root = $this->createTemporaryDirectory('hls-canceled-lock');
        $path = $root . '/.hls.lock';
        file_put_contents($root . '/' . HlsProcessSupervisor::CANCELLATION_FILE, 'canceled');
        $supervisor = $this->supervisor();
        $supervisor->launchDetached(CommandLine::create('fake-ffmpeg'), $path);
        self::assertSame([], $supervisor->commands);
        self::assertFalse(is_resource($supervisor->lastLock));
        $lock = $supervisor->acquireSessionLock($path);
        self::assertIsResource($lock);
        try {
            $supervisor->launchDetached(CommandLine::create('fake-ffmpeg'), $path, $lock);
            self::assertSame([], $supervisor->commands);
            self::assertTrue(is_resource($lock));
        } finally {
            $supervisor->releaseSessionLock($lock);
        }
    }

    public function testCancellationDuringSpawnStopsTheNewPidAndLeavesNoAddressableEncoder(): void
    {
        $root = $this->createTemporaryDirectory('hls-cancel-spawn');
        $supervisor = $this->supervisor();
        $supervisor->duringSpawn = static function () use ($root): void {
            file_put_contents($root . '/' . HlsProcessSupervisor::CANCELLATION_FILE, 'canceled');
        };
        $supervisor->launchDetached(CommandLine::create('fake-ffmpeg'), $root . '/.hls.lock');
        self::assertCount(1, $supervisor->commands);
        self::assertSame([42], $supervisor->stopped);
        self::assertNull($supervisor->readPidFromLock($root . '/.hls.lock'));
        self::assertStringStartsWith('ts:', (string) file_get_contents($root . '/.hls.lock'));
        self::assertFalse(is_resource($supervisor->lastLock));
    }

    /** @return iterable<string, array{bool}> */
    public static function liveness(): iterable
    {
        yield 'alive' => [true];
        yield 'exited' => [false];
    }

    #[DataProvider('liveness')]
    public function testStopConsumesThePidAndKeepsABorrowedLockOpen(bool $running): void
    {
        $root = $this->createTemporaryDirectory('hls-stop-lock');
        $path = $root . '/.hls.lock';
        file_put_contents($path, HlsProcessSupervisor::lockText(new ProcessIdentity(42, FakeHlsProcessSupervisor::START_MARK)));
        $supervisor = $this->supervisor();
        $supervisor->running = $running;
        $lock = $supervisor->acquireSessionLock($path);
        self::assertIsResource($lock);
        try {
            self::assertSame($running, $supervisor->stopProcessFromLock($path, $lock));
            self::assertSame($running ? [42] : [], $supervisor->stopped);
            self::assertTrue(is_resource($lock));
            rewind($lock);
            self::assertStringStartsWith('stopped:', (string) stream_get_contents($lock));
        } finally {
            $supervisor->releaseSessionLock($lock);
        }
        $supervisor->releaseSessionLock(null);
    }

    private function supervisor(): FakeHlsProcessSupervisor
    {
        return new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
