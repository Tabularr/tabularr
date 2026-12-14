<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

/**
 * Who changed a title, and as part of what, for the rows of the Title History written inside
 * {@see TitleHistory::record()}. A row written outside it keeps what its trigger wrote: Tabularr
 * for a folder, a merge, or a split, and a person for a choice.
 */
final readonly class TitleChangeCause
{
    /** `media_title_events.actor` for a change Tabularr made. */
    public const int TABULARR = 0;

    /** `media_title_events.actor` for a change a person made. */
    public const int PERSON = 1;

    private function __construct(
        public int  $actor,
        public ?int $jobId,
        public ?int $partOf,
    ) {}

    /** A change a person made on a page of Tabularr. */
    public static function person(): self
    {
        return new self(self::PERSON, null, null);
    }

    /** A change Tabularr made by itself, during a scan or a sync. */
    public static function tabularr(): self
    {
        return new self(self::TABULARR, null, null);
    }

    /** A change a task run made, which the dialog names with a link to the run. */
    public static function task(int $jobId): self
    {
        return new self(self::TABULARR, $jobId, null);
    }

    /** The same cause, with its rows shown under the merge or split row `$eventId`. */
    public function partOf(int $eventId): self
    {
        return new self($this->actor, $this->jobId, $eventId);
    }
}
