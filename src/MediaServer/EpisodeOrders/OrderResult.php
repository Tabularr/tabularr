<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** What an order change does to how one file is shown. */
enum OrderResult: string
{
    case StaysRight = 'stays_right';
    case BecomesRight = 'becomes_right';
    case BecomesWrong = 'becomes_wrong';
    case BecomesUnmatched = 'becomes_unmatched';
    case StaysWrong = 'stays_wrong';
    case StaysUnmatched = 'stays_unmatched';
    case Unknown = 'unknown';

    public static function of(ShownAs $now, ShownAs $will): self
    {
        return match ($will) {
            ShownAs::Right     => $now === ShownAs::Right ? self::StaysRight : self::BecomesRight,
            ShownAs::Another   => $now === ShownAs::Another ? self::StaysWrong : self::BecomesWrong,
            ShownAs::Unmatched => $now === ShownAs::Unmatched ? self::StaysUnmatched : self::BecomesUnmatched,
            ShownAs::Unknown   => self::Unknown,
        };
    }

    /** Whether the file is shown wrong afterward, or as no episode. */
    public function notRight(): bool
    {
        return in_array($this, [self::BecomesWrong, self::BecomesUnmatched, self::StaysWrong, self::StaysUnmatched], true);
    }

    /** Whether the change makes it wrong. */
    public function worse(): bool
    {
        return $this === self::BecomesWrong || $this === self::BecomesUnmatched;
    }
}
