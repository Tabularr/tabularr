<?php

declare(strict_types=1);

namespace Tests\Support\Runtime;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * Answers `tasklist` once, then fails, and counts the attempts.
 *
 * This is how one lookup per pid rather than per row is asserted as a spawn count rather than as
 * a string comparison. A dual-stack server is two `netstat` rows owned by one process, and the
 * naive loop resolves the same pid twice. Against this reader that second lookup fails, so the
 * second listener comes back nameless and the test says so. A stub that always answered would
 * let the regression through while every assertion about names still passed.
 */
final class SingleUseTasklistReader extends CommandOutputReader
{
    public int $tasklistCalls = 0;

    /**
     * @param Result<string> $listenerTable what `netstat` returns
     * @param Result<string> $firstTasklistAnswer what the first `tasklist` returns, while later
     *        ones fail
     */
    public function __construct(
        private readonly Result $listenerTable,
        private readonly Result $firstTasklistAnswer,
    ) {}

    /** @return Result<string> */
    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        if ($command->program() !== 'tasklist') {
            return $this->listenerTable;
        }

        $this->tasklistCalls++;

        return $this->tasklistCalls === 1
            ? $this->firstTasklistAnswer
            : Result::commandFailure('tasklist was called more than once for the same pid');
    }
}
