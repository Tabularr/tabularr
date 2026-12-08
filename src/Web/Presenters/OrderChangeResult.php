<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\EpisodeOrders\OrderOutcome;

/**
 * The Result cell of a series on Episode Matching's Set in Media Servers view: a short badge in the
 * outcome's tone, Set or Warning, and the outcome's sentence beside it as ordinary text, because a
 * badge holds a word and a sentence in one reads as a misshapen bubble.
 */
final readonly class OrderChangeResult
{
    private function __construct(
        public string $word,
        public BadgeTone $tone,
        public string $sentence,
    ) {}

    /** The cell of a change, or null when the run said nothing of the series. */
    public static function of(OrderChange $change): ?self
    {
        $text = trim($change->outcome);
        if ($text === '') {
            return null;
        }
        $warning = $change->outcomeKind === OrderOutcome::WARNING;

        return new self(
            $warning ? 'Warning' : 'Set',
            $warning ? BadgeTone::Warning : BadgeTone::Success,
            preg_match('/[.!?]$/u', $text) === 1 ? $text : $text . '.',
        );
    }
}
