<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\MonotonicClock;
use App\Streaming\HlsIdleSessionDuty;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsSessionManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class HlsIdleSessionDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private float $now = 100.0;

    /** @var list<string> */
    private array $canceled = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('hls-idle');
    }

    /** A tab closed without its last message sends no more "still here" requests. */
    public function testASessionNoPlayerAskedForInFiveMinutesIsEndedAndRemoved(): void
    {
        $this->session('7_0_gone-1_snone_bfull', aliveAgo: SettingsRegistry::HLS_IDLE_SECONDS + 1);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(['7_0_gone-1_snone_bfull'], $this->canceled);
        self::assertDirectoryDoesNotExist($this->root . '/7_0_gone-1_snone_bfull');
    }

    /** A paused player still sends its request every minute, so its session stays. */
    public function testASessionWhosePlayerIsStillThereRunsOn(): void
    {
        $this->session('7_0_paused-1_snone_bfull', aliveAgo: SettingsRegistry::HLS_IDLE_SECONDS - 30, segmentsAgo: 3600);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([], $this->canceled);
        self::assertFileExists($this->root . '/7_0_paused-1_snone_bfull/seg_00000.ts');
    }

    /** A session started before the player sent "still here" requests goes by its newest file. */
    public function testASessionWithoutTheMarkerGoesByItsNewestFile(): void
    {
        $this->session('7_0_old-1_snone_bfull', aliveAgo: null, segmentsAgo: SettingsRegistry::HLS_IDLE_SECONDS + 1);
        $this->session('7_0_writing-1_snone_bfull', aliveAgo: null, segmentsAgo: 2);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(['7_0_old-1_snone_bfull'], $this->canceled);
        self::assertDirectoryDoesNotExist($this->root . '/7_0_old-1_snone_bfull');
        self::assertDirectoryExists($this->root . '/7_0_writing-1_snone_bfull');
    }

    /** The Transcode Directory can be a folder people use too, and a folder no session is named as is theirs. */
    public function testAFolderNoSessionIsNamedAsIsLeftAlone(): void
    {
        mkdir($this->root . '/Heat (1995)');
        touch($this->root . '/Heat (1995)/Heat.mkv', time() - 86_400);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([], $this->canceled);
        self::assertFileExists($this->root . '/Heat (1995)/Heat.mkv');
    }

    public function testItLooksAgainOnlyAfterItsInterval(): void
    {
        $duty = $this->duty();
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(SettingsRegistry::HLS_IDLE_CHECK_SECONDS, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp());

        $this->session('7_0_gone-1_snone_bfull', aliveAgo: SettingsRegistry::HLS_IDLE_SECONDS + 1);
        $this->now += SettingsRegistry::HLS_IDLE_CHECK_SECONDS;
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['7_0_gone-1_snone_bfull'], $this->canceled);
    }

    /** The player checks in once a minute, so five minutes leaves room for four missed requests. */
    public function testThePlayerChecksInWellWithinTheIdleTime(): void
    {
        self::assertGreaterThanOrEqual(4 * SettingsRegistry::HLS_ALIVE_SECONDS, SettingsRegistry::HLS_IDLE_SECONDS - SettingsRegistry::HLS_ALIVE_SECONDS);
    }

    private function session(string $name, ?int $aliveAgo, int $segmentsAgo = 3600): void
    {
        $directory = $this->root . '/' . $name;
        mkdir($directory);
        foreach (['.hls.lock', 'playlist.m3u8', 'seg_00000.ts'] as $file) {
            file_put_contents($directory . '/' . $file, 'x');
            touch($directory . '/' . $file, time() - $segmentsAgo);
        }
        if ($aliveAgo !== null) {
            touch($directory . '/' . HlsSessionManager::ALIVE_FILE, time() - $aliveAgo);
        }
        // A folder's own time moves when ffmpeg adds a segment, so it is as old as its newest one.
        touch($directory, time() - $segmentsAgo);
    }

    private function duty(): HlsIdleSessionDuty
    {
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->root);
        $supervisor = self::createStub(HlsProcessSupervisor::class);
        $supervisor->method('cancelSession')->willReturnCallback(function (string $directory): bool {
            $this->canceled[] = basename($directory);

            return true;
        });
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(fn(): float => $this->now);

        return new HlsIdleSessionDuty($config, $supervisor, new DirectoryTools(self::createStub(LoggerInterface::class)), $clock, new SpyLogger());
    }
}
