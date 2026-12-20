<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Tasks\Execution\BackgroundTaskRoom;

/**
 * A server whose memory has room for every task, or for none, as a test says, in place of
 * {@see BackgroundTaskRoom}'s own reading of the machine and the queue.
 */
final class FixedBackgroundRoom extends BackgroundTaskRoom
{
    /** @var list<array{string, bool}> Each task that asked to start and whether a person waits for it. */
    public array $asked = [];

    /** Whether a run ends in the middle of a file, because the memory is nearly gone. */
    public bool $endsMidFile = false;

    /** @var array<int, array{string, bool}> The answer of {@see runsWithoutRoom()}. */
    public array $withoutRoom = [];

    /** @var list<string> The origins of the runs that asked whether to end. */
    public array $askedToEnd = [];

    /**
     * @param int $endsAfter How many times a run may ask whether it must end before the answer is
     *        yes, or -1 for never.
     * @param bool $waits Whether a task is noted as one that waits for memory.
     */
    public function __construct(public bool $hasRoom = true, public int $endsAfter = -1, public bool $waits = false) {}

    public function asks(string $taskKey, string $origin): bool
    {
        return true;
    }

    public function mayStart(string $taskKey, bool $forAPerson = false): bool
    {
        $this->asked[] = [$taskKey, $forAPerson];

        return $this->hasRoom;
    }

    public function mustEnd(string $taskKey, int $jobId, string $origin): bool
    {
        $this->askedToEnd[] = $origin;

        return $this->endsAfter >= 0 && count($this->askedToEnd) > $this->endsAfter;
    }

    public function mustEndMidFile(string $taskKey, int $jobId, string $origin): bool
    {
        return $this->endsMidFile;
    }

    public function keepsWaiting(string $taskKey, string $origin): bool
    {
        return false;
    }

    public function hasPlace(int $others, int $cap): bool
    {
        return $this->hasRoom;
    }

    public function runsWithoutRoom(int $seconds): array
    {
        return $this->withoutRoom;
    }

    public function isWaiting(string $taskKey): bool
    {
        return $this->waits;
    }
}
