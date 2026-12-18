<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

/** One row of a title's Title History, as `media_title_events` holds it. */
final readonly class TitleEvent
{
    /**
     * @param int $at When it happened, in Unix seconds.
     * @param int $actor {@see TitleChangeCause::TABULARR}, {@see TitleChangeCause::PERSON}, or a folder a scan found moved, {@see TitleChangeCause::isFound()}.
     * @param int|null $partOf The merge or split row this row was written by.
     * @param string $value The old folder, a tag id, or a short JSON of the old and new parts, by the action.
     */
    public function __construct(
        public int $id,
        public int $at,
        public TitleEventAction $action,
        public int $actor,
        public ?int $jobId,
        public ?int $partOf,
        public ?int $otherTitleId,
        public string $value,
    ) {}
}
