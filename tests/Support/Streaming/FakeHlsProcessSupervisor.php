<?php

declare(strict_types=1);

namespace Tests\Support\Streaming;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Streaming\HlsProcessSupervisor;
use Override;

/** Records detached commands and process stops without starting or signaling a process. */
final class FakeHlsProcessSupervisor extends HlsProcessSupervisor
{
    /** The start mark of every process this fake spawns. */
    public const string START_MARK = 'fake:1';

    /** @var list<CommandLine> */
    public array $commands = [];
    /** @var list<int> */
    public array $stopped = [];
    public bool $running = true;
    public ?\Closure $duringSpawn = null;
    public ?\Closure $duringStop = null;
    public mixed $lastLock = null;

    #[Override]
    protected function spawnDetached(CommandLine $cmd): Result
    {
        $this->commands[] = $cmd;
        if ($this->duringSpawn !== null) {
            ($this->duringSpawn)();
        }
        return Result::successWithInt(42);
    }

    #[Override]
    public function stopPid(int $pid): void
    {
        $this->stopped[] = $pid;
        if ($this->duringStop !== null) {
            ($this->duringStop)();
        }
    }

    #[Override]
    public function isPidRunning(int $pid): bool
    {
        return $this->running;
    }

    /** Every spawned process gets the same made-up start mark. */
    #[Override]
    protected function identityOf(int $pid): ProcessIdentity
    {
        return new ProcessIdentity($pid, self::START_MARK);
    }

    /** A running process is confirmed only by the made-up mark, as the real table would. */
    #[Override]
    protected function presenceOf(ProcessIdentity $process, bool $bySpawning): ProcessPresence
    {
        if (!$this->running) {
            return ProcessPresence::Gone;
        }

        return match ($process->startMark) {
            self::START_MARK => ProcessPresence::Running,
            ''               => ProcessPresence::Unconfirmed,
            default          => ProcessPresence::Gone,
        };
    }

    #[Override]
    public function acquireSessionLock(string $lockPath): mixed
    {
        return $this->lastLock = parent::acquireSessionLock($lockPath);
    }
}
