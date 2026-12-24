<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Connections\Registry\OnlyConnectionOutages;

/**
 * The {@see TaskOutcome} for a system task: its count, which the Task Dashboard writes under the
 * run's results bar, and its line, which the dashboard writes under the task's name.
 *
 * A task that counts what it did passes a {@see SystemTaskCount}, as "1 of 12 titles changed",
 * and its line then holds only what is not a count, in whole sentences: why the run ran, what it
 * worked on, and an error's reason. A line that would only say what the count says is '', and a
 * count that makes sense only inside a sentence may stay in the line. A task that counts nothing,
 * such as a backup, passes no count, and its line says what it did. The closing message every
 * other place reads, the notifications, the Events page, the task monitor and the Active Now card,
 * is the line followed by the count's sentence, so it is still read whole.
 *
 * A connection-level failure can leave the rest of a run completed, while a fatal task failure
 * returns a failure `Result` to the worker.
 *
 * The task must not also emit its own terminal progress event. The worker emits exactly one,
 * carrying this message. A second one from the task is a duplicate database write and hub
 * POST, and without the `updateProgress()` terminal-status guard it costs the job its
 * `finished_at`.
 */
final readonly class SystemTaskOutcome implements TaskOutcome
{
    /**
     * @param string $message The line under the task's name, '' where the count says all.
     * @param bool $notable false for a periodic run that did nothing this time, such as a
     *        tick that pruned no rows or a sync with nothing to sync. It defaults to true,
     *        because most system tasks run only when someone asks for them.
     * @param bool $news true for a run that brings news a person acts on, such as a new version,
     *        which raises a desktop notification even when nobody started the run.
     * @param SystemTaskCount|null $count What the run counted, which the bar shows.
     * @param OnlyConnectionOutages|null $onlyOutages The run's problem when it is only connections
     *        the run could not read, as
     *        {@see \App\Connections\Registry\ConnectionReach::onlyOutages()} answers it.
     * @param bool $stoppedAtTimeLimit true for a run that its Time Limit Per Run ended and whose
     *        next run goes on from the place it reached, which ends as Canceled rather than as
     *        Failed, because nothing it did is lost and nothing is wrong.
     * @param string $goesOnAs What goes on after the run, such as "Tabularr is updating", for a run that ends once
     *        it has handed its work to another program, '' for every other. Nothing then calls that work finished: the
     *        notification of the desktop window has this title, and the Events page lists the run as started.
     */
    public function __construct(
        public string $message,
        public bool $notable = true,
        public bool $withErrors = false,
        public bool $news = false,
        public ?SystemTaskCount $count = null,
        public ?OnlyConnectionOutages $onlyOutages = null,
        public bool $stoppedAtTimeLimit = false,
        public string $goesOnAs = '',
    ) {}

    /** @inheritDoc */
    public function terminalStatus(): string
    {
        $status = match (true) {
            $this->stoppedAtTimeLimit => JobLifecycle::Canceled,
            $this->withErrors         => JobLifecycle::CompletedWithErrors,
            default                   => JobLifecycle::Completed,
        };

        return $status->value;
    }

    /** @inheritDoc */
    public function terminalMessage(): string
    {
        return self::closingMessage($this->count, $this->message);
    }

    /**
     * The closing message of a run with `$count` and `$line`: the line and then the count's
     * sentence, so the connections a run could not read lead it, as they lead a user task's, or
     * the line alone for a run that counts nothing.
     */
    public static function closingMessage(?SystemTaskCount $count, string $line): string
    {
        if ($count === null) {
            return $line;
        }

        return trim(trim($line) . ' ' . $count->sentence());
    }

    /** @inheritDoc */
    public function onlyOutages(): ?OnlyConnectionOutages
    {
        return $this->withErrors ? $this->onlyOutages : null;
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
