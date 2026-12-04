<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * What Label does to one subtitle, before anything is written.
 *
 * `now` and `after` are the subtitle's properties before and after the change, as the row
 * shows them. An external file also has a name now and a name after, and `taken` says another
 * subtitle of the folder already holds the name after, or an earlier subtitle of the same
 * Apply claims it. `keepBothName` is the name Keep Both would write then. `dropped` lists the
 * properties the change sets that the file cannot hold, which step 2 warns about. `modified`
 * is false when nothing is written.
 */
final readonly class SubtitleNameOutcome
{
    /** @param list<SubtitleDroppedProperty> $dropped */
    public function __construct(
        public string             $key,
        public SubtitleNameChange $change,
        public bool               $external,
        public SubtitleTrackState $now,
        public SubtitleTrackState $after,
        public string             $nameNow,
        public string             $nameAfter,
        public bool               $modified,
        public bool               $taken,
        public string             $keepBothName,
        public array              $dropped = [],
    ) {}

    public function isExternal(): bool
    {
        return $this->external;
    }

    /** Whether an Apply writes this subtitle: it changes, and a taken name was not skipped. */
    public function writes(): bool
    {
        return $this->modified && !($this->taken && $this->change->onConflict === SubtitleNameConflict::Skip);
    }
}
