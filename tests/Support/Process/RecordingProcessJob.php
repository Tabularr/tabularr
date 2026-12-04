<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/** A job whose members are a list a case edits, and whose `end()` takes one off it. */
final class RecordingProcessJob implements ProcessJob
{
    /** @var list<int> */
    public array $running = [];

    /** @var list<int> Members that have exited by the time `end()` reaches them. */
    public array $exiting = [];

    public function members(): array
    {
        return $this->running;
    }

    public function end(int $pid): ?string
    {
        if (in_array($pid, $this->exiting, true)) {
            return null;
        }
        $this->running = array_values(array_filter($this->running, static fn(int $member): bool => $member !== $pid));

        return 'pid ' . $pid;
    }
}
