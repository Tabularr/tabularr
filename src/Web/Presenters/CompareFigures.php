<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * The counts of Compare Providers for both sides, which the Matches list and the overview's card
 * draw: how many titles each side's Only on TVDB or TMDB, Unlinked Records, and Different Seasons list.
 * Nothing here waits for the person, so none of these counts reaches the top bar.
 */
final readonly class CompareFigures
{
    /** @param array<string, array<string, int>> $counts Each side's count of each view, keyed by side and then by view. */
    public function __construct(private array $counts) {}

    /** The count of one view on one side. */
    public function count(CompareSide $side, string $view): int
    {
        return $this->counts[$side->value][$view] ?? 0;
    }

    /**
     * The sentence of the Suggested box of Compare Providers for one side, which names the first
     * of its views that lists something, or '' while none does.
     */
    public function suggestion(CompareSide $side): string
    {
        [$view] = $this->opens($side);
        $count = $this->count($side, $view);
        $has = $side->hasLabel();
        $lacks = $side->lacksLabel();
        $number = $count === 1 ? 'the' : 'the ' . CountFormatter::format($count);

        return match (true) {
            $count === 0 => '',
            $view === ReviewMatchesQuery::COMPARE_TITLES => 'Start with ' . $number . ' ' . CountFormatter::noun($count, 'title', 'titles') . ' that ' . $has . ' has and ' . $lacks . ' lacks.',
            $view === ReviewMatchesQuery::COMPARE_RECORDS => 'Start with ' . $number . ' ' . $lacks . ' ' . CountFormatter::noun($count, 'record that does not', 'records that do not') . ' name the right ' . $has . ' record.',
            $side === CompareSide::Tvdb => 'Start with ' . $number . ' series whose seasons no TMDB order splits as TVDB does.',
            default => 'Start with ' . $number . ' series whose seasons TVDB splits differently.',
        };
    }

    /**
     * The lines of one side on the overview's card of Compare Providers, one for each view, in the
     * form for one and the form for more.
     *
     * @return list<MatchesCount>
     */
    public function lines(CompareSide $side): array
    {
        $has = $side->hasLabel();
        $lacks = $side->lacksLabel();

        return [
            new MatchesCount($this->count($side, ReviewMatchesQuery::COMPARE_TITLES), 'title is on ' . $has . ' and not on ' . $lacks . '.', 'titles are on ' . $has . ' and not on ' . $lacks . '.'),
            new MatchesCount($this->count($side, ReviewMatchesQuery::COMPARE_RECORDS), $lacks . ' record does not name the right ' . $has . ' record.', $lacks . ' records do not name the right ' . $has . ' record.'),
            $side === CompareSide::Tvdb
                ? new MatchesCount($this->count($side, ReviewMatchesQuery::COMPARE_SEASONS), 'series has seasons that no TMDB order splits as TVDB does.', 'series have seasons that no TMDB order splits as TVDB does.')
                : new MatchesCount($this->count($side, ReviewMatchesQuery::COMPARE_SEASONS), 'series has seasons that TVDB splits differently.', 'series have seasons that TVDB splits differently.'),
        ];
    }

    /**
     * The view the Suggested box names for one side, which the area's own address opens: the
     * first view that lists something, or the first view while none does.
     *
     * @return array{0: string, 1: string}
     */
    public function opens(CompareSide $side): array
    {
        foreach ([ReviewMatchesQuery::COMPARE_TITLES, ReviewMatchesQuery::COMPARE_RECORDS, ReviewMatchesQuery::COMPARE_SEASONS] as $view) {
            if ($this->count($side, $view) > 0) {
                return [$view, ''];
            }
        }

        return [ReviewMatchesQuery::COMPARE_TITLES, ''];
    }
}
