<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

/**
 * Who changed a title, and as part of what, for the rows of the Title History written inside
 * {@see TitleHistory::record()}. A row written outside it keeps what its trigger wrote: Tabularr
 * for a folder, a merge, or a split, and a person for a choice.
 *
 * A folder that a scan finds already renamed or moved was changed by another app or a person, so
 * its row names the run that found it and, in its actor, whether a media manager lists the title at
 * the new folder, because the folder row's value holds the old folder that
 * {@see TitleHistoryRepository::foldersNow()} reads. The dialog names that media manager by the
 * title's kind.
 */
final readonly class TitleChangeCause
{
    /** `media_title_events.actor` for a change Tabularr made. */
    public const int TABULARR = 0;

    /** `media_title_events.actor` for a change a person made. */
    public const int PERSON = 1;

    /** `media_title_events.actor` for a folder a scan found renamed or moved, which no media manager is known to list there. */
    public const int FOUND = 2;

    /** `media_title_events.actor` for a folder a scan found renamed or moved, which the title's media manager lists it at. */
    public const int FOUND_LISTED = 3;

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

    /**
     * A folder a scan found already renamed or moved, which the dialog names with a link to the
     * run, `$listed` saying whether the title's media manager lists it at the new folder. A run id
     * below 1 names no run.
     */
    public static function found(?int $jobId, bool $listed = false): self
    {
        return new self($listed ? self::FOUND_LISTED : self::FOUND, $jobId !== null && $jobId > 0 ? $jobId : null, null);
    }

    /** Whether `$actor` is a folder a scan found renamed or moved. */
    public static function isFound(int $actor): bool
    {
        return $actor === self::FOUND || $actor === self::FOUND_LISTED;
    }

    /** The same cause, with its rows shown under the merge or split row `$eventId`. */
    public function partOf(int $eventId): self
    {
        return new self($this->actor, $this->jobId, $eventId);
    }
}
