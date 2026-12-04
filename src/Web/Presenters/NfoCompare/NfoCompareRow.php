<?php

declare(strict_types=1);

namespace App\Web\Presenters\NfoCompare;

use App\Nfo\Writing\NfoTagChange;
use App\Web\Presenters\Diff\DiffTone;

/** One tag of the NFO compare, Now beside After. */
final readonly class NfoCompareRow
{
    /**
     * @param list<array{text: string, changed: bool}>|null $before
     * @param list<array{text: string, changed: bool}>|null $after
     * @param string $beforeNote What is said under the old value, or ''.
     * @param string $afterNote What is said under the new value, or ''.
     */
    public function __construct(
        public NfoTagChange $change,
        public string $label,
        public ?array $before,
        public ?array $after,
        public string $beforeNote,
        public string $afterNote,
    ) {}

    public function tone(): DiffTone
    {
        return match ($this->change) {
            NfoTagChange::Changed => DiffTone::Warning,
            NfoTagChange::Added   => DiffTone::Success,
            NfoTagChange::Removed => DiffTone::Danger,
            NfoTagChange::Kept    => DiffTone::Info,
            NfoTagChange::Same    => DiffTone::None,
        };
    }
}
