<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ChildProcessPathAnswerPoller;
use App\Core\Files\InProcessPathAnswerPoller;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerChild;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\SlowStartPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A path that answers is asked afresh on every call, a silent one keeps its one open question
 * across calls, and the caller never waits on a question an earlier call opened.
 *
 * A test cannot hold a real mount, so a held path is the child's own script sleeping while a
 * marker file exists. The POSIX half needs `/bin/sh` and runs on the lab's Linux guests and
 * under WSL. The Windows half runs the PHP CLI child over its socket.
 */
final class ChildProcessPathAnswerPollerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    #[RequiresOperatingSystemFamily('Linux')]
    public function testPathsThatAnswerAreNotSilentAndLeaveNoChild(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        file_put_contents($root . '/file.mkv', 'x');
        $poller = new ChildProcessPathAnswerPoller(new SpyLogger());

        self::assertSame([], $poller->silentPaths([$root, $root . '/missing', $root . '/file.mkv', '-n'], 1.0)->silent);
        self::assertSame(0, $this->childrenOf($root));
    }

    /**
     * A directory is opened as well as stated, because NFS answers a stat from its cache and
     * an open from the server. A named pipe is not opened, because that waits for a writer.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testANamedPipeIsAnsweredWithoutBeingOpened(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        self::assertTrue(posix_mkfifo($root . '/pipe', 0600));
        $startedAt = hrtime(true);

        self::assertSame([], (new ChildProcessPathAnswerPoller(new SpyLogger()))->silentPaths([$root, $root . '/pipe'], 2.0)->silent);
        self::assertLessThan(1.5, (hrtime(true) - $startedAt) / 1e9);
        self::assertStringContainsString('true < "$p"', ChildProcessPathAnswerPoller::SCRIPT);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testASilentPathKeepsOneQuestionAcrossCallsAndAnswersWhenReleased(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $held = $root . '/held';
        $marker = $root . '/hold';
        touch($marker);
        $poller = $this->holding($marker);

        $startedAt = hrtime(true);
        $first = $poller->silentPaths([$root, $held], 0.3)->silent;
        self::assertSame([$held], array_keys($first));
        self::assertGreaterThanOrEqual(0.3, $first[$held]);
        self::assertLessThan(2.0, (hrtime(true) - $startedAt) / 1e9);

        $calledAt = hrtime(true);
        $second = $poller->silentPaths([$root, $held], 5.0)->silent;
        self::assertLessThan(1.0, (hrtime(true) - $calledAt) / 1e9, 'an open question is not waited for again');
        self::assertSame([$held], array_keys($second));
        self::assertGreaterThan($first[$held], $second[$held], 'the silence counts from the first ask');
        self::assertSame(1, $this->childrenOf($held), 'one child per silent path, however often it is asked');

        unlink($marker);
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        do {
            $silent = $poller->silentPaths([$held], 0.2)->silent;
        } while ($silent !== [] && hrtime(true) < $deadline);
        self::assertSame([], $silent);
        self::assertSame(0, $this->childrenOf($held));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testClosingEndsEveryOpenQuestionAtOnce(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $held = $root . '/held';
        touch($root . '/hold');
        $poller = $this->holding($root . '/hold');
        self::assertCount(1, $poller->silentPaths([$held], 0.2)->silent);

        $startedAt = hrtime(true);
        $poller->close();
        $poller->close();

        self::assertLessThan(2.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame(0, $this->childrenOf($held));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAShellThatCannotStartLeavesEveryPathToTheCaller(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');

        self::assertSame([], (new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::posix('/nonexistent/sh')))->silentPaths([$root], 0.2)->silent);
    }

    public function testNoPathsAskNothing(): void
    {
        $poller = new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::posix('/nonexistent/sh'));

        self::assertSame([], $poller->silentPaths([], 0.2)->silent);
        $poller->close();
    }

    public function testTheInProcessPollerNeverReportsASilence(): void
    {
        $poller = new InProcessPathAnswerPoller();

        self::assertSame([], $poller->silentPaths(['/media/silent', '/media/other'], 5.0)->silent);
        $poller->close();
    }

    /** A silent share keeps one question across calls on Windows too, and answers when released. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsShareKeepsOneQuestionAcrossCallsAndAnswersWhenReleased(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $marker = $root . '/hold';
        touch($marker);
        $poller = $this->windowsHolding($marker);

        // A PHP child takes 80 ms to start on an idle machine and longer under a parallel
        // suite, so the answering path is asked again until its child has answered. Each
        // call reads the child already started rather than starting another.
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        do {
            $first = $poller->silentPaths(['//nas/media/Movies', '//nas/media/held'], 0.3)->silent;
        } while (isset($first['//nas/media/Movies']) && hrtime(true) < $deadline);
        self::assertSame(['//nas/media/held'], array_keys($first));

        $calledAt = hrtime(true);
        $second = $poller->silentPaths(['//nas/media/held'], 5.0)->silent;
        self::assertLessThan(1.0, (hrtime(true) - $calledAt) / 1e9, 'an open question is not waited for again');
        self::assertGreaterThan($first['//nas/media/held'], $second['//nas/media/held'], 'the silence counts from the first ask');

        unlink($marker);
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        do {
            $silent = $poller->silentPaths(['//nas/media/held'], 0.2)->silent;
        } while ($silent !== [] && hrtime(true) < $deadline);
        self::assertSame([], $silent);
        $poller->close();
    }

    /**
     * A path whose question outlasted the pass that opened it answers late in the pass that
     * hears it, and in time again once a pass asks it afresh. A path asked and answered in the
     * same pass never answers late.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsShareThatAnswersAfterItsPassAnswersLate(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $marker = $root . '/hold';
        touch($marker);
        $poller = $this->windowsHolding($marker);
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        do {
            $first = $poller->silentPaths(['//nas/media/Movies', '//nas/media/held'], 0.3);
        } while ($first->answerOf('//nas/media/Movies') !== PathAnswer::Answered && hrtime(true) < $deadline);
        self::assertSame(PathAnswer::Silent, $first->answerOf('//nas/media/held'));

        $this->assertAnswersLateOnceReleased($poller, $marker, '//nas/media/held', '//nas/media/Movies');
        $poller->close();
    }

    /** The same on Linux, where the child is a shell. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAPathThatAnswersAfterItsPassAnswersLate(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $marker = $root . '/hold';
        touch($marker);
        $poller = $this->holding($marker);
        self::assertSame(PathAnswer::Silent, $poller->silentPaths([$root, $root . '/held'], 0.3)->answerOf($root . '/held'));

        $this->assertAnswersLateOnceReleased($poller, $marker, $root . '/held', $root);
        $poller->close();
    }

    /**
     * A share's silence counts from when its child started, so a start slower than the wait is
     * not counted against the share. The opening call waits for the start.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsShareIsSilentOnlyFromItsChildsStart(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $marker = $root . '/hold';
        touch($marker);
        $poller = new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::windows(SlowStartPhp::prefix(1.5), self::windowsHoldingScript($marker)));
        $calledAt = hrtime(true);

        $silent = $poller->silentPaths(['//nas/media/Movies', '//nas/media/held'], 0.3)->silent;

        $elapsed = (hrtime(true) - $calledAt) / 1e9;
        self::assertSame(['//nas/media/held'], array_keys($silent), 'The answering share is not silent after a slow start.');
        self::assertGreaterThanOrEqual(1.5, $elapsed);
        self::assertLessThan($elapsed - 1.0, $silent['//nas/media/held'], 'The silence counts from the start, not the spawn.');
        unlink($marker);
        $poller->close();
    }

    /**
     * Children that do not start within their time to start are ended with one notice, which
     * names the first few shares and counts the rest, and each share comes back unchecked
     * rather than silent or answered.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testWindowsChildrenThatDoNotStartInTimeLeaveTheirSharesUnchecked(): void
    {
        $logger = new SpyLogger();
        $poller = new ChildProcessPathAnswerPoller($logger, PathAnswerChild::windows(SlowStartPhp::prefix(30.0), 'fwrite(STDOUT, "
");'), 0.5);
        $calledAt = hrtime(true);

        $shares = ['//nas/media/Movies', '//nas/media/Series', '//nas/media/Music', '//nas/media/Anime', '//nas/media/Books'];
        $silences = $poller->silentPaths($shares, 0.2);

        self::assertLessThan(5.0, (hrtime(true) - $calledAt) / 1e9, 'The children are ended at their time to start.');
        self::assertSame([], $silences->silent);
        self::assertSame(array_fill_keys($shares, true), $silences->unchecked);
        self::assertSame(PathAnswer::Unchecked, $silences->answerOf('//nas/media/Movies'));
        self::assertSame(
            ['The process that asks whether //nas/media/Movies, //nas/media/Series, //nas/media/Music, and 2 more answer did not start within 0.5 seconds, so this pass did not check them.'],
            $logger->messagesAt(LogLevel::Notice),
        );
        $poller->close();
    }

    /** A shell that does not start in time leaves its path unchecked too, with one notice. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAShellThatDoesNotStartInTimeLeavesItsPathUnchecked(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $logger = new SpyLogger();
        $poller = new ChildProcessPathAnswerPoller($logger, PathAnswerChild::posix(ChildProcessPathAnswerProbeTest::slowShell($root, 30.0)), 0.5);
        $calledAt = hrtime(true);

        $silences = $poller->silentPaths([$root], 0.2);

        self::assertLessThan(5.0, (hrtime(true) - $calledAt) / 1e9, 'The child is ended at its time to start.');
        self::assertSame([], $silences->silent);
        self::assertSame([$root => true], $silences->unchecked);
        self::assertSame(
            ['The process that asks whether ' . $root . ' answers did not start within 0.5 seconds, so this pass did not check it.'],
            $logger->messagesAt(LogLevel::Notice),
        );
        $poller->close();
    }

    /** A slow shell start is not counted against the path either. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAPathIsSilentOnlyFromItsShellsStart(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        $marker = $root . '/hold';
        touch($marker);
        $poller = new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::posix(
            ChildProcessPathAnswerProbeTest::slowShell($root, 1.5),
            'case "$1" in *held) while [ -e "' . $marker . '" ]; do sleep 0.05; done;; esac; test -d "$1"; echo',
        ));
        $calledAt = hrtime(true);

        $silent = $poller->silentPaths([$root, $root . '/held'], 0.3)->silent;

        $elapsed = (hrtime(true) - $calledAt) / 1e9;
        self::assertSame([$root . '/held'], array_keys($silent));
        self::assertLessThan($elapsed - 1.0, $silent[$root . '/held'], 'The silence counts from the start, not the spawn.');
        unlink($marker);
        $poller->close();
    }

    /** A local path is left to the caller, so a library on a local disk starts no child. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsPollerDoesNotAskALocalPath(): void
    {
        $root = $this->createTemporaryDirectory('answer-poller');
        touch($root . '/hold');
        $poller = $this->windowsHolding($root . '/hold');

        self::assertSame([], $poller->silentPaths(['C:/media/held', $root . '/held'], 0.5)->silent);
        $poller->close();
    }

    /**
     * Releases the held path, asks until it answers, and checks that the pass that heard it
     * calls it late, and that the next pass asks it afresh and hears it in time, as it hears a
     * path that always answered.
     */
    private function assertAnswersLateOnceReleased(ChildProcessPathAnswerPoller $poller, string $marker, string $held, string $answering): void
    {
        unlink($marker);
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        do {
            $heard = $poller->silentPaths([$held], 0.2);
        } while ($heard->answerOf($held) !== PathAnswer::Answered && hrtime(true) < $deadline);

        self::assertSame(PathAnswer::Answered, $heard->answerOf($held));
        self::assertTrue($heard->answeredLate($held), 'The question an earlier pass opened answered late.');

        // A generous wait, so a child slow to answer under a parallel suite still answers in this pass.
        $again = $poller->silentPaths([$answering, $held], 5.0);
        self::assertSame(PathAnswer::Answered, $again->answerOf($held));
        self::assertFalse($again->answeredLate($held), 'A pass that asks afresh hears the path in time.');
        self::assertFalse($again->answeredLate($answering), 'A path asked and answered in one pass is in time.');
    }

    /** A poller whose child holds a path ending in `held` while `$marker` exists. */
    private function holding(string $marker): ChildProcessPathAnswerPoller
    {
        return new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::posix(
            '/bin/sh',
            'case "$1" in *held) while [ -e "' . $marker . '" ]; do sleep 0.05; done;; esac; test -d "$1"; echo',
        ));
    }

    /** A Windows poller whose child holds a path ending in `held` while `$marker` exists. */
    private function windowsHolding(string $marker): ChildProcessPathAnswerPoller
    {
        return new ChildProcessPathAnswerPoller(new SpyLogger(), PathAnswerChild::windows([PHP_BINARY], self::windowsHoldingScript($marker)));
    }

    /** The Windows child's code that holds a path ending in `held` while `$marker` exists. */
    private static function windowsHoldingScript(string $marker): string
    {
        return '$marker = ' . var_export($marker, true) . '; foreach (array_slice($argv, 2) as $p) {'
            . ' if (str_ends_with($p, "held")) { while (is_file($marker)) { usleep(20000); clearstatcache(); } }'
            . ' fwrite(STDOUT, "\n"); }';
    }

    /** The running `sh` children whose arguments name `$path`. */
    private function childrenOf(string $path): int
    {
        $count = 0;
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if (is_string($cmdline) && str_starts_with($cmdline, "/bin/sh\0-c\0") && str_ends_with($cmdline, "\0" . $path . "\0")) {
                $count++;
            }
        }

        return $count;
    }
}
