<?php

declare(strict_types=1);

namespace Tests\Support\Updates;

use App\Core\Models\Result;

/** Records installer launch requests without starting a process. */
final class RecordingDetachedProcess
{
    /** @var list<array{command: string, logFile: string, inheritHandles: bool}> */
    public static array $calls = [];

    /** @var list<string> The shell commands {@see spawnPosix()} was asked to start. */
    public static array $posix = [];

    public static bool $succeeds = false;

    /**
     * @param array<string, string> $env
     *
     * @return Result<int>
     */
    public static function spawnWindowsReturningPid(string $command, string $logFile, array $env = [], bool $inheritHandles = true): Result
    {
        self::$calls[] = ['command' => $command, 'logFile' => $logFile, 'inheritHandles' => $inheritHandles];

        return self::$succeeds ? Result::successWithInt(417) : Result::commandFailure('Launch refused by the test double.');
    }

    /**
     * @param array<string, string> $env
     *
     * @return Result<int>
     */
    public static function spawnPosix(string $shellCommand, array $env = []): Result
    {
        self::$posix[] = $shellCommand;

        return self::$succeeds ? Result::successWithInt(417) : Result::commandFailure('Launch refused by the test double.');
    }
}
