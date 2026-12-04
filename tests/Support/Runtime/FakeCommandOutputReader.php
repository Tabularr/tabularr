<?php

declare(strict_types=1);

namespace Tests\Support\Runtime;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * A {@see CommandOutputReader} that answers from a script, keyed by program name, or by the
 * program name and its last argument where one program is asked two questions.
 *
 * It is what lets both {@see \App\Core\Diagnostics\WindowsPortListenerTable} and
 * {@see \App\Core\Diagnostics\PosixPortListenerTable} be tested on every machine. A Windows box has
 * no `ss` and a Linux box no `netstat -ano`, so without a substitutable reader each parser would
 * only ever be exercised on half the hosts, and the untested half is the deployment nobody is
 * watching.
 *
 * It is a hand-written stub rather than a PHPUnit mock for two reasons. The assertion that
 * matters is often which program was asked, and an unscripted program returns a loud failure
 * here rather than a mock's null, so a test that reaches for a command it did not plan for says
 * so.
 */
final class FakeCommandOutputReader extends CommandOutputReader
{
    /**
     * Every command this reader was asked for, in order, as its full argv.
     *
     * The arguments matter as much as the program does. `tasklist /FI "PID eq 812"` with the
     * filter mangled returns the whole process table and exits 0, so the first row parses fine
     * and names the wrong process, with the pid the operator is about to kill printed beside it.
     *
     * @var list<list<string>>
     */
    public array $commands = [];

    /** @var list<list<int>> The exit codes each call accepted as an empty answer, in order. */
    public array $emptyExitCodes = [];

    /** @var list<float|null> The time limit each call was given, in order, null for none. */
    public array $limits = [];

    /** @param array<string, Result<string>> $answers keyed by program name (`netstat`, `ss`, `tasklist`), or with its last argument (`netstat TCPv6`) */
    public function __construct(private readonly array $answers) {}

    /**
     * @param list<int> $emptyExitCodes
     * @return Result<string>
     */
    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $this->commands[] = $command->argv();
        $this->emptyExitCodes[] = $emptyExitCodes;
        $this->limits[] = $limitSeconds;
        $argv = $command->argv();
        $answer = $this->answers[$command->program() . ' ' . ($argv[count($argv) - 1] ?? '')]
            ?? $this->answers[$command->program()] ?? null;

        return $answer ?? Result::commandFailure('no stub for ' . $command->program());
    }
}
