<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;

/**
 * Where one series' card stands on Episode Matching, which a button outside the card opens, because
 * a series' episode order is changed only on its card: the view of the group the series is in, with
 * the series found by its TMDB ID, else its TheTVDB ID, else its title and year, as
 * {@see EpisodeOrderReviewRow::matchesPlace()} finds it for the Order tab. A series that no view of
 * Episode Matching lists, because Tabularr has not grouped it or keeps it in no group a view shows,
 * gets no address, and `why` says so in one sentence the place shows instead of the button.
 */
final readonly class EpisodeMatchingPlace
{
    /** The name of the button, which says where it goes. */
    public const string LABEL = 'Open in Episode Matching';

    /** The sentence a place shows when no view of Episode Matching lists the series. */
    public const string NOT_LISTED = 'Episode Matching does not list this series yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB.';

    private function __construct(
        public string $url,
        public string $tooltip,
        public string $why,
    ) {}

    /**
     * The place of a series in the group the stored grouping gives it, or of one in no group.
     *
     * @param string $group The series' stored group, such as `switch`, or '' for none.
     */
    public static function of(string $group, string $title, ?int $year, string $tmdbId, string $tvdbId): self
    {
        $listed = EpisodeOrderGroup::tryFrom($group);
        if ($listed === null || !$listed->isStored()) {
            return new self('', '', self::NOT_LISTED);
        }
        [$search, $found] = match (true) {
            $tmdbId !== '' => ['tmdb-' . $tmdbId, 'its TMDB ID'],
            $tvdbId !== '' => ['tvdb-' . $tvdbId, 'its TVDB ID'],
            default        => [trim($title . ' ' . ($year ?? '')), 'its title and year'],
        };

        return new self(
            (new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $listed->value, search: $search))->url(),
            'Opens ' . MatchesViewName::group($listed) . NameMark::fromStars(' on the *Metadata Matches* page, with this series found by ') . $found . ', where you change its episode order on its card',
            '',
        );
    }

    /** Whether a view of Episode Matching lists the series, so the place shows the button. */
    public function listed(): bool
    {
        return $this->url !== '';
    }

    /**
     * What a menu that the browser builds reads: the address and the tooltip of the button, or the
     * sentence that says why there is none.
     *
     * @return array{url: string, tooltip: string}|array{why: string}
     */
    public function toArray(): array
    {
        return $this->listed() ? ['url' => $this->url, 'tooltip' => $this->tooltip] : ['why' => $this->why];
    }
}
