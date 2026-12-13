<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\ScriptTaskApi;

/**
 * What one row of a run's report stands for, which a task declares as `#[Task(reportUnit: …)]`.
 *
 * A file task gives each file its own row. A season or title task gives each season or title one
 * row, which counts the mix of its files' outcomes and opens to list them, because its work and its
 * verdict cover the whole season or title. The unit follows the task's name, so a run never chooses
 * it, and a run records the unit it used, so a later change to the task leaves an older run reading
 * as it ran. docs/TASK_OUTCOMES.md "Report units" holds the rules.
 */
#[ScriptTaskApi('What #[Task(reportUnit: …)] declares.')]
enum ReportUnit: string
{
    case File = 'file';
    case Season = 'season';
    case Title = 'title';

    /** The unit a stored value names, and File for anything else, as a run recorded before units reads. */
    public static function fromStored(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom(strtolower(trim($value))) ?? self::File) : self::File;
    }

    /** Whether a run's rows stand for more than one file each. */
    public function groupsFiles(): bool
    {
        return $this !== self::File;
    }

    /**
     * The batch mode that keeps every unit whole in one batch, or null for File, whose units any
     * batch mode keeps whole.
     */
    public function batchMode(): ?string
    {
        return match ($this) {
            self::File   => null,
            self::Season => BatchMode::SEASON,
            self::Title  => BatchMode::TITLE,
        };
    }

    /**
     * Whether batches of `$mode` hold each unit whole, so a stop between batches leaves whole units
     * done or not reached. A title batch holds its seasons, and one batch of the whole run holds
     * everything. A directory batch follows the folders a run names, which can part a title, so it
     * holds no unit whole.
     */
    public function keptWholeBy(string $mode): bool
    {
        return match ($this) {
            self::File   => true,
            self::Season => in_array($mode, [BatchMode::SEASON, BatchMode::TITLE, BatchMode::ALL], true),
            self::Title  => in_array($mode, [BatchMode::TITLE, BatchMode::ALL], true),
        };
    }

    /** The singular a count of these units reads in when the task names none, as "1 season". */
    public function noun(): string
    {
        return match ($this) {
            self::File   => 'file',
            self::Season => 'season',
            self::Title  => 'title',
        };
    }

    /** The plural of {@see noun()}, as "3 seasons". */
    public function nouns(): string
    {
        return $this->noun() . 's';
    }
}
