<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/** What the episode map says of a series' files in a provider's order, as one sentence. */
final class EpisodeFitText
{
    public static function sentence(int $atNumber, int $atAnother, int $withoutMatch, int $toReview): string
    {
        if ($atAnother === 0 && $withoutMatch === 0 && $toReview === 0) {
            return $atNumber === 0 ? '' : 'Every episode on disk has the same number there.';
        }
        $parts = [];
        if ($atAnother > 0) {
            $parts[] = CountFormatter::withNoun($atAnother, 'has', 'have') . ' another number there';
        }
        if ($toReview > 0) {
            $parts[] = CountFormatter::withNoun($toReview, 'needs a review', 'need a review');
        }
        if ($withoutMatch > 0) {
            $parts[] = CountFormatter::withNoun($withoutMatch, 'is', 'are') . ' not matched to an episode there';
        }

        return 'Of ' . CountFormatter::withNoun($atNumber + $atAnother + $toReview + $withoutMatch, 'episode', 'episodes') . ' on disk, '
            . ListWords::joined($parts) . '.';
    }
}
