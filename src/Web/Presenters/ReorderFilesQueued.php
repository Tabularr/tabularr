<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What the button of Reorder Files queued, said in the dialog in place of its list. A
 * sentence that warns says that a part of the answer was not queued, as a join whose media tools
 * are missing, so it never shows as a success.
 */
final readonly class ReorderFilesQueued
{
    public function __construct(
        public string $sentence,
        public bool $warns = false,
    ) {}

    /** The tone the dialog says it in. */
    public function tone(): StatusTone
    {
        return $this->warns ? StatusTone::Warning : StatusTone::Success;
    }
}
