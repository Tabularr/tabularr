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

    /** @var array<int, string> the name each set series' outcome is kept under, by its title */
    public array $namesById = [];

    /** The save the run made, '' when it made none. */
    public string $save = '';

    /** @var list<string> the accounts whose marks were not saved */
    public array $unsaved = [];

    /** Whether marks are left for Restore Watch History After Renames. */
    public bool $owed = false;

    /**
     * The report once a read soon after the change found the server showing every file of these series
     * that waited, so what it says of them names no wait.
     *
     * @param list<int> $titleIds
     */
    public function shownAtLast(array $titleIds): self
    {
        foreach ($titleIds as $titleId) {
            $name = $this->namesById[$titleId] ?? null;
            if ($name !== null && isset($this->outcomes[$name])) {
                $this->outcomes[$name] = $this->outcomes[$name]->shownAtLast();
            }
        }

        return $this;
    }

    /** Whether anything needs a look. */
    public function hasWarnings(): bool
    {
        return $this->left !== [] || $this->unsaved !== []
            || array_any($this->outcomes, static fn(OrderOutcome $outcome): bool => $outcome->kind === OrderOutcome::WARNING);
    }
}
