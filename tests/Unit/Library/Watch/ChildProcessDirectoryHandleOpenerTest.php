<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Process\PhpCliCommand;
use App\Library\Watch\ChildProcessDirectoryHandleOpener;
use App\Library\Watch\DirectoryHandleOpener;
use App\Library\Watch\Kernel32DirectoryChanges;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\SlowStartPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs the opener against real PHP children. Most cases replace the child's code with
 * prepared answers, so they run on every host, and the Windows cases run the real opener.
 */
final class ChildProcessDirectoryHandleOpenerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Each child waits before it exits, as the real one does, so its last line is not lost. */
    private const string LINGER = ' usleep(200000);';

    public function testAChildThatAnswersHandsOverEveryRootInOrder(): void
    {
        $opener = $this->opener('foreach (array_slice($argv, 2) as $i => $p) { echo 101 + $i, " 0\n"; }');

        self::assertTrue($opener->start(['C:/Media/A', 'C:/Media/B']));
        $answers = $this->collect($opener);

        self::assertSame([['handle' => 101, 'error' => 0], ['handle' => 102, 'error' => 0]], $answers);
        self::assertFalse($opener->isPending());
    }

    public function testTheChildIsToldWhichProcessReceivesTheHandles(): void
    {
        $opener = $this->opener('echo $argv[1], " 0\n";');

        $opener->start(['C:/Media/A']);

        self::assertSame([['handle' => getmypid(), 'error' => 0]], $this->collect($opener));
    }

    public function testARootTheChildCouldNotOpenCarriesItsWindowsError(): void
    {
        $opener = $this->opener('echo "-1 5\n", "102 0\n";');

        $opener->start(['//nas/media', 'C:/Media/B']);

        self::assertSame([['handle' => -1, 'error' => 5], ['handle' => 102, 'error' => 0]], $this->collect($opener));
    }

    public function testAChildThatEndsEarlyFailsTheRootsItNeverAnswered(): void
    {
        $opener = $this->opener('echo "101 0\n";');

        $opener->start(['C:/Media/A', 'C:/Media/B', 'C:/Media/C']);

        self::assertSame([
            ['handle' => 101, 'error' => 0],
            ['handle' => -1, 'error' => DirectoryHandleOpener::ENDED],
            ['handle' => -1, 'error' => DirectoryHandleOpener::ENDED],
        ], $this->collect($opener));
    }

    /** A child held on a silent share is ended at the patience bound, and nothing waits past it. */
    public function testAChildThatNeverAnswersIsEndedAtTheBound(): void
    {
        $opener = new ChildProcessDirectoryHandleOpener([PHP_BINARY], null, 'sleep(30);', 0.5);

        $opener->start(['//nas/media', 'C:/Media/B']);
        $startedAt = hrtime(true);
        self::assertSame([], $opener->answers(0.1), 'A pass inside the bound returns with nothing.');
        $answers = $this->collect($opener);
        $elapsed = (hrtime(true) - $startedAt) / 1e9;

        self::assertSame([
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_ANSWERED],
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_ANSWERED],
        ], $answers);
        self::assertLessThan(3.0, $elapsed, 'The child is ended at its bound rather than waited for.');
        self::assertFalse($opener->isPending());
    }

    /**
     * A start slower than the patience is not the roots' wait: the patience runs once the child
     * has started. With three busy processes per core the opener's PHP took over 10 s to start
     * for 64 of 240 children on 2026-11-12.
     */
    public function testAChildThatStartsSlowerThanThePatienceStillAnswers(): void
    {
        $opener = new ChildProcessDirectoryHandleOpener(
            SlowStartPhp::prefix(1.5),
            null,
            'foreach (array_slice($argv, 2) as $i => $p) { echo 101 + $i, " 0\n"; }' . self::LINGER,
            0.5,
        );

        $opener->start(['C:/Media/A', 'C:/Media/B']);

        self::assertSame([['handle' => 101, 'error' => 0], ['handle' => 102, 'error' => 0]], $this->collect($opener));
    }

    /** A child that does not start within its time to start fails every root as not started. */
    public function testAChildThatDoesNotStartInTimeFailsEveryRootAsNotStarted(): void
    {
        $opener = new ChildProcessDirectoryHandleOpener(SlowStartPhp::prefix(30.0), null, 'echo "101 0\n";', 10.0, 0.5);
        $startedAt = hrtime(true);

        $opener->start(['C:/Media/A', '//nas/media']);
        $answers = $this->collect($opener);

        self::assertSame([
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_STARTED],
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_STARTED],
        ], $answers);
        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertFalse($opener->isPending());
    }

    public function testAStopEndsAChildStillOpeningAndIsSafeTwice(): void
    {
        $opener = new ChildProcessDirectoryHandleOpener([PHP_BINARY], null, 'sleep(30);');
        $opener->start(['C:/Media/A']);

        $startedAt = hrtime(true);
        $opener->stop();
        $opener->stop();

        self::assertLessThan(1.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame([], $opener->answers(0.0));
    }

    /** Windows refuses to create a process whose program is missing, so nothing is pending. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnOpenerWhoseProgramIsMissingDoesNotStart(): void
    {
        $opener = new ChildProcessDirectoryHandleOpener([sys_get_temp_dir() . '\no-such-php-' . bin2hex(random_bytes(4)) . '.exe'], null);

        self::assertFalse(@$opener->start(['C:/Media/A']));
        self::assertFalse($opener->isPending());
        self::assertSame([], $opener->answers(0.0));
    }

    /** The real child opens a folder and duplicates its handle into this process. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheRealChildOpensAFolderAndReportsAMissingOne(): void
    {
        $binding = Kernel32DirectoryChanges::shared();
        if ($binding === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        $scratch = $this->createTemporaryDirectory('opener');
        $ini = php_ini_loaded_file();
        $opener = new ChildProcessDirectoryHandleOpener(PhpCliCommand::prefix(), is_string($ini) ? $ini : null);

        $opener->start([$scratch, $scratch . '/missing']);
        $answers = $this->collect($opener);

        self::assertCount(2, $answers);
        self::assertGreaterThan(0, $answers[0]['handle']);
        self::assertSame(0, $binding->arm($answers[0]['handle'], true), 'The handed-over handle can be watched.');
        $binding->close($answers[0]['handle']);
        self::assertSame(-1, $answers[1]['handle']);
        self::assertContains($answers[1]['error'], [2, 3], 'A missing folder is file or path not found.');
    }

    /**
     * The answers until the opener owes none, read the way the backend reads them, pass by pass.
     *
     * The opener has limits of its own for a child that does not start and for one that does not
     * answer, and it owes nothing once one of them has passed, so this loop needs none. One of
     * 15 seconds gave up on a child whose PHP a busy computer had not started yet.
     *
     * @return list<array{handle: int, error: int}>
     */
    private function collect(ChildProcessDirectoryHandleOpener $opener): array
    {
        $answers = [];
        while ($opener->isPending()) {
            $answers = [...$answers, ...$opener->answers(1.0)];
        }

        return $answers;
    }

    private function opener(string $script): ChildProcessDirectoryHandleOpener
    {
        return new ChildProcessDirectoryHandleOpener([PHP_BINARY], null, $script . self::LINGER);
    }
}
