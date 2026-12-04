<?php

declare(strict_types=1);

namespace Tests\Support\FileUse;

use App\Core\Process\CommandExecutor;
use Override;

/**
 * A {@see CommandExecutor} that returns fixed output and remembers what it was asked to run.
 *
 * It is the seam that lets the completeness probe's reading of ffmpeg be tested against captured
 * real output, and lets a test assert that a probe was never spawned at all.
 */
final class RecordingCommandExecutor implements CommandExecutor
{
    /** @var list<string> */
    public array $commands = [];

    public function __construct(
        private readonly string $output,
        private readonly int $exitCode = 0,
        private readonly float $seconds = 0.2,
    ) {}

    #[Override]
    public function execute(string $command): array
    {
        $this->commands[] = $command;

        return ['output' => $this->output, 'exitCode' => $this->exitCode, 'seconds' => $this->seconds];
    }
}
