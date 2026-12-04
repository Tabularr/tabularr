<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\MediaTable\Presets\AdditionalFiles;

/**
 * The rows an Also Show mode request shows in place of its filter: every file in the folder or
 * the title of a match. {@see MediaTableWhereBuilder::membershipCondition()} compiles it
 * against the match state {@see \App\Web\Models\MediaQueryState::$membershipMatchState}.
 *
 * With `$groupsTable` set, the membership reads the TEMP tables
 * {@see AdditionalFilesMaterializer} filled for this request. Without it, the membership compiles
 * the match state's filter as an inline subquery, which returns the same rows.
 */
final readonly class FilterMembership
{
    /**
     * @param string|null $groupsTable One row per folder and title holding a match.
     * @param string|null $itemsTable The media item ids of the matched titles, for Whole title.
     * @param bool $hasUntitledMatches Whether a match has no title, so its folder stands in.
     * @param int|null $shownRows The number of rows the membership shows, once a count knows it.
     */
    public function __construct(
        public AdditionalFiles $mode,
        public ?string $groupsTable = null,
        public ?string $itemsTable = null,
        public bool $hasUntitledMatches = true,
        public ?int $shownRows = null,
    ) {}

    public function withShownRows(int $shownRows): self
    {
        return new self($this->mode, $this->groupsTable, $this->itemsTable, $this->hasUntitledMatches, $shownRows);
    }

    /**
     * Whether a statement seeks the membership's rows rather than walking a sort index. A
     * membership past {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS} rows walks,
     * because a page of it lies near the front of any order, and an unknown size seeks.
     */
    public function seeksItsRows(): bool
    {
        return $this->shownRows === null || $this->shownRows <= SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS;
    }
}
