<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Verifies process-liveness checks that do not depend on platform commands, and the
 * detached-spawn command line every POSIX launcher in the app is built from.
 *
 * The spawn half matters more than it looks. Both properties it fences. That inherited
 * descriptors are closed, and that the shell running the close can actually run it.
 * fail *silently*: the app logs a successful spawn either way, and the difference only
 * shows up as a background tier that stopped, or a server that stopped answering.
 */
final class ProcessUtilsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<resource> Files held open so a child could inherit them. */
    private array $held = [];

    protected function tearDown(): void
    {
        foreach ($this->held as $handle) {
            fclose($handle);
        }
        $this->held = [];
    }

    public function testCurrentProcessIsAlive(): void
    {
        $pid = getmypid();

        self::assertIsInt($pid);
        self::assertTrue(ProcessUtils::isAlive($pid));
    }

    public function testNonPositiveProcessIdIsNotAlive(): void
    {
        self::assertFalse(ProcessUtils::isAlive(0));
        self::assertFalse(ProcessUtils::isAlive(-1));
    }

    /**
     * The spawn-free probe tells a running child from one that has exited.
     *
     * The background supervisor asks it on the per-request path, so a wrong "alive" leaves
     * a dead runner's lease standing, and a wrong "dead" launches a second runner. A host
     * with `posix_kill` or the Windows FFI binding must answer rather than return null.
     */
    public function testTheSpawnFreeProbeTellsARunningChildFromAnExitedOne(): void
    {
        $process = proc_open([PHP_BINARY, '-r', 'fgets(STDIN);'], [0 => ['pipe', 'r']], $pipes);
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];

        $running = ProcessUtils::isAliveWithoutSpawning($pid);

        fclose($pipes[0]);
        proc_close($process);
        $exited = ProcessUtils::isAliveWithoutSpawning($pid);

        $canAnswer = function_exists('posix_kill') || (PHP_OS_FAMILY === 'Windows' && extension_loaded('ffi'));
        if ($canAnswer) {
            self::assertTrue($running, 'a child waiting on stdin is alive');
            self::assertFalse($exited, 'a reaped child is dead');
            self::assertFalse(ProcessUtils::isAlive($pid), 'isAlive() takes the same answer');
            return;
        }

        self::assertNotFalse($running);
        self::assertNotTrue($exited);
    }

    public function testTheSpawnFreeProbeAnswersTheFloorAndThisProcess(): void
    {
        self::assertFalse(ProcessUtils::isAliveWithoutSpawning(0));
        self::assertFalse(ProcessUtils::isAliveWithoutSpawning(-1));
        self::assertTrue(ProcessUtils::isAliveWithoutSpawning((int) getmypid()));
    }

    //  the descriptor-closing prologues

    /**
     *  The POSIX prologue must never name a multi-digit descriptor.
     *
     * This is the 2026-08-24 regression in one assertion. dash. `/bin/sh` on Debian and
     * on the Docker image. Parses `exec 17>&-` as the *command* `17`, and "not found"
     * from a special builtin makes a non-interactive shell exit. Not "skips the close":
     * the shell dies, before the `exec` that starts the real process, and the `2>/dev/null`
     * on the close swallows the only line that would have said so. Measured on Debian 13:
     * with descriptor 17 open in the parent, the spawn produced no child and no output at
     * all, while `echo $!` still printed a plausible pid for the launcher to log.
     *
     * A single-character glob is what keeps that impossible, so it is asserted directly
     * rather than through the behavior it protects.
     */
    public function testThePosixPrologueOnlyEverNamesSingleDigitDescriptors(): void
    {
        $prologue = $this->prologue('PROLOGUE_POSIX');

        self::assertStringContainsString(
            '/proc/self/fd/[3-9]',
            $prologue,
            'The POSIX prologue must use a single-character glob — a multi-digit descriptor kills dash.',
        );
        self::assertStringNotContainsString(
            '[0-9]*',
            $prologue,
            'A `[0-9]*` glob matches multi-digit descriptors, which dash cannot address at all.',
        );
    }

    /** The bash prologue is the complete one. Bash addresses any descriptor number. */
    public function testTheBashPrologueClosesEveryDescriptorAboveStderr(): void
    {
        $prologue = $this->prologue('PROLOGUE_BASH');

        self::assertStringContainsString('/proc/self/fd/[0-9]*', $prologue);
        self::assertStringContainsString('-le 2', $prologue, 'It must skip 0/1/2, which are the redirections we want.');
    }

    /**
     * A start mark is the boot's id and the start tick, field 22, read after the name's last
     * `)`, so a name holding `) ` cannot shift it. A hidden boot id leaves the tick alone.
     */
    public function testAStartMarkIsTheBootAndTheStartTick(): void
    {
        $stat = '4242 (php ) worker) S 1 4242 4242 0 -1 4194560 100 0 0 0 1 2 0 0 20 0 1 0 987654 1000 200 '
            . "18446744073709551615 1 1 0 0 0 0 0 0 0 0 0 17 3 0 0 0 0 0\n";

        self::assertSame('2f1c-boot:987654', ProcessUtils::startMarkFrom($stat, "2f1c-boot\n"));
        self::assertSame('boot:987654', ProcessUtils::startMarkFrom($stat, false));
        self::assertNotSame(ProcessUtils::startMarkFrom($stat, false), ProcessUtils::startMarkFrom(str_replace(' 987654 ', ' 987655 ', $stat), false));
        self::assertNull(ProcessUtils::startMarkFrom(false, 'b'));
        self::assertNull(ProcessUtils::startMarkFrom('4242 (php) S 1 2', 'b'));
    }

    /**
     * A stopped process is state T, or t under a debugger, read after the name's last `)`, so
     * a name that holds `) T ` reads as the running process it is.
     */
    public function testAStopReadsTheStateAfterTheName(): void
    {
        self::assertTrue(ProcessUtils::stoppedFrom('9317 (php) T 1 9317 9317 0 -1'));
        self::assertTrue(ProcessUtils::stoppedFrom('9317 (php) t 1 9317 9317 0 -1'));
        self::assertFalse(ProcessUtils::stoppedFrom('9317 (php) S 1 9317 9317 0 -1'));
        self::assertFalse(ProcessUtils::stoppedFrom('9317 (php ) T worker) R 1 9317 9317 0 -1'));
        self::assertFalse(ProcessUtils::stoppedFrom(false));
        self::assertFalse(ProcessUtils::isStopped(0));
    }

    /**
     * A macOS start mark is the start `ps -o lstart=` prints in the C locale, padding and all,
     * so two reads of one process agree and a process started a second later differs.
     */
    public function testAMacStartMarkIsTheStartPsPrints(): void
    {
        self::assertSame('darwin:2026-Nov-02 06:08:25', ProcessUtils::startMarkFromLstart("Mon Nov  2 06:08:25 2026   \n"));
        self::assertSame('darwin:2026-Nov-12 06:08:25', ProcessUtils::startMarkFromLstart("Thu Nov 12 06:08:25 2026\n"));
        self::assertNotSame(ProcessUtils::startMarkFromLstart('Thu Nov 12 06:08:25 2026'), ProcessUtils::startMarkFromLstart('Thu Nov 12 06:08:26 2026'));
        self::assertSame(ProcessUtils::startMarkFromLstart('Mon Nov  2 06:08:25 2026'), ProcessUtils::startMarkFromLstart('Mon Nov 2 06:08:25 2026'));
    }

    /** Anything but one start, such as a pid with no process or another locale's text, is no mark. */
    public function testPsOutputThatNamesNoStartIsNoMark(): void
    {
        self::assertNull(ProcessUtils::startMarkFromLstart(null));
        self::assertNull(ProcessUtils::startMarkFromLstart(''));
        self::assertNull(ProcessUtils::startMarkFromLstart("ps: illegal option -- o\n"));
        self::assertNull(ProcessUtils::startMarkFromLstart('jeu. 12 nov. 06:08:25 2026'));
        self::assertNull(ProcessUtils::startMarkFromLstart("Thu Nov 12 06:08:25 2026\nThu Nov 12 06:08:26 2026"));
    }

    /** Off macOS the spawning reader is the plain one, so Linux and Windows start no program for a mark. */
    public function testOffMacTheSpawningReaderIsThePlainOne(): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('This host is macOS, where the spawning reader asks ps.');
        }
        $pid = (int) getmypid();

        self::assertSame(ProcessUtils::startMarkOf($pid), ProcessUtils::startMarkBySpawning($pid));
        self::assertNull(ProcessUtils::startMarkBySpawning(0));
    }

    /** The loop follows the shell that runs it, and a Mac walks `/dev/fd`, which it has instead of `/proc`. */
    public function testTheCleanupLoopIsTheOneItsShellCanRun(): void
    {
        self::assertSame($this->prologue('PROLOGUE_BASH'), ProcessUtils::descriptorCleanup('/usr/bin/bash', HostPlatform::Linux));
        self::assertSame($this->prologue('PROLOGUE_POSIX'), ProcessUtils::descriptorCleanup('', HostPlatform::Linux));
        self::assertStringContainsString('/dev/fd/[0-9]*', ProcessUtils::descriptorCleanup('/bin/bash', HostPlatform::MacOs));
        self::assertStringNotContainsString('/proc/', ProcessUtils::descriptorCleanup('/bin/bash', HostPlatform::MacOs));
    }

    /**
     * The argv form runs the cleanup and then `exec`s the command with its arguments as they
     * are, so the pid `proc_open()` reports is the command's own and no argument is reparsed.
     */
    public function testTheArgvFormExecsTheCommandAfterTheCleanup(): void
    {
        $argv = ['/opt/tabularr/runtime/frankenphp/frankenphp', 'php-cli', '-n', '/opt/tabularr/bin/disk-answer.php', "/mnt/a b'\$c"];

        self::assertSame(
            ['/usr/bin/bash', '-c', $this->prologue('PROLOGUE_BASH') . 'exec "$@"', 'sh', ...$argv],
            ProcessUtils::argvWithFdCleanupUnder($argv, '/usr/bin/bash', HostPlatform::Linux),
        );
        self::assertSame(
            ['/bin/sh', '-c', $this->prologue('PROLOGUE_POSIX') . 'exec "$@"', 'sh', ...$argv],
            ProcessUtils::argvWithFdCleanupUnder($argv, '', HostPlatform::Linux),
        );
    }

    /** Only Linux ends a process by its score or keeps an address space limit. */
    public function testAMediaToolIsFirstToGoAndHeldToItsMemoryOnLinux(): void
    {
        $argv = ['/usr/bin/mediainfo', '/lib/a b.mkv'];
        $plain = ProcessUtils::argvWithFdCleanupUnder($argv, '/usr/bin/bash', HostPlatform::Linux);

        $limited = ProcessUtils::mediaToolArgvUnder($argv, 1073741824, '/usr/bin/bash', HostPlatform::Linux);
        self::assertSame(
            '{ echo 500 > /proc/self/oom_score_adj; } 2>/dev/null; ulimit -v 1048576 2>/dev/null; ' . $plain[2],
            $limited[2],
        );
        self::assertSame(array_diff_key($plain, [2 => '']), array_diff_key($limited, [2 => '']));
        self::assertSame(
            '{ echo 500 > /proc/self/oom_score_adj; } 2>/dev/null; ' . $plain[2],
            ProcessUtils::mediaToolArgvUnder($argv, null, '/usr/bin/bash', HostPlatform::Linux)[2],
        );
        self::assertSame(
            ProcessUtils::argvWithFdCleanupUnder($argv, '/usr/bin/bash', HostPlatform::MacOs),
            ProcessUtils::mediaToolArgvUnder($argv, 1073741824, '/usr/bin/bash', HostPlatform::MacOs),
        );
    }

    public function testADetachedMediaToolIsFirstToGoOnLinuxAlone(): void
    {
        $score = 'oom_score_adj';
        self::assertStringContainsString($score, ProcessUtils::detachedShellCommandUnder('ffmpeg', '/dev/null', '/bin/bash', HostPlatform::Linux, true));
        self::assertStringNotContainsString($score, ProcessUtils::detachedShellCommandUnder('ffmpeg', '/dev/null', '/bin/bash', HostPlatform::Linux));
        self::assertStringNotContainsString($score, ProcessUtils::detachedShellCommandUnder('ffmpeg', '/dev/null', '/bin/bash', HostPlatform::MacOs, true));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAMediaToolRunsUnderItsScoreAndItsLimit(): void
    {
        $said = $this->outputOf(ProcessUtils::mediaToolArgv(['/bin/sh', '-c', 'cat /proc/self/oom_score_adj; ulimit -v; echo "$1"', 'sh', "a b'c"], 1073741824));

        self::assertSame("500\n1048576\na b'c", trim($said));
    }

    /**
     * A child started from the argv form holds none of the descriptors this process had open,
     * the multi-digit ones included, and gets its arguments as they were.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheArgvFormStartsAChildHoldingNoInheritedDescriptor(): void
    {
        $bash = ProcessUtils::bashPath();
        if ($bash === '') {
            self::markTestSkipped('No bash on this host.');
        }
        $held = $this->holdDescriptors(12);
        self::assertNotSame([], array_filter($held, static fn(int $fd): bool => $fd > 9), 'The test holds no multi-digit descriptor.');

        $listing = $this->outputOf(ProcessUtils::argvWithFdCleanupUnder(['/bin/sh', '-c', 'echo "$1"; ls /proc/self/fd', 'sh', "a b'c"], $bash));

        $lines = explode("\n", trim($listing));
        self::assertSame("a b'c", array_shift($lines));
        self::assertSame([], array_values(array_intersect(array_map('intval', $lines), $held)), 'Inherited: ' . implode(' ', $lines));
    }

    //  the composed detached command

    /**
     * The cleanup runs before the spawned process exists. After `exec` there is no shell
     * left to run anything.
     */
    public function testTheDetachedCommandClosesDescriptorsBeforeExec(): void
    {
        $command = ProcessUtils::detachedShellCommand('/usr/bin/frankenphp php-cli run.php', '/tmp/x.log');

        // A Mac lists the descriptors under /dev/fd, which has no /proc.
        $closeAt = strpos($command, HostPlatform::current() === HostPlatform::MacOs ? '/dev/fd/' : '/proc/self/fd/');
        $execAt = strpos($command, 'exec /usr/bin/frankenphp php-cli run.php');
        self::assertIsInt($closeAt, 'The descriptor-closing loop is gone.');
        self::assertIsInt($execAt, 'The command is no longer exec-ed.');
        self::assertLessThan($execAt, $closeAt, 'Descriptors must be closed BEFORE exec.');
        self::assertStringContainsString('>&-', $command, 'Nothing in the command actually closes a descriptor.');
    }

    /**
     * `exec` is what makes the reported pid the spawned process's own rather than a
     * doomed shell's. The pid the lease row records and every liveness check reads.
     */
    public function testTheDetachedCommandReportsThePidOfTheProcessItStarted(): void
    {
        $command = ProcessUtils::detachedShellCommand('/usr/bin/php run.php', '/tmp/x.log');

        self::assertStringContainsString('exec /usr/bin/php run.php', $command);
        self::assertStringEndsWith('& echo $!', $command);
    }

    /**
     * The command line carries no variable assignment. Any local account reads a command
     * line, so the variables a launcher forwards travel in the shell's environment through
     * {@see \App\Core\Process\DetachedProcess::spawnPosix()}.
     */
    public function testTheComposedCommandCarriesNoAssignment(): void
    {
        foreach (['/usr/bin/bash', ''] as $bashPath) {
            $command = ProcessUtils::detachedShellCommandUnder('/usr/bin/php run.php', '/tmp/x.log', $bashPath);

            self::assertSame(0, preg_match('/\b[A-Z][A-Z0-9_]*=/', $command), $command);
            self::assertStringContainsString('exec /usr/bin/php run.php', $command);
        }
    }

    /** Output is appended, never truncated: a spawn must not erase the previous one's log. */
    public function testTheLogIsAppendedAndStdinIsClosed(): void
    {
        $command = ProcessUtils::detachedShellCommand('php run.php', '/var/log/bg.log');

        self::assertStringContainsString('>> /var/log/bg.log', $command);
        self::assertStringContainsString('< /dev/null', $command);
    }

    /**
     * A log path with a space in it is quoted, and quoted for POSIX specifically.
     *
     * This whole command line is composed for a POSIX shell and never runs on Windows,
     * so it must not be built with `escapeshellarg()`, which quotes for the host: on a Windows
     * development host that yields double quotes, inside which `sh` still expands `$`. And every
     * test written here would assert the wrong shape while production got a third one.
     */
    public function testPathsAreQuotedForPosixRatherThanForTheHost(): void
    {
        $command = ProcessUtils::detachedShellCommand('php run.php', '/var/log/my logs/bg.log');

        self::assertStringContainsString(">> '/var/log/my logs/bg.log'", $command);
        self::assertStringNotContainsString(
            '"/var/log/my logs/bg.log"',
            $command,
            'A double-quoted path means this was quoted for cmd.exe, where `sh` still expands $ inside it.',
        );
    }

    //  behavior, through a real shell

    /**
     *  The bash prologue. The one production uses. Drops every inherited
     * descriptor, single- and multi-digit alike, and the child still starts.
     *
     * Descriptor 17 is the point of the pair. 7 alone passes against a loop that cannot
     * address multi-digit descriptors at all, so it takes a two-digit one to tell a
     * working cleanup from the shipped-and-broken one. A real deployment holds plenty:
     * the number comes from the whole process's descriptor table, so load decides it.
     */
    public function testTheBashPrologueDropsEveryInheritedDescriptor(): void
    {
        $this->requireShellHarness();

        $fds = $this->descriptorsSeenByChild('bash', $this->prologue('PROLOGUE_BASH'));

        self::assertNotContains('7', $fds, 'Descriptor 7 was inherited by the child: ' . implode(' ', $fds));
        self::assertNotContains('17', $fds, 'Descriptor 17 was inherited by the child: ' . implode(' ', $fds));
    }

    /**
     *  The POSIX prologue's contract is the opposite priority: it closes less, and in
     * exchange the spawn always happens.
     *
     * The single-digit descriptors go; a multi-digit one may survive, and that is the
     * accepted trade for a host with no bash. What must never regress is the child
     * starting at all. The shipped multi-digit loop killed the shell before `exec`, so
     * the launcher reported a successful spawn of nothing.
     */
    public function testThePosixProloguePreservesTheSpawnEvenWhereItCannotCloseEverything(): void
    {
        $this->requireShellHarness();

        $fds = $this->descriptorsSeenByChild('sh', $this->prologue('PROLOGUE_POSIX'));

        self::assertContains('0', $fds, 'The child never started: ' . implode(' ', $fds));
        self::assertNotContains('7', $fds, 'A single-digit descriptor must still be closed: ' . implode(' ', $fds));
    }

    /**
     *  The reason the two prologues exist: run the bash one under a real POSIX shell
     * and the spawn produces NOTHING.
     *
     * This is the 2026-08-24 regression reproduced rather than described. dash reads
     * `exec 17>&-` as the command `17`, and "not found" from a special builtin exits a
     * non-interactive shell. Before the `exec` that starts the real process. The
     * `2>/dev/null` on the close swallows the only line that would have named the cause,
     * so the child is absent and the log is empty, while `echo $!` still hands the
     * launcher a plausible pid to report as a successful spawn.
     *
     * Skipped where there is no dash. That is exactly the host where the mistake is
     * invisible, and why it shipped: `/bin/sh` is bash on the development host and on Fedora and
     * Rocky, and dash only on Debian, which is what the server and the container run.
     */
    public function testTheBashPrologueUnderAPosixShellStartsNothingAtAll(): void
    {
        $this->requireShellHarness();
        if (!$this->hasDash()) {
            self::markTestSkipped('No dash on this host — the shell whose limitation the POSIX prologue exists for.');
        }

        $fds = $this->descriptorsSeenByChild('dash', $this->prologue('PROLOGUE_BASH'));

        self::assertSame(
            [],
            $fds,
            'dash was expected to die on the multi-digit close; if it survived, the POSIX prologue is now pointless.',
        );
    }

    /**
     * An argument containing shell metacharacters survives the two levels of quoting intact.
     *
     * The cleanup wraps the whole script in POSIX quotes, and the command inside it is
     * already quoted. Nesting those is correct but entirely invisible, and getting it wrong
     * would hand the child a truncated script path or job id, which fails as a child quietly
     * doing something else, never as an error.
     */
    public function testAQuotedArgumentSurvivesBothLevelsOfQuoting(): void
    {
        $this->requireShellHarness();

        $value = "a b'c\$d";
        $inner = ProcessUtils::detachedShellCommand(
            'printf %s ' . CommandLine::quoteFor($value, false),
            'child.txt',
        );
        $script = 'd=$(mktemp -d) && cd "$d" && { ' . $inner . ' ; } > /dev/null; wait; '
            . 'cat child.txt; cd /; rm -rf "$d"' . "\n";

        self::assertSame($value, trim($this->runShellScript($script)));
    }

    //  Helpers

    /**
     * Opens `$count` files the way PHP opens most files, which a child inherits, and returns
     * their descriptor numbers. They stay open until the test ends.
     *
     * @return list<int>
     */
    private function holdDescriptors(int $count): array
    {
        $file = $this->createTemporaryFile('pufd-held', 'held.txt');
        file_put_contents($file, 'held');
        for ($i = 0; $i < $count; $i++) {
            $handle = fopen($file, 'r');
            self::assertIsResource($handle);
            $this->held[] = $handle;
        }
        $numbers = [];
        foreach (scandir('/proc/self/fd') ?: [] as $name) {
            if (ctype_digit($name) && @readlink('/proc/self/fd/' . $name) === realpath($file)) {
                $numbers[] = (int) $name;
            }
        }

        return $numbers;
    }

    /**
     * Everything `$argv` writes to stdout.
     *
     * @param list<string> $argv
     */
    private function outputOf(array $argv): string
    {
        $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output;
    }

    /**
     * Spawn `ls /proc/self/fd` through $shell using $prologue, with descriptors 7 and 17
     * open in the parent, and return the descriptors the child reported.
     *
     * An empty list means the child never ran, which is a result, not a harness failure:
     * it is precisely what a prologue the shell cannot parse produces.
     *
     * The shell owns the whole temp dance, so no path crosses the PHP/shell boundary. On
     * Windows that boundary is where a native path and a POSIX shell quietly disagree.
     *
     * @return list<string>
     */
    private function descriptorsSeenByChild(string $shell, string $prologue): array
    {
        $inner = CommandLine::quoteFor($shell, false)
            . ' -c ' . CommandLine::quoteFor($prologue . 'exec ls /proc/self/fd', false)
            . ' < /dev/null >> child.txt 2>&1 & echo $!';

        $script = 'd=$(mktemp -d) && cd "$d" && printf held > held.txt && : > child.txt && '
            . 'exec 7< held.txt && exec 17< held.txt && '
            . '{ ' . $inner . ' ; } > /dev/null; wait; cat child.txt; cd /; rm -rf "$d"' . "\n";

        $output = $this->runShellScript($script);

        // Only descriptor numbers. A shell that died on the prologue may still have put a
        // diagnostic in the child log, and that is not a descriptor listing.
        $lines = preg_split('/\s+/', trim($output), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($lines, static fn(string $l): bool => preg_match('/^\d+$/', $l) === 1));
    }

    /** Skip unless this host has a POSIX shell with /proc/self/fd that can open fd 17. */
    private function requireShellHarness(): void
    {
        // Both halves are the harness, not the subject: /proc/self/fd is what the child
        // reports through, and opening descriptor 17 is what sets the trap. A host whose
        // `sh` cannot do the second could not run these tests even against correct code.
        $probe = $this->runShellScript("exec 17< /dev/null && ls /proc/self/fd\n");
        if (!str_contains($probe, '17')) {
            self::markTestSkipped('No POSIX shell able to open descriptor 17 over /proc/self/fd on this host.');
        }
    }

    private function hasDash(): bool
    {
        return trim($this->runShellScript("command -v dash > /dev/null 2>&1 && echo yes\n")) === 'yes';
    }

    /** Run a script from a FILE. See the note inside on why not `sh -c '…'`. */
    private function runShellScript(string $script): string
    {
        // A file has no quoting boundary to lose. The scripts here are full of $(), &&,
        // {} and quotes, and on Windows those would have to survive escapeshellarg() and
        // cmd.exe before a POSIX shell ever saw them. They do not.
        $scriptPath = $this->createTemporaryFile('pufd', 'pufd.tmp');
        self::assertNotSame('', $scriptPath);
        file_put_contents($scriptPath, $script);

        $output = shell_exec('sh ' . escapeshellarg($scriptPath));
        @unlink($scriptPath);

        // No output is a legitimate answer here, and shell_exec() reports it as null.
        // It is the answer the dash case turns on: a shell that died on the prologue
        // leaves the child log empty, which is the finding, not a broken harness.
        return is_string($output) ? $output : '';
    }

    private function prologue(string $name): string
    {
        $value = (new ReflectionClass(ProcessUtils::class))->getConstant($name);
        self::assertIsString($value, $name . ' should be a string constant.');

        return $value;
    }
    //  liveness edges found unheld by mutation testing

    /**
     * The pid floor is 1, and the caller's own pid short-circuits to alive. Both were
     * unasserted, and both matter to the file-claim guard in TaskQueueRepository: it
     * reads "pid 0" as a holder that has not recorded its pid yet, so if isAlive(0)
     * ever answered true the stale-claim sweep would start skipping live holders.
     */
    public function testPidFloorAndOwnProcess(): void
    {
        self::assertFalse(ProcessUtils::isAlive(0), 'pid 0 is not a process');
        self::assertFalse(ProcessUtils::isAlive(-1));
        self::assertTrue(ProcessUtils::isAlive((int) getmypid()), 'our own pid is alive by definition');
    }
}
