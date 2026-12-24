<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\OutlivingPhpChild;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reader that stands between the port tables and the host, driven against real
 * child processes because every claim it makes is about process plumbing.
 *
 * Three of those claims are invisible from inside the reader's own process, and each
 * one is a bug this shape exists to prevent:
 *
 *  - stdin is the null device. A diagnostic run from `bin/check-port.php` must never
 *    consume, or wait on, whatever the parent's stdin happens to be.
 *  - stderr is the null device, not a second pipe. `stream_set_blocking(false)` is a
 *    no-op on Windows `proc_open` pipes, so a parent reading stdout while the child fills
 *    a 4 KB stderr buffer deadlocks with no way to poll out of it.
 *  - the null device is spelled for THIS host. `NUL` and `/dev/null` are not
 *    interchangeable, and the wrong one makes `proc_open` fail outright, which the
 *    reader reports as "could not enumerate", i.e. as a free port.
 *
 * Asserting the first two needs a vantage point outside the reader, so those cases run
 * it inside a child of their own and inspect what the GRANDCHILD saw. Everything else
 * is observable directly.
 */
final class CommandOutputReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('cmd-output');
    }

    /**
     * The happy path, which also pins the null device's spelling: the wrong one cannot be
     * opened on this host, `proc_open` fails, and the reader reports a command failure
     * instead of any output at all.
     */
    public function testStdoutComesBackWholeOnASuccessfulRun(): void
    {
        $script = $this->childScript('echo "listening on 8811";');

        $result = (new CommandOutputReader())->read($this->php($script));

        self::assertTrue($result->isSuccess(), 'the reader failed: ' . $result->getMessage());
        self::assertStringContainsString('listening on 8811', $result->getValue());
    }

    /**
     * A non-zero exit discards the output rather than parsing half an answer.
     *
     * `netstat`/`ss` report "I could not enumerate" by exit status, and a partial table
     * read as a full one says the port is free on a box where the check was simply
     * denied. The one answer that must never be wrong here.
     */
    public function testANonZeroExitIsAFailureAndTheOutputIsDiscarded(): void
    {
        $script = $this->childScript('echo "half a table"; exit(3);');

        $result = (new CommandOutputReader())->read($this->php($script));

        self::assertTrue($result->isFailure());
        self::assertStringNotContainsString('half a table', $result->getMessage());
        self::assertStringContainsString('status 3', $result->getMessage());
    }

    /** `lsof` exits 1 when nothing matched, and that exit with no output is an empty answer. */
    public function testAnAcceptedExitWithNoOutputIsAnEmptyAnswer(): void
    {
        $result = (new CommandOutputReader())->read($this->php($this->childScript('exit(1);')), [1]);

        self::assertTrue($result->isSuccess(), 'the reader failed: ' . $result->getMessage());
        self::assertSame('', $result->getValue());
    }

    /** An accepted exit that printed something is still a failure, because the output may be half an answer. */
    public function testAnAcceptedExitWithOutputIsStillAFailure(): void
    {
        $script = $this->childScript('echo "p812"; exit(1);');

        self::assertTrue((new CommandOutputReader())->read($this->php($script), [1])->isFailure());
        self::assertTrue((new CommandOutputReader())->read($this->php($this->childScript('exit(2);')), [1])->isFailure());
    }

    /** A command that does not exist is a failure, not an exception. */
    public function testACommandThatCannotStartIsReportedAsAResult(): void
    {
        $result = (new CommandOutputReader())->read(
            CommandLine::create($this->tempDir . '/no-such-binary-' . bin2hex(random_bytes(4))),
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not start', $result->getMessage());
    }

    /** Output is returned verbatim, including a command that printed nothing at all. */
    public function testACommandThatPrintsNothingSucceedsWithAnEmptyString(): void
    {
        $result = (new CommandOutputReader())->read($this->php($this->childScript('exit(0);')));

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue());
    }

    /**
     * A command that runs past its time limit is stopped and reported as a failure that names
     * the limit, so a caller on the way to a page never waits on it. The child would live for a
     * minute and marks itself late on the way, and it is gone without its mark, because the reader
     * ended it. How long the reader took is held against the child's life and not against the limit,
     * because a busy computer took 1.8 seconds over a limit of half a second.
     */
    public function testACommandPastItsTimeLimitIsStoppedAndIsAFailure(): void
    {
        $child = new OutlivingPhpChild($this->tempDir);
        $script = $this->childScript($child->code());

        $started = hrtime(true);
        $result = (new CommandOutputReader())->read($this->php($script), [], 0.5);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('did not finish within 0.5 seconds', $result->getMessage());
        self::assertLessThan(OutlivingPhpChild::LATE_SECONDS, $seconds, 'the reader waited past the limit');
        self::assertFalse($child->outlivedItsDeadline(), 'the command kept running after its time limit');
    }

    /**
     * Under a time limit the output is still read as it comes, so a command that prints more
     * than a pipe holds, as `reg query` prints 12 KB, finishes instead of waiting for a reader.
     */
    public function testOutputLongerThanAPipeHoldsComesBackWholeUnderATimeLimit(): void
    {
        $result = (new CommandOutputReader())->read($this->php($this->childScript('echo str_repeat("0123456789", 50000);')), [], 20.0);

        self::assertTrue($result->isSuccess(), 'the reader failed: ' . $result->getMessage());
        self::assertSame(500000, strlen($result->getValue()));
    }

    /** Under a time limit an exit status is read as it is without one. */
    public function testTheExitStatusIsReadUnderATimeLimit(): void
    {
        $failed = (new CommandOutputReader())->read($this->php($this->childScript('echo "half a table"; exit(3);')), [], 20.0);
        $empty = (new CommandOutputReader())->read($this->php($this->childScript('exit(1);')), [1], 20.0);
        $answered = (new CommandOutputReader())->read($this->php($this->childScript('echo "listening on 8811";')), [], 20.0);

        self::assertTrue($failed->isFailure());
        self::assertStringContainsString('status 3', $failed->getMessage());
        self::assertStringNotContainsString('half a table', $failed->getMessage());
        self::assertTrue($empty->isSuccess(), 'the reader failed: ' . $empty->getMessage());
        self::assertSame('', $empty->getValue());
        self::assertTrue($answered->isSuccess(), 'the reader failed: ' . $answered->getMessage());
        self::assertStringContainsString('listening on 8811', $answered->getValue());
    }

    /**
     *  The grandchild's stderr goes to the null device. Asserted from a wrapper
     * process, because that is the only place it can be seen.
     *
     * Inside the reader's own process a stderr that is merely *not redirected* is
     * indistinguishable from one sent to NUL: it is inherited, so it lands on the
     * parent's stderr and never in `$result`. Running the reader inside a child whose
     * own stderr is a pipe makes the difference visible. And, incidentally, keeps
     * those bytes off the runner's real STDERR either way (trap 8).
     */
    public function testTheChildsStderrIsSentToTheNullDeviceAndNotInherited(): void
    {
        $marker = 'stderr-marker-' . bin2hex(random_bytes(4));
        $grandchild = $this->childScript(sprintf('fwrite(STDERR, %s); echo "ok";', var_export($marker, true)));

        $captured = $this->runReaderInAChild($grandchild, stdin: '');

        self::assertStringContainsString('ok', $captured['stdout'], 'the wrapper never got a reading');
        self::assertStringNotContainsString(
            $marker,
            $captured['stderr'],
            'the command\'s stderr was inherited instead of going to the null device — on Windows that '
            . 'is the pipe that deadlocks the reader once the child writes past 4 KB',
        );
        self::assertStringNotContainsString($marker, $captured['stdout'], 'stderr must not be merged into the reading');
    }

    /**
     *  And the grandchild's stdin is the null device: it reads EOF immediately rather
     * than the bytes the wrapper was given.
     *
     * Same vantage point, same reason. The wrapper is handed a stdin pipe with a known
     * string in it; a grandchild that inherited it would read that string back, and a
     * diagnostic command would have eaten input belonging to whatever ran the app.
     */
    public function testTheChildsStdinIsTheNullDeviceAndNotInherited(): void
    {
        $grandchild = $this->childScript('echo "read:" . var_export(stream_get_contents(STDIN), true);');

        $captured = $this->runReaderInAChild($grandchild, stdin: 'PARENT-INPUT');

        self::assertStringContainsString("read:''", $captured['stdout']);
        self::assertStringNotContainsString('PARENT-INPUT', $captured['stdout']);
    }

    /**
     * Run the reader inside a child process against $grandchildScript, feeding the child
     * the given stdin, and hand back everything the child wrote to each stream.
     *
     * @return array{stdout: string, stderr: string}
     */
    private function runReaderInAChild(string $grandchildScript, string $stdin): array
    {
        $wrapper = $this->tempDir . '/reader-wrapper.php';
        file_put_contents($wrapper, sprintf(
            "<?php\nrequire %s;\n"
            . "\$result = (new \\App\\Core\\Diagnostics\\CommandOutputReader())->read(\n"
            . "    \\App\\Core\\Process\\CommandLine::create(PHP_BINARY)->with('-f', %s),\n"
            . ");\n"
            . "echo \$result->isSuccess() ? \$result->getValue() : ('FAILED: ' . \$result->getMessage());\n",
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            var_export($grandchildScript, true),
        ));

        $process = proc_open(
            [PHP_BINARY, $wrapper],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'could not spawn the wrapper interpreter');

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }

    /** Write a one-off PHP script and return its path. */
    private function childScript(string $body): string
    {
        $path = $this->tempDir . '/child-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($path, "<?php\n" . $body . "\n");

        return $path;
    }

    private function php(string $script): CommandLine
    {
        return CommandLine::create(PHP_BINARY)->with('-f', $script);
    }
}
