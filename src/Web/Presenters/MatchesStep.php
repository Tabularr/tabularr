<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * One area's card on the Metadata Matches overview: its lines of counts, the notes that say why it
 * counts less than it could, a progress bar with its sentence, and what waits in it.
 *
 * A card with nothing waiting reads "Nothing waiting" and keeps its button, because every area is
 * always open, except a card whose area needs a connection that is not there, which says what it
 * needs in their place. The first line that waits gives the area's suggestion, the one sentence its
 * Suggested box shows, and the overview's when the card is the first with something waiting.
 */
final readonly class MatchesStep
{
    /**
     * @param list<MatchesCount> $counts The lines of counts, those that wait first.
     * @param list<MatchesNote> $notes
     * @param list<array{0: int, 1: string}> $progress The bar's segments, each a count and `accent` or `accent-soft`, none when the card has no bar.
     * @param int $total The count the whole bar stands for.
     * @param string $progressText The sentence under the bar, or the card's sentence when it has none.
     * @param string $servers The sentence that splits the wrong files by media server, or ''.
     * @param string $suggestion The sentence that says what to do first in the area, or '' when nothing waits.
     * @param array{0: string, 1: string} $noun What the area's waiting count counts, for one and for more.
     * @param array{0: string, 1: string}|array{} $opens The view and group that list what the suggestion names, which the area's address opens, or none while nothing waits.
     * @param string $needs What the area needs while no connection serves it, such as "Needs a media server", or ''.
     */
    public function __construct(
        public MatchesArea $area,
        public array $counts,
        public array $notes = [],
        public array $progress = [],
        public int $total = 0,
        public string $progressText = '',
        public string $servers = '',
        public string $suggestion = '',
        public array $noun = ['title', 'titles'],
        public array $opens = [],
        public string $needs = '',
    ) {}

    /** What waits in the area, which is the sum of its lines that wait. */
    public function waiting(): int
    {
        return array_sum(array_map(static fn(MatchesCount $count): int => $count->waits() ? $count->count : 0, $this->counts));
    }

    /** The tone of what waits in the area: the tone of its first line that waits, or quiet. */
    public function tone(): MatchesTone
    {
        foreach ($this->counts as $count) {
            if ($count->waits()) {
                return $count->tone;
            }
        }

        return MatchesTone::Quiet;
    }

    /**
     * The lines that hold something, in their order.
     *
     * @return list<MatchesCount>
     */
    public function shownCounts(): array
    {
        return array_values(array_filter($this->counts, static fn(MatchesCount $count): bool => $count->count > 0));
    }

    /** What waits, as the top bar's tooltip ends it, such as "28 titles wait under Title Matching". */
    public function waitingText(): string
    {
        $waiting = $this->waiting();

        return CountFormatter::withNoun($waiting, $this->noun[0], $this->noun[1]) . ($waiting === 1 ? ' waits' : ' wait') . ' under ' . $this->area->label();
    }
}
