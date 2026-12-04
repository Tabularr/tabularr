<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Framework\Assert;

/**
 * One Windows PowerShell process that runs many scripts, one after another.
 *
 * Starting `powershell.exe` and compiling the C# a script brings takes about a second on an idle
 * machine and many on a busy one. Each script runs in a scope of its own and starts with exit
 * code 0, so only a compiled type or a loaded module outlives it.
 */
final class PowerShellSession
{
    private const float LIMIT_SECONDS = 300.0;

    /** @var resource */
    private $process;

    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    private readonly string $outputFile;

    private readonly string $errorFile;

    private readonly string $mark;

    private int $errorsRead = 0;

    private bool $ended = false;

    /** @param float $limitSeconds How long one script may take before the process is ended. */
    public function __construct(private readonly float $limitSeconds = self::LIMIT_SECONDS)
    {
        $this->mark = 'tabularr-session-' . bin2hex(random_bytes(8));
        $stem = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $this->mark;
        $this->outputFile = $stem . '.out';
        $this->errorFile = $stem . '.err';
        $process = proc_open(
            [
                'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
                __DIR__ . '/powershell-session.ps1', '-Mark', $this->mark,
            ],
            [['pipe', 'r'], ['file', $this->outputFile, 'w'], ['file', $this->errorFile, 'w']],
            $pipes,
        );
        $output = is_resource($process) ? fopen($this->outputFile, 'r') : false;
        if (!is_resource($process) || $output === false) {
            Assert::fail('Windows PowerShell could not start.');
        }
        $this->process = $process;
        $this->input = $pipes[0];
        $this->output = $output;
        // The answer shows that every process the session starts with is running.
        $this->runWithin(self::LIMIT_SECONDS, "''");
    }

    /**
     * What the script wrote to the host and then what it returned, as a process of its own prints
     * them. An error that ends the script fails the test and ends the session.
     */
    public function run(string $script): string
    {
        return $this->runWithin($this->limitSeconds, $script);
    }

    private function runWithin(float $seconds, string $script): string
    {
        $line = base64_encode($script) . "\n";
        if (@fwrite($this->input, $line) !== strlen($line)) {
            $this->failEnded('Windows PowerShell takes no more scripts.');
        }

        $deadline = microtime(true) + $seconds;
        $printed = '';
        while (preg_match('/' . $this->mark . ' (\S*)\n/', $printed, $answer, PREG_OFFSET_CAPTURE) !== 1) {
            $more = (string) stream_get_contents($this->output);
            if ($more !== '') {
                $printed .= $more;
                continue;
            }
            if (!proc_get_status($this->process)['running']) {
                $this->failEnded('The script ended Windows PowerShell.');
            }
            if (microtime(true) > $deadline) {
                $this->failEnded("The script ran past {$seconds} s: {$script}");
            }
            usleep(1000);
        }

        return substr($printed, 0, $answer[0][1]) . base64_decode($answer[1][0], true);
    }

    /** What went to standard error since the last call. */
    public function errors(): string
    {
        $all = (string) @file_get_contents($this->errorFile);
        $new = substr($all, $this->errorsRead);
        $this->errorsRead = strlen($all);

        return $new;
    }

    public function isRunning(): bool
    {
        return !$this->ended && proc_get_status($this->process)['running'];
    }

    /** Ends the process, which ends by itself at the end of its input unless a script holds it. */
    public function end(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        fclose($this->input);
        $deadline = microtime(true) + 5.0;
        while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
            usleep(1000);
        }
        $this->release();
    }

    /** Fails the test with the reason and what went to standard error, and ends the session. */
    private function failEnded(string $reason): never
    {
        $errors = $this->errors();
        $this->ended = true;
        fclose($this->input);
        $this->release();

        Assert::fail(trim($reason . "
" . $errors));
    }

    private function release(): void
    {
        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process);
        }
        fclose($this->output);
        proc_close($this->process);
        @unlink($this->outputFile);
        @unlink($this->errorFile);
    }
}
