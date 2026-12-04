<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;
use App\Streaming\HlsOutputDuty;
use App\Streaming\HlsProcessSupervisor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class HlsOutputDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private float $now = 100.0;

    private bool $running = true;

    private float $free = 1e12;

    /** @var list<string> */
    private array $canceled = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('hls-output');
    }

    public function testAStreamPastItsLimitIsStopped(): void
    {
        $this->session('big', limit: 1000, bytes: 1001);

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame(['big'], $this->canceled);
    }

    public function testAStreamWithinItsLimitRunsOn(): void
    {
        $this->session('small', limit: 5000, bytes: 1000);

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([], $this->canceled);
    }

    public function testAStreamOnANearlyFullDiskIsStopped(): void
    {
        $this->session('small', limit: 5000, bytes: 1000);
        $this->free = SettingsRegistry::HLS_MIN_FREE_BYTES - 1.0;

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame(['small'], $this->canceled);
    }

    public function testAFinishedStreamIsLeftAlone(): void
    {
        $this->session('done', limit: 1000, bytes: 5000);
        $this->running = false;

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([], $this->canceled);
    }

    /** A finished session keeps its pid, which another process may have by now. */
    public function testADirectoryNothingIsWrittenToIsLeftAlone(): void
    {
        $this->session('quiet', limit: 1000, bytes: 5000);
        foreach (['.hls.lock', HlsOutputDuty::LIMIT_FILE, 'seg_0.ts'] as $name) {
            touch($this->root . '/quiet/' . $name, time() - SettingsRegistry::HLS_OUTPUT_QUIET_SECONDS - 60);
        }

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([], $this->canceled);
    }

    public function testAFolderWithoutALockIsNotASession(): void
    {
        mkdir($this->root . '/other');
        file_put_contents($this->root . '/other/seg_0.ts', str_repeat('x', 5000));
        file_put_contents($this->root . '/other/' . HlsOutputDuty::LIMIT_FILE, '10');

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([], $this->canceled);
    }

    public function testItLooksAgainOnlyAfterItsInterval(): void
    {
        $duty = $this->duty();
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(SettingsRegistry::HLS_OUTPUT_CHECK_SECONDS, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp());

        $this->session('big', limit: 1000, bytes: 1001);
        $this->now += SettingsRegistry::HLS_OUTPUT_CHECK_SECONDS;
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['big'], $this->canceled);
    }

    public function testTheLimitFollowsTheVideoAndNeverFallsBelowItsFloor(): void
    {
        self::assertSame(SettingsRegistry::HLS_OUTPUT_MIN_LIMIT_BYTES, HlsOutputDuty::limitFor(0));
        self::assertSame(SettingsRegistry::HLS_OUTPUT_MIN_LIMIT_BYTES, HlsOutputDuty::limitFor(4_000_000));
        self::assertSame(120_000_000_000, HlsOutputDuty::limitFor(40_000_000_000));
    }

    private function session(string $name, int $limit, int $bytes): void
    {
        mkdir($this->root . '/' . $name);
        file_put_contents($this->root . '/' . $name . '/.hls.lock', 'pid:42');
        file_put_contents($this->root . '/' . $name . '/' . HlsOutputDuty::LIMIT_FILE, (string) $limit);
        file_put_contents($this->root . '/' . $name . '/seg_0.ts', str_repeat('x', $bytes));
    }

    private function duty(): HlsOutputDuty
    {
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->root);
        $supervisor = self::createStub(HlsProcessSupervisor::class);
        $supervisor->method('readPidFromLock')->willReturn(42);
        $supervisor->method('isPidRunning')->willReturnCallback(fn(): bool => $this->running);
        $supervisor->method('cancelSession')->willReturnCallback(function (string $directory): bool {
            $this->canceled[] = basename($directory);

            return true;
        });
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(fn(): float => $this->now);

        return new HlsOutputDuty($config, $supervisor, $clock, new ByteFormatter(), new SpyLogger(), fn(): float => $this->free);
    }
}
