<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

/**
 * One write that moved a `script_tasks` row, with the state before and after it.
 *
 * {@see ScriptTaskSwitch} reads it to fail the queued jobs of a script that stopped being On,
 * whichever write stopped it.
 */
final readonly class ScriptTaskStateMove
{
    /** @param ScriptTaskState|null $before Null for a file no row described before. */
    public function __construct(
        public string $fileName,
        public ?ScriptTaskState $before,
        public ScriptTaskState $after,
    ) {}

    /** Whether the script was On before the write and is not after it. */
    public function leftOn(): bool
    {
        return $this->before === ScriptTaskState::On && $this->after !== ScriptTaskState::On;
    }
}
