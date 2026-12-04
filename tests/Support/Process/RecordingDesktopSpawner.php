<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\DesktopSpawner;

/**
 * The spawner every test hands the opener. It records the command and starts nothing.
 *
 * It is incapable rather than steered. There is no flag here that turns the real spawn
 * back on, because a double that can be talked into starting `explorer.exe` is one
 * argument away from being the thing it replaced.
 */
final class RecordingDesktopSpawner implements DesktopSpawner
{
    /** @var list<CommandLine> */
    private array $commands = [];

    /**
     * Whether the next spawn reports failure, which is how a caller's fallback chain is
     * reached without a program on either end of it.
     */
    public function __construct(private readonly bool $fails = false) {}

    /** @return Result<null> */
    public function spawn(CommandLine $command): Result
    {
        $this->commands[] = $command;

        return $this->fails
            ? Result::commandFailure('Recorded a refusal for ' . $command->program() . '.')
            : Result::success('Recorded ' . $command->program() . '.');
    }

    /** @return list<CommandLine> */
    public function commands(): array
    {
        return $this->commands;
    }

    /**
     * The argv of everything it was asked to start, which is what an assertion reads.
     *
     * @return list<list<string>>
     */
    public function argvs(): array
    {
        return array_map(static fn(CommandLine $command): array => $command->argv(), $this->commands);
    }
}
