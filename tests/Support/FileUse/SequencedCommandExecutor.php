<?php

declare(strict_types=1);

namespace Tests\Support\FileUse;

use App\Core\Process\CommandExecutor;
use Override;

/**
 * A {@see CommandExecutor} that answers each command with the next of its outputs, and the last one
 * after them, and remembers what it was asked to run, for a check that runs ffmpeg twice.
 */
final class SequencedCommandExecutor implements CommandExecutor
{
    /** @var list<string> */
    public array $commands = [];

    /** @var list<string> */
    private readonly array $outputs;

    public function __construct(string ...$outputs)
    {
        $this->outputs = array_values($outputs);
    }

    #[Override]
    public function execute(string $command): array
    {
        $this->commands[] = $command;

        return ['output' => $this->outputs[min(count($this->commands), count($this->outputs)) - 1] ?? '', 'exitCode' => 0, 'seconds' => 0.2];
    }
}
