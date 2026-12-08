<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** What a run of Set Episode Order in Media Servers did, series by series. */
final class OrderRunReport
{
    /** @var list<string> the series that were set, or would be */
    public array $set = [];

    /** @var list<int> the titles of the series that were set, which a dry run leaves empty */
    public array $setIds = [];

    /** @var list<string> the series that follow the order already */
    public array $same = [];

    /** @var array<string, string> why each series was left out, by its name */
    public array $left = [];

    /** @var array<string, OrderOutcome> what became of each series' watch marks, by its name */
    public array $outcomes = [];

    /** The save the run made, '' when it made none. */
    public string $save = '';

    /** @var list<string> the accounts whose marks were not saved */
    public array $unsaved = [];

    /** Whether marks are left for Restore Watch History After Renames. */
    public bool $owed = false;

    /** Whether anything needs a look. */
    public function hasWarnings(): bool
    {
        return $this->left !== [] || $this->unsaved !== []
            || array_any($this->outcomes, static fn(OrderOutcome $outcome): bool => $outcome->kind === OrderOutcome::WARNING);
    }
}
