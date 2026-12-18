<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

use App\Config\Cli\RunEnvironment;

/**
 * Who changed a title, and as part of what, for the rows of the Title History written inside
 * {@see TitleHistory::record()}. A row written outside it keeps what its trigger wrote: Tabularr
 * for a folder, a merge, or a split, and a person for a choice.
 *
 * A change Tabularr makes during a run, such as a library scan or a task, names that run, so its
 * row leads to the run's log.
 *
 * A folder that a scan finds already renamed or moved, and the files a scan finds moved to another
 * title, which merges the two, were changed by another app or a person, so the row names the run
 * that found them. A folder row also says in its actor whether a media manager lists the title at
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

    /** `media_title_events.actor` for a folder a scan found renamed or moved, which no media manager is known to list there, or a title whose files a scan found moved to another title. */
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

    /** A change Tabularr made by itself, which names the run this process belongs to, when it is part of one. */
    public static function tabularr(): self
    {
        $jobId = RunEnvironment::jobId();

        return new self(self::TABULARR, $jobId > 0 ? $jobId : null, null);
    }

    /** A change a task run made, which the dialog names with a link to the run. */
    public static function task(int $jobId): self
    {
        return new self(self::TABULARR, $jobId, null);
    }

    /**
     * A folder a scan found already renamed or moved, or the files of a title a scan found moved to
     * another title, which the dialog names with a link to the run, `$listed` saying whether the
     * title's media manager lists a folder's title at the new folder. A run id below 1 names no run.
     */
    public static function found(?int $jobId, bool $listed = false): self
    {
        return new self($listed ? self::FOUND_LISTED : self::FOUND, $jobId !== null && $jobId > 0 ? $jobId : null, null);
    }

    /** Whether `$actor` is a change a scan found, which another app or a person made. */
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
