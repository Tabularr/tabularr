<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

/**
 * What one title tag configuration import left off that its file holds on.
 *
 * A caller passes one to {@see TitleTagConfigurationTransfer::import()} to name each rule and
 * schedule to the person who imported the file. A failed import leaves it empty.
 */
final class TitleTagImportSwitchedOff
{
    /** @var array<int, string> rule id to name */
    private array $rules = [];

    /** @var array<int, string> connection id to name, for each connection on a schedule of its own */
    private array $ownSchedules = [];

    public function addRule(int $ruleId, string $name): void
    {
        $this->rules[$ruleId] = $name;
    }

    public function addOwnSchedule(int $connectionId, string $connectionName): void
    {
        $this->ownSchedules[$connectionId] = $connectionName;
    }

    /** @return array<int, string> rule id to name */
    public function rules(): array
    {
        return $this->rules;
    }

    /** @return array<int, string> connection id to name */
    public function ownSchedules(): array
    {
        return $this->ownSchedules;
    }

    /** Takes over what `$found` holds, in place of what this one held. */
    public function replaceWith(self $found): void
    {
        $this->rules = $found->rules;
        $this->ownSchedules = $found->ownSchedules;
    }
}
