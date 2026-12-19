<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;

/**
 * The status menu at the end of New Subtitles' search: the rows in one status, or every row
 * with All, and the status a row is drawn in. The page opens at Waiting on every visit.
 */
enum NewSubtitlesView: string
{
    case All = 'all';
    case Waiting = 'waiting';
    case Checked = 'checked';
    case Ignored = 'ignored';

    /** The status a request names, which is Waiting for an unknown or missing one. */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Waiting;
    }

    /** The status's name in the menu. */
    public function label(): string
    {
        return match ($this) {
            self::All => 'All',
            self::Waiting => 'Waiting',
            self::Checked => 'Checked',
            self::Ignored => 'Ignored',
        };
    }

    /** What the status's menu item holds, which is its tooltip. */
    public function description(): string
    {
        return match ($this) {
            self::All => NameMark::fromStars('Every subtitle *New Subtitles* lists'),
            self::Waiting => 'The subtitles nobody has checked or ignored yet',
            self::Checked => 'The subtitles marked as checked',
            self::Ignored => 'The subtitles someone chose not to check',
        };
    }
}
