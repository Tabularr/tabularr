<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * The {@see TaskOutcome} for a system task: a closing sentence, and nothing else.
 *
 * A system task has no per-item accounting to derive a message from, because "3 changed of
 * 12 checked" means nothing for a backup or a stats recompute, so it writes the sentence
 * itself and hands it over here. A connection-level failure can leave the rest of a run
 * completed, while a fatal task failure returns a failure `Result` to the worker.
 *
 * The task must not also emit its own terminal progress event. The worker emits exactly one,
 * carrying this message. A second one from the task is a duplicate database write and hub
 * POST, and without the `updateProgress()` terminal-status guard it costs the job its
 * `finished_at`.
 */
final readonly class SystemTaskOutcome implements TaskOutcome
{
    /**
     * @param bool $notable false for a periodic run that did nothing this time, such as a
     *        tick that pruned no rows or a sync with nothing to sync. It defaults to true,
     *        because most system tasks run only when someone asks for them.
     * @param bool $news true for a run that brings news a person acts on, such as a new version,
     *        which raises a desktop notification even when nobody started the run.
     */
    public function __construct(
        public string $message,
        public bool $notable = true,
        public bool $withErrors = false,
        public bool $news = false,
    ) {}

    /** @inheritDoc */
    public function terminalStatus(): string
    {
        return ($this->withErrors ? JobLifecycle::CompletedWithErrors : JobLifecycle::Completed)->value;
    }

    /** @inheritDoc */
    public function terminalMessage(): string
    {
        return $this->message;
    }

    /** @inheritDoc */
    public function notable(): bool
    {
        return $this->notable;
    }

    /** @inheritDoc */
    public function bringsNews(): bool
    {
        return $this->news;
    }
}
