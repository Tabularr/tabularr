<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ChildProcessPathAnswerProbe;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerChild;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\SlowStartPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The probe's child answers each path in turn, the caller hears every silence, and the
 * caller can stop asking at once and keeps no zombie.
 *
 * A test cannot hold a real mount, so a held path is the child's own script waiting on a
 * path whose name says so. The loop around it, the line count and the silences are the
 * production code's. The POSIX half needs `/bin/sh` and runs on the lab's Linux guests and
 * under WSL. The Windows half runs the PHP CLI child over its socket.
 */
final class ChildProcessPathAnswerProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Holds a path whose name contains "held" for `$HELD_SECONDS` seconds, then answers it. */
    private const string HOLDING_SCRIPT = 'for p do case "$p" in *held*) sleep "$HELD_SECONDS";; esac; test -d "$p"; echo; done';

    /** The Windows child's holding loop: a path containing "held" waits while `$marker` exists. */
    private const string WINDOWS_HOLDING_SCRIPT = 'foreach (array_slice($argv, 2) as $p) {'
        . ' if (str_contains($p, "held")) { while (is_file($marker)) { usleep(20000); clearstatcache(); } }'
        . ' fwrite(STDOUT, "\n"); }';

    #[RequiresOperatingSystemFamily('Linux')]
    public function testEveryPathAnswersAndNothingIsSilent(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        file_put_contents($root . '/file.mkv', 'x');
        $silences = [];

        $unanswered = (new ChildProcessPathAnswerProbe())->await(
            [$root, $root . '/missing', $root . '/file.mkv', '-n'],
            0.5,
            static function (string $path, float $silent) use (&$silences): bool {
                $silences[] = $path;

                return true;
            },
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertSame([], $silences);
    }

    /**
     * A directory is opened as well as stated, because NFS answers a stat from its cache and
     * an open from the server. A named pipe is not opened, because that waits for a writer.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testANamedPipeIsAnsweredWithoutBeingOpened(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        self::assertTrue(posix_mkfifo($root . '/pipe', 0600));

        $unanswered = (new ChildProcessPathAnswerProbe())->await(
            [$root . '/pipe', $root],
            1.0,
            static fn(string $path, float $silent): bool => false,
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertStringContainsString('true < "$p"', ChildProcessPathAnswerProbe::SCRIPT);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAHeldPathIsReportedEachPatienceAndThePathsAfterItAreStillAsked(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $silences = [];
        $startedAt = hrtime(true);

        $unanswered = $this->holding(1.2)->await(
            [$root, $root . '/held', $root],
            0.3,
            static function (string $path, float $silent) use (&$silences): bool {
                $silences[] = [$path, $silent];

                return true;
            },
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertGreaterThanOrEqual(1.2, (hrtime(true) - $startedAt) / 1e9);
        self::assertGreaterThanOrEqual(3, count($silences));
        foreach ($silences as $index => [$path, $silent]) {
            self::assertSame($root . '/held', $path);
            self::assertGreaterThanOrEqual(0.3 * ($index + 1), $silent);
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testStoppingGivesUpAtOnceAndReturnsThePathsNotAnswered(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $startedAt = hrtime(true);

        $unanswered = $this->holding(30)->await(
            [$root, $root . '/held', $root . '/after'],
            0.2,
            static fn(string $path, float $silent): bool => false,
        )->unanswered;

        self::assertSame([$root . '/held', $root . '/after'], $unanswered);
        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9, 'the caller is not held by the child it stopped');
    }

    /**
     * A process that gives up at its boot lives on, so a child it killed and did not reap
     * would stay a zombie for its life, one per process started during a silence.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testStoppingReapsTheChildSoNoZombieIsLeft(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $before = $this->zombieChildren();

        $this->holding(30)->await([$root . '/held'], 0.2, static fn(string $path, float $silent): bool => false);

        self::assertSame($before, $this->zombieChildren());
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAShellThatCannotStartLeavesEveryPathToTheCaller(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');

        $unanswered = (new ChildProcessPathAnswerProbe(PathAnswerChild::posix('/nonexistent/sh')))->await(
            [$root],
            0.2,
            static fn(string $path, float $silent): bool => false,
        )->unanswered;

        self::assertSame([], $unanswered);
    }

    public function testNoPathsSpawnNothingAndAnswerNothing(): void
    {
        $called = false;

        $unanswered = (new ChildProcessPathAnswerProbe(PathAnswerChild::posix('/nonexistent/sh')))->await(
            [],
            0.2,
            static function () use (&$called): bool {
                $called = true;

                return false;
            },
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertFalse($called);
    }

    /** The in-process probe leaves every path to the caller and never reports a silence. */
    public function testTheInProcessProbeNeverReportsASilence(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');

        $unanswered = (new InProcessPathAnswerProbe())->await(
            [$root, $root . '/missing'],
            0.0,
            static fn(): bool => self::fail('the in-process probe cannot hear a silence'),
        )->unanswered;

        self::assertSame([], $unanswered);
    }

    /** The Windows child reports a held share each patience over its socket and asks the paths after it. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsChildReportsAHeldShareEachPatience(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $marker = $root . '/hold';
        touch($marker);
        $paths = ['//nas/media/Movies', '//nas/media/held', '//nas/media/Music'];
        $silences = [];
        $releasedAt = null;

        $unanswered = $this->windowsHolding($marker)->await(
            $paths,
            0.3,
            static function (string $path, float $silent) use (&$silences, &$releasedAt, $marker): bool {
                $silences[] = $path;
                if ($path === '//nas/media/held' && $silent >= 0.9 && $releasedAt === null) {
                    unlink($marker);
                    $releasedAt = hrtime(true);
                }

                return true;
            },
        )->unanswered;

        // The hold ends at the held share's third report. A child scheduled late under a full
        // parallel suite adds reports for the path it is on, before or after the hold, and its
        // start counts against the first share.
        $order = array_map(static fn(string $path): int => (int) array_search($path, $paths, true), $silences);
        $asked = $order;
        sort($asked);
        self::assertSame([], $unanswered);
        self::assertGreaterThanOrEqual(3, array_count_values($silences)['//nas/media/held'] ?? 0);
        self::assertSame($asked, $order, 'each report names the path being asked, in order');
        self::assertIsInt($releasedAt);
        self::assertLessThan(5.0, (hrtime(true) - $releasedAt) / 1e9, 'the caller returns once the held share answers');
    }

    /** A local path is left to the caller, so a library on a local disk starts no child. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsChildIsNotAskedAboutALocalPath(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        touch($root . '/hold');
        $startedAt = hrtime(true);

        $unanswered = $this->windowsHolding($root . '/hold')->await(
            ['C:/media/held', $root . '/held', '\\\\?\\C:\\media\\held'],
            0.2,
            static fn(string $path, float $silent): bool => self::fail('a local path was asked: ' . $path),
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertLessThan(1.0, (hrtime(true) - $startedAt) / 1e9);
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsChildGivesUpAtOnceAndReturnsTheSharesNotAnswered(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        touch($root . '/hold');
        $startedAt = hrtime(true);

        $unanswered = $this->windowsHolding($root . '/hold')->await(
            ['//nas/media/held', 'C:/media/local', '\\\\nas\\media\\after'],
            0.2,
            static fn(string $path, float $silent): bool => false,
        )->unanswered;

        self::assertSame(['//nas/media/held', '\\\\nas\\media\\after'], $unanswered);
        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9, 'the caller is not held by the child it stopped');
    }

    /**
     * A child that starts later than the patience is not blamed for it: the first share gets
     * its patience once the child has started. With three busy processes per core a PHP start
     * took a median 6 s on 2026-11-12.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsChildThatStartsSlowlyIsNotASilence(): void
    {
        $silences = [];
        $child = PathAnswerChild::windows(SlowStartPhp::prefix(1.5), 'foreach (array_slice($argv, 2) as $p) { fwrite(STDOUT, "\n"); } usleep(200000);');
        $startedAt = hrtime(true);

        $unanswered = (new ChildProcessPathAnswerProbe($child))->await(
            ['//nas/media/Movies', '//nas/media/Music'],
            0.3,
            static function (string $path, float $silent) use (&$silences): bool {
                $silences[] = $path;

                return true;
            },
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertSame([], $silences, 'A slow start is not a silent share.');
        self::assertGreaterThanOrEqual(1.5, (hrtime(true) - $startedAt) / 1e9);
    }

    /**
     * A child that has not started within the caller's time to start is ended, and every share
     * comes back unchecked rather than answered or silent.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsChildThatDoesNotStartInTimeLeavesEveryShareUnchecked(): void
    {
        $child = PathAnswerChild::windows(SlowStartPhp::prefix(30.0), 'foreach (array_slice($argv, 2) as $p) { fwrite(STDOUT, "
"); }');
        $startedAt = hrtime(true);

        $answers = (new ChildProcessPathAnswerProbe($child))->await(
            ['//nas/media/Movies', 'C:/media/local'],
            0.2,
            static fn(string $path, float $silent): bool => self::fail('a share was called silent: ' . $path),
            0.5,
        );

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertSame([], $answers->unanswered);
        self::assertSame(['//nas/media/Movies'], $answers->unchecked, 'A local path is not asked by the child.');
        self::assertFalse($answers->allAnswered());
        self::assertGreaterThanOrEqual(0.5, $elapsed);
        self::assertLessThan(5.0, $elapsed, 'The child is ended at its time to start.');
    }

    /** A shell that has not started within the caller's time to start leaves every path unchecked. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAShellThatDoesNotStartInTimeLeavesEveryPathUnchecked(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $before = $this->zombieChildren();
        $startedAt = hrtime(true);

        $answers = (new ChildProcessPathAnswerProbe(PathAnswerChild::posix(self::slowShell($root, 30.0))))->await(
            [$root, $root . '/missing'],
            0.2,
            static fn(string $path, float $silent): bool => self::fail('a path was called silent: ' . $path),
            0.5,
        );

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertSame([], $answers->unanswered);
        self::assertSame([$root, $root . '/missing'], $answers->unchecked);
        self::assertLessThan(5.0, $elapsed, 'The shell is ended at its time to start.');
        self::assertSame($before, $this->zombieChildren());
    }

    /** A shell that starts later than the patience is not blamed for it either. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAShellThatStartsSlowlyIsNotASilence(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $silences = [];

        $unanswered = (new ChildProcessPathAnswerProbe(PathAnswerChild::posix(self::slowShell($root, 1.5))))->await(
            [$root, $root . '/missing'],
            0.3,
            static function (string $path, float $silent) use (&$silences): bool {
                $silences[] = $path;

                return true;
            },
        )->unanswered;

        self::assertSame([], $unanswered);
        self::assertSame([], $silences, 'A slow start is not a silent path.');
    }

    /**
     * The production Windows loop counts a failed open as silence, writes a space and asks
     * again, and answers once the folder opens. A threshold of 0 makes every failure silent.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsScriptAsksAgainAfterASilentFailureAndAnswersWhenTheFolderOpens(): void
    {
        $root = $this->createTemporaryDirectory('answer-probe');
        $later = $root . '/later';

        $output = $this->runWindowsScript($later, 0.0, 10.0, static function (string $output) use ($later): void {
            if (strlen($output) >= 3 && !is_dir($later)) {
                mkdir($later);
            }
        });

        self::assertMatchesRegularExpression('/^ {3,}\n$/', $output);
    }

    /**
     * A share that fails to open while its server connects on port 445 has answered, so the
     * scan reports the share's own reason, such as an account it refuses, rather than waiting.
     * The failed open of a missing share on this machine took 2.7 to 17.8 s, which the earlier
     * rule, a failure of a second or more is silence, read as a server that did not answer.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsScriptAnswersAFailedOpenWhenTheServerConnects(): void
    {
        $socket = @fsockopen('localhost', 445, $errno, $error, 1.0);
        if ($socket === false) {
            self::markTestSkipped('Nothing answers on port 445 here, so no server can be asked.');
        }
        fclose($socket);

        $output = $this->runWindowsScript('//localhost/f17-no-such-share-' . bin2hex(random_bytes(4)) . '/folder');

        self::assertSame("\n", $output);
    }

    /** A server whose name does not resolve has answered too, so a misspelled share fails. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsScriptAnswersAServerNameThatDoesNotResolve(): void
    {
        $output = $this->runWindowsScript('//f17-no-such-host.invalid/share/folder');

        self::assertSame("\n", $output);
    }

    /**
     * Everything the production Windows script printed about `$path` until its answer or
     * `$seconds`, with `$onOutput` called on the output so far after each read.
     *
     * The output goes to a file, because a Windows child that exits discards what it wrote to
     * a socket its reader had not read yet. A silent answer is spaces with no newline.
     *
     * @param ?\Closure(string): void $onOutput
     */
    private function runWindowsScript(
        string    $path,
        float     $connectSeconds = PathAnswerChild::WINDOWS_CONNECT_SECONDS,
        float     $seconds = 60.0,
        ?\Closure $onOutput = null,
    ): string {
        $file = $this->createTemporaryDirectory('answer-probe') . '/output.txt';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', PathAnswerChild::WINDOWS_SCRIPT, '--', (string) $connectSeconds, $path],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $file, 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);

        $output = '';
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        do {
            $running = proc_get_status($process)['running'];
            $output .= (string) file_get_contents($file, false, null, strlen($output));
            if ($onOutput !== null) {
                $onOutput($output);
            }
            usleep(20_000);
        } while ($running && !str_contains($output, "\n") && hrtime(true) < $deadline);
        proc_terminate($process, 9);
        proc_close($process);

        return $output;
    }

    private function holding(float $seconds): ChildProcessPathAnswerProbe
    {
        return new ChildProcessPathAnswerProbe(PathAnswerChild::posix(
            '/bin/sh',
            'HELD_SECONDS=' . $seconds . '; ' . self::HOLDING_SCRIPT,
        ));
    }

    /** A shell that waits `$seconds` before it runs, written into `$directory`. */
    public static function slowShell(string $directory, float $seconds): string
    {
        $shell = $directory . '/slow-sh';
        file_put_contents($shell, "#!/bin/sh\nsleep " . $seconds . "\nexec /bin/sh \"\$@\"\n");
        chmod($shell, 0755);

        return $shell;
    }

    /** A Windows child that holds a path containing "held" while `$marker` exists. */
    private function windowsHolding(string $marker): ChildProcessPathAnswerProbe
    {
        return new ChildProcessPathAnswerProbe(PathAnswerChild::windows(
            [PHP_BINARY],
            '$marker = ' . var_export($marker, true) . '; ' . self::WINDOWS_HOLDING_SCRIPT,
        ));
    }

    /**
     * The pids of this process's children that have exited and not been reaped.
     *
     * @return list<int>
     */
    private function zombieChildren(): array
    {
        $zombies = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            if (!is_string($stat) || preg_match('/^(\d+) \(.*\) (\S) (\d+) /s', $stat, $match) !== 1) {
                continue;
            }
            if ($match[2] === 'Z' && (int) $match[3] === getmypid()) {
                $zombies[] = (int) $match[1];
            }
        }
        sort($zombies);

        return $zombies;
    }
}
