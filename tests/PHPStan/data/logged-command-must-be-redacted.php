<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;

final class UnredactedCommandLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /** Line 20: the shape the leak actually took in TaskWorkerLauncher::launch(). */
    public function logsRawCommand(string $fullCommand): void
    {
        $this->logger->debug('[Launcher] Full command: ' . $fullCommand);
    }

    /** Line 26: a command laundered through sprintf() is still a command in the log line. */
    public function logsRawCommandViaSprintf(string $cmd): void
    {
        $this->logger->verbose(\sprintf('[Processor] running: %s', $cmd));
    }

    /** Line 32: a Result failure message is logged before the Result dies. */
    public function failsWithRawCommand(string $command): Result
    {
        return Result::runtimeFailure('[Launcher] spawn failed: ' . $command);
    }

    /** Line 38: a property is as leaky as a local. */
    public function logsPropertyCommand(): void
    {
        $this->logger->warning('[Launcher] stale: ' . $this->lastCommand);
    }

    /** Line 44: the array form the media processors use is still a log argument. */
    public function logsRawCommandInArray(string $command): void
    {
        $this->logger->verbose(['FFmpeg Command' => $command]);
    }

    private string $lastCommand = '';
}

final class RedactedCommandLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function logsRedactedCommand(string $fullCommand): void
    {
        $this->logger->debug('[Launcher] Full command: ' . CommandRedactor::redact($fullCommand));
    }

    /** Redacted inside sprintf(). The walk must see through the wrapper. */
    public function logsRedactedCommandViaSprintf(string $cmd): void
    {
        $this->logger->verbose(\sprintf('[Processor] running: %s', CommandRedactor::redact($cmd)));
    }

    /** Redacted inside the array form. */
    public function logsRedactedCommandInArray(string $command): void
    {
        $this->logger->verbose(['FFmpeg Command' => CommandRedactor::redact($command)]);
    }

    public function failsWithRedactedCommand(string $command): Result
    {
        return Result::runtimeFailure('[Launcher] spawn failed: ' . CommandRedactor::redact($command));
    }

    /**
     * `$commandName` is a Servarr command identifier ("RescanMovie"), not a shell
     * command. The whole-word half of the pattern must leave it alone.
     */
    public function logsACommandName(string $commandName): void
    {
        $this->logger->debug('[Servarr] sendRescanCommand: command=' . $commandName);
    }

    /** Not a logging sink at all: the command still has to reach the shell intact. */
    public function runsRawCommand(string $command): string
    {
        return (string)\shell_exec($command);
    }

    /**
     * `$this->execCommand` is the injected CommandExecutor, not a command string. 
     * what reaches the log is its OUTPUT. Every media processor does this, so a
     * name-only rule would flag ~18 sites that carry nothing.
     */
    public function logsTheExecutorsOutput(): void
    {
        $this->logger->error('tool error output: ' . $this->execCommand->output());
    }

    private CommandExecutorStub $execCommand;
}

final class CommandExecutorStub
{
    public function output(): string
    {
        return '';
    }
}
