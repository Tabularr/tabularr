<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\ResultHandler;
use App\Streaming\HlsProcessSupervisor;
use App\Tasks\Housekeeping\HlsSessionSweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The sweeper that collects HLS session directories no player is using.
 *
 * These leak because `/hls/stop` is the only thing that removes them, and a closed tab
 * never calls it. Deleting one is cheap to get wrong. The segments regenerate. But a
 * live transcode must still veto it, or a viewer loses their stream mid-playback.
 */
final class HlsSessionSweeperTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $hlsRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->hlsRoot = $this->createTemporaryDirectory('hlssweep');
    }

    protected function tearDown(): void
    {
        $this->removeDirectoryLinks();
        parent::tearDown();
    }

    public function testAnAbandonedSessionIsRemoved(): void
    {
        $session = $this->makeSession('317418_0_abc_snone_bfull', 3 * 86400);

        $result = $this->sweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertDirectoryDoesNotExist($session);
    }

    public function testSkippedSessionsDoNotPreventLaterExpiredSessionsFromBeingCounted(): void
    {
        $live = $this->makeSession('1_0_live_snone_bfull', 30 * 86400);
        file_put_contents($live . '/.hls.lock', 'held');
        $fresh = $this->makeSession('2_0_fresh_s3_bpreview', 5);
        $first = $this->makeSession('3_0_old_snone_bfull', 30 * 86400);
        $second = $this->makeSession('4_1_old-er_snone_bfull_vh264_1080', 30 * 86400);
        $supervisor = self::createStub(HlsProcessSupervisor::class);
        $supervisor->method('readPidFromLock')->willReturn(123);
        $supervisor->method('isPidRunning')->willReturn(true);
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->hlsRoot);
        $logger = self::createStub(LoggerInterface::class);

        $result = (new HlsSessionSweeper($config, $supervisor, new DirectoryTools($logger), $logger))->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
        self::assertDirectoryExists($live);
        self::assertDirectoryExists($fresh);
        self::assertDirectoryDoesNotExist($first);
        self::assertDirectoryDoesNotExist($second);
    }

    #[DataProvider('directoryLinkKinds')]
    public function testALinkedFolderOfASessionNameIsKept(string $kind): void
    {
        $target = $this->createTemporaryDirectory('linked');
        file_put_contents($target . '/Heat.mkv', 'x');
        touch($target . '/Heat.mkv', time() - 30 * 86400);
        touch($target, time() - 30 * 86400);
        $this->createDirectoryLink($kind, $target, $this->hlsRoot . '/5_0_abc_snone_bfull');

        self::assertSame(0, $this->sweeper()->run()->getValue());
        self::assertFileExists($target . '/Heat.mkv');
    }

    /** The folder can be one people use too, so a name no session has is not the app's. */
    public function testAFolderNoSessionIsNamedAsStaysAtAnyAge(): void
    {
        $kept = [$this->makeSession('Heat (1995)', 400 * 86400), $this->makeSession('1917', 400 * 86400), $this->makeSession('2_fast_2_furious', 400 * 86400)];

        self::assertSame(0, $this->sweeper()->run()->getValue());
        foreach ($kept as $folder) {
            self::assertFileExists($folder . '/segment-1.ts');
        }
    }

    /**
 * The veto. A paused stream still has ffmpeg holding the lock, and pulling its
 * segments out from under it is the one user-visible way this could go wrong.
 */
    public function testASessionWithALiveTranscodeSurvives(): void
    {
        $session = $this->makeSession('317418_0_abc_snone_bfull', 30 * 86400);
        // This process is certainly alive, which is what makes the veto real.
        file_put_contents($session . '/.hls.lock', 'pid:' . getmypid());
        $this->backdate($session, 30 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($session, 'A live ffmpeg must veto the sweep.');
    }

    /** A dead lock is not a live one. The process is gone, so the session is garbage. */
    public function testASessionWhoseLockNamesADeadProcessIsRemoved(): void
    {
        $session = $this->makeSession('317418_0_abc_snone_bfull', 3 * 86400);
        $this->writeDeadLock($session);
        $this->backdate($session, 3 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryDoesNotExist($session);
    }

    /** Someone watching right now has a session written seconds ago. */
    public function testARecentlyWrittenSessionIsKept(): void
    {
        $session = $this->makeSession('317418_0_abc_snone_bfull', 5);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($session);
    }

    /**
 * The age is taken from the DEEPEST entry. A session whose segments are being
 * rewritten in place can leave the directory's own mtime hours behind, and judging by
 * that alone would delete a stream someone is actively watching.
 */
    public function testAStaleLookingDirectoryWithFreshSegmentsIsKept(): void
    {
        $session = $this->makeSession('317418_0_abc_snone_bfull', 30 * 86400);
        $fresh = $session . '/segment-99.ts';
        file_put_contents($fresh, 'fresh');
        // The directory itself stays backdated; only the segment is current.
        touch($session, time() - 30 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($session, 'The newest mtime inside decides, not the directory stamp.');
    }

    /**
 * The REAL supervisor, not a double, because it owns the lock-file format. A stub returning a PID would have hidden that the file holds
 * `pid:<n>` rather than a bare number, and the sweeper would have read every lock as
 * empty in production while the test insisted it worked.
 */
    private function sweeper(): HlsSessionSweeper
    {
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->hlsRoot);

        return new HlsSessionSweeper(
            $config,
            new HlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class))),
            new DirectoryTools(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );
    }

    /** A PID that is certainly not running, in the lock's own `pid:<n>` format. */
    private function writeDeadLock(string $session): void
    {
        file_put_contents($session . '/.hls.lock', 'pid:' . NoSuchProcess::PID);
    }

    /**
 * Backdate a session AND everything in it.
 *
 * Called last, after every file is in place: creating a file updates its parent
 * directory's mtime, so backdating the directory first and then writing a lock into
 * it leaves the directory looking freshly touched. Which the sweeper correctly reads
 * as activity.
 */
    private function backdate(string $dir, int $ageSeconds): void
    {
        $when = time() - $ageSeconds;
        foreach ((array) glob($dir . '/{,.}*', GLOB_BRACE) as $path) {
            if (is_string($path) && is_file($path)) {
                touch($path, $when);
            }
        }
        touch($dir, $when);
    }

    private function makeSession(string $name, int $ageSeconds): string
    {
        $dir = $this->hlsRoot . '/' . $name;
        mkdir($dir, 0777, true);
        $segment = $dir . '/segment-1.ts';
        file_put_contents($segment, 'data');

        $when = time() - $ageSeconds;
        touch($segment, $when);
        touch($dir, $when);

        return $dir;
    }
}
