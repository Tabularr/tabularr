<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\TitleSearch;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Web\Http\Request;

/**
 * What an area of Metadata Matches shows: a view, a type, a group, a search, and a page of a page size.
 *
 * The Title Matching area's views are No Match, which a switch splits into the titles with candidates
 * and the titles with none, Moved, Missing with a provider type, such as `missing-thetvdb`, Matched
 * with a provider type, such as `matched-themoviedb`, Set by You, and Hidden. The Episode Matching area's view is Episode Orders, split in
 * groups, and the Media Server Episode Matching area's views are Wrong Episodes and Order Pending, which
 * split the files a media server shows wrong by whether their series still waits under Episode Matching.
 * {@see MatchesArea::ofView()} names the area of each view, and the address is that area's.
 * The type narrows the titles to movies or series, and a Missing view starts on the kinds that need
 * its provider, which the caller passes as the view's start type. The two views of Episodes on
 * Servers can be narrowed to one series. The Compare Providers area's views are Only on TVDB or TMDB,
 * Unlinked Records, and Different Seasons, each for one side, what TheTVDB has and TMDB lacks or
 * the other way, and Unlinked Records can keep only the records that name another record or only
 * those that name none, which its group holds. The search narrows every view to the titles it finds by name, year, folder, or ID, and it stays when the view, the type, or the group changes, because a person who looks
 * for one title looks for it in every view. Every value lives in the query string, so a reload,
 * Back and the pager keep it, and a value the page does not offer reads as the default. A view
 * the address names that is not there, an unknown one or the Missing view of a provider that is
 * turned off, reads as No Match, and the query keeps the name it asked for, so the page can say
 * which view it was and why it is not there. The address of the titles with candidates from when
 * they had a page of their own, `view=review`, opens that half of No Match, so a kept link still works.
 */
final readonly class ReviewMatchesQuery
{
    /**
     * No Match, the view of the titles Tabularr could not match by itself on a provider they need,
     * which the area of Title Matching opens on while nothing else waits.
     */
    public const string NOT_FOUND = 'notfound';

    /** The half of No Match that lists the titles a search found more than one candidate for, undecided. */
    public const string NO_MATCH_CANDIDATES = 'candidates';

    /** The half of No Match that lists the titles a search by the folder's name found nothing for. */
    public const string NO_MATCH_NONE = 'none';

    /** The address of No Match's half with candidates from when that half was a view of its own. */
    private const string CANDIDATES_ADDRESS = 'review';

    /** The prefix of a Missing view, followed by the provider type. */
    public const string MISSING_PREFIX = 'missing-';

    /** The prefix of a Matched view, followed by the provider type. */
    public const string MATCHED_PREFIX = 'matched-';

    /** The view of the title matches a person decided: each match they confirmed and each Not on they chose. */
    public const string YOURS = 'yours';

    /** The view of the titles a person hid. */
    public const string HIDDEN = 'hidden';

    /** The view of the pairs of titles a copy then a delete left. */
    public const string MOVED = 'moved';

    /** The view of the series by the episode order that fits them. */
    public const string ORDERS = 'orders';

    /** Wrong Episodes, the files a media server shows as the wrong episode in series that wait for nothing under Episode Matching. */
    public const string WRONG = 'wrong';

    /** Order Pending, the files a media server shows as the wrong episode in series that wait under Episode Matching. */
    public const string WRONG_WAITING = 'wrong-waiting';

    /** Only on TVDB or TMDB of Compare Providers, the titles one site has and the other lacks. */
    public const string COMPARE_TITLES = 'compare-titles';

    /** Unlinked Records of Compare Providers, the records on one site that do not name the other's. */
    public const string COMPARE_RECORDS = 'compare-records';

    /** Different Seasons of Compare Providers, the series the two sites split in seasons differently. */
    public const string COMPARE_SEASONS = 'compare-seasons';

    /** The group of Hidden that lists the titles a person hid. */
    public const string HIDDEN_TITLES = 'titles';

    /** The group of Hidden that lists the files a person hid on Wrong Episodes or Order Pending. */
    public const string HIDDEN_FILES = 'files';

    /** The groups of Unlinked Records: the records that name another record, and those that name none. */
    public const array RECORD_GROUPS = ['other', 'none'];

    /** The type that narrows nothing. */
    public const string ALL = 'all';

    /** The page's content, which a view, a type or a page is fetched from. */
    public const string PARTIAL_PATH = '/partials/metadata-matches';

    /** The page's content again, answered without a new address. */
    public const string REFRESH_PATH = '/partials/metadata-matches/refresh';

    /** The CSV file of an Episode Orders group. */
    public const string ORDERS_CSV_PATH = '/ui/metadata-matches/episode-orders.csv';

    /** The CSV file of Media Server Matching. */
    public const string WRONG_CSV_PATH = '/ui/metadata-matches/wrong-episodes.csv';

    public string $view;

    public ?MediaKind $kind;

    public int $page;

    public int $pageSize;

    /** The side Compare Providers shows, which every other view keeps as it was. */
    public CompareSide $side;

    /**
     * The half of No Match, the group of Episode Matching, the kind of Media Server Matching, the
     * group of Hidden, or the group of Unlinked Records, '' in any other view. The groups of No Match
     * and of Hidden are '' until the page picks the one that lists something,
     * {@see \App\Web\Services\ProviderMatchReview::noMatchGroup()} and
     * {@see \App\Web\Services\ProviderMatchReview::hiddenGroup()}.
     */
    public string $group;

    /** The one series Media Server Matching is narrowed to, or null. */
    public ?int $titleId;

    /** The text the search field holds, trimmed, or '' when it narrows nothing. */
    public string $search;

    /** The view the address named when it is not there and No Match is shown in its place, or ''. */
    public string $asked;

    /**
     * @param string $type The type, or '' for the view's start type.
     * @param list<string> $providers The provider types a Missing or a Matched view may name.
     * @param array<string, string> $startTypes The type each view starts on, keyed by view, which is `all` for a view not named.
     * @param CompareSide|null $side The side of Compare Providers, or null for the side it opens on.
     */
    public function __construct(string $view = self::NOT_FOUND, string $type = '', int $page = 1, int $pageSize = SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_ROWS, array $providers = [], string $group = '', ?int $titleId = null, string $search = '', private array $startTypes = [], ?CompareSide $side = null)
    {
        $this->search = TitleSearch::of($search)->text ?? '';
        if ($view === self::CANDIDATES_ADDRESS) {
            [$view, $group] = [self::NOT_FOUND, self::NO_MATCH_CANDIDATES];
        }
        $missing = str_starts_with($view, self::MISSING_PREFIX) ? substr($view, strlen(self::MISSING_PREFIX)) : '';
        $matched = str_starts_with($view, self::MATCHED_PREFIX) ? substr($view, strlen(self::MATCHED_PREFIX)) : '';
        $named = $missing . $matched;
        $this->view = ($named !== '' && in_array($named, $providers, true)) || in_array($view, [self::NOT_FOUND, self::YOURS, self::HIDDEN, self::MOVED, self::ORDERS, self::WRONG, self::WRONG_WAITING, self::COMPARE_TITLES, self::COMPARE_RECORDS, self::COMPARE_SEASONS], true) ? $view : self::NOT_FOUND;
        $this->asked = $view !== '' && $view !== $this->view ? $view : '';
        $this->side = $side ?? CompareSide::FIRST;
        $this->group = match ($this->view) {
            self::NOT_FOUND => in_array($group, [self::NO_MATCH_CANDIDATES, self::NO_MATCH_NONE], true) ? $group : '',
            self::ORDERS => (EpisodeOrderGroup::tryFrom($group) ?? EpisodeOrderGroup::Needs)->value,
            self::WRONG, self::WRONG_WAITING => ShownEpisodeKind::tryFrom($group)->value ?? '',
            self::COMPARE_RECORDS => in_array($group, self::RECORD_GROUPS, true) ? $group : '',
            self::HIDDEN => in_array($group, [self::HIDDEN_TITLES, self::HIDDEN_FILES], true) ? $group : '',
            default => '',
        };
        $this->titleId = $this->isWrong() && $titleId !== null && $titleId > 0 ? $titleId : null;
        $kind = MediaKind::tryFrom($type === '' ? $this->startType($this->view) : $type);
        $this->kind = $kind === MediaKind::Music ? null : $kind;
        $this->page = max(1, $page);
        $this->pageSize = in_array($pageSize, SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_SIZES, true)
            ? $pageSize
            : SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_ROWS;
    }

    /**
     * The query a request asks for.
     *
     * @param list<string> $providers The provider types a Missing or a Matched view may name.
     * @param array<string, string> $startTypes The type each view starts on, keyed by view.
     * @param string $view The view to show when the address names none.
     */
    public static function fromRequest(Request $request, array $providers, array $startTypes = [], string $view = self::NOT_FOUND): self
    {
        return new self(
            $request->getStringQuery('view', $view),
            $request->getStringQuery('type'),
            $request->getIntQuery('page', 1),
            $request->getIntQuery('page_size', SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_ROWS),
            $providers,
            $request->getStringQuery('group'),
            $request->getIntQuery('title'),
            $request->getStringQuery('q'),
            $startTypes,
            CompareSide::tryFrom($request->getStringQuery('has')),
        );
    }

    /** The area that lists the view. */
    public function area(): MatchesArea
    {
        return MatchesArea::ofView($this->view);
    }

    /**
     * The page's heading: the area's name, or Hidden, which lists what a person hid under Title
     * Matching and under Media Server Matching, so the name of either area would mislabel half of it.
     */
    public function heading(): string
    {
        return $this->isHidden() ? 'Hidden' : $this->area()->label();
    }

    /** The sentence under the page's heading, which says what the area, or Hidden, is for, with its name marked. */
    public function areaPurposeHtml(): string
    {
        return $this->isHidden()
            ? OptionName::html('Hidden') . ' lists the titles and the files you hid, which no other view of '
                . OptionName::html('Metadata Matches') . ' lists until you unhide them.'
            : $this->area()->purposeHtml();
    }

    /** The type a view starts on: `all`, `movie`, or `series`. */
    public function startType(string $view): string
    {
        return $this->startTypes[$view] ?? self::ALL;
    }

    /** The search that narrows the view, or null when the search field is empty. */
    public function titleSearch(): ?TitleSearch
    {
        return TitleSearch::of($this->search);
    }

    /** The provider type of a Missing view, or null on any other view. */
    public function missingProvider(): ?string
    {
        return str_starts_with($this->view, self::MISSING_PREFIX) ? substr($this->view, strlen(self::MISSING_PREFIX)) : null;
    }

    /** The provider type of a Matched view, or null on any other view. */
    public function matchedProvider(): ?string
    {
        return str_starts_with($this->view, self::MATCHED_PREFIX) ? substr($this->view, strlen(self::MATCHED_PREFIX)) : null;
    }

    /** Whether the view is Set by You. */
    public function isYours(): bool
    {
        return $this->view === self::YOURS;
    }

    /** Whether the view is Hidden. */
    public function isHidden(): bool
    {
        return $this->view === self::HIDDEN;
    }

    /** Whether the view is Hidden's list of the files a person hid. */
    public function isHiddenFiles(): bool
    {
        return $this->view === self::HIDDEN && $this->group === self::HIDDEN_FILES;
    }

    /** Whether the view is Episode Orders. */
    public function isOrders(): bool
    {
        return $this->view === self::ORDERS;
    }

    /** Whether the view is one of Media Server Matching: Wrong Episodes or Order Pending. */
    public function isWrong(): bool
    {
        return $this->view === self::WRONG || $this->view === self::WRONG_WAITING;
    }

    /** Whether the view is one of Compare Providers. */
    public function isCompare(): bool
    {
        return in_array($this->view, [self::COMPARE_TITLES, self::COMPARE_RECORDS, self::COMPARE_SEASONS], true);
    }

    /** Whether the view is No Match. */
    public function isNotFound(): bool
    {
        return $this->view === self::NOT_FOUND;
    }

    /**
     * Whether No Match shows its half with candidates, which it does too while the page has not
     * picked a half yet.
     */
    public function hasCandidates(): bool
    {
        return $this->view === self::NOT_FOUND && $this->group !== self::NO_MATCH_NONE;
    }

    /** The group Episode Orders shows. */
    public function orderGroup(): EpisodeOrderGroup
    {
        return EpisodeOrderGroup::tryFrom($this->group) ?? EpisodeOrderGroup::Needs;
    }

    /**
     * The kinds Media Server Matching shows, among those turned on.
     *
     * @param list<ShownEpisodeKind> $enabled
     * @return list<ShownEpisodeKind>
     */
    public function wrongKinds(array $enabled): array
    {
        return array_values(array_filter($enabled, fn(ShownEpisodeKind $kind): bool => $this->group === '' || $kind->value === $this->group));
    }

    /** Whether the view is Moved. */
    public function isMoved(): bool
    {
        return $this->view === self::MOVED;
    }

    /**
     * The kinds Moved keeps, null for every kind, because a pair can be an album.
     *
     * @return list<MediaKind>|null
     */
    public function movedKinds(): ?array
    {
        return $this->kind === null ? null : [$this->kind];
    }

    /** The type's query value: `all`, `movie` or `series`. */
    public function type(): string
    {
        return $this->kind->value ?? self::ALL;
    }

    /** @return list<MediaKind> The kinds the type keeps. */
    public function kinds(): array
    {
        return $this->kind === null ? [MediaKind::Movie, MediaKind::Series] : [$this->kind];
    }

    /** The same query of another type, on its first page and with no search, for the count of one kind. */
    public function withType(string $type): self
    {
        return new self($this->view, $type, 1, $this->pageSize, $this->providers(), $this->group, $this->titleId, '', $this->startTypes, $this->side);
    }

    /**
     * The same query with another group, and its view, type, series, search, and page as they are.
     * A view the address named that is not there is passed on as the view, as {@see self::withPage()}
     * does, so No Match still says so on the half it opens on.
     */
    public function withGroup(string $group): self
    {
        return new self($this->asked !== '' ? $this->asked : $this->view, $this->type(), $this->page, $this->pageSize, $this->providers(), $group, $this->titleId, $this->search, $this->startTypes, $this->side);
    }

    /** The same query in another view, with its type, group, series, search, and page as they are. */
    public function withView(string $view): self
    {
        return new self($view, $this->type(), $this->page, $this->pageSize, $this->providers(), $this->group, $this->titleId, $this->search, $this->startTypes, $this->side);
    }

    /**
     * The same query on another page. A view the address named that is not there is passed on as
     * the view, which reads as No Match again, so every page of No Match still says so.
     */
    public function withPage(int $page): self
    {
        return new self($this->asked !== '' ? $this->asked : $this->view, $this->type(), $page, $this->pageSize, $this->providers(), $this->group, $this->titleId, $this->search, $this->startTypes, $this->side);
    }

    /**
     * The address of the view's area for this query with some values changed, defaults left
     * out but the view, because an area's bare address picks its view by what waits. A change
     * of view, type, or search goes back to the first page, and a change of view starts on that
     * view's own type. A `page_size` of null leaves the size out, for the page size control that
     * sends its own, and a `q` of null leaves the search out, for the search field that sends
     * its own.
     *
     * The side of Compare Providers is written only for a view of Compare Providers, and only when
     * it is not the side Compare Providers opens on.
     *
     * @param array{view?: string, type?: string, group?: string, title?: int, page?: int|string, page_size?: null, q?: string|null, has?: CompareSide} $changes
     */
    public function url(array $changes = [], bool $partial = false): string
    {
        $reset = isset($changes['view']) || isset($changes['type']) || isset($changes['group']) || isset($changes['title']) || isset($changes['has']) || array_key_exists('q', $changes);
        $view = $changes['view'] ?? $this->view;
        $values = [
            'view'      => $view,
            'type'      => $changes['type'] ?? (isset($changes['view']) ? $this->startType($view) : $this->type()),
            'group'     => $changes['group'] ?? (isset($changes['view']) ? '' : $this->group),
            'title'     => $changes['title'] ?? (isset($changes['view']) ? 0 : (int) $this->titleId),
            'q'         => array_key_exists('q', $changes) ? $changes['q'] : $this->search,
            'has'       => in_array($view, [self::COMPARE_TITLES, self::COMPARE_RECORDS, self::COMPARE_SEASONS], true) ? ($changes['has'] ?? $this->side)->value : null,
            'page'      => $changes['page'] ?? ($reset ? 1 : $this->page),
            'page_size' => array_key_exists('page_size', $changes) ? null : $this->pageSize,
        ];
        $defaults = ['view' => null, 'type' => $this->startType($view), 'group' => '', 'title' => 0, 'q' => '', 'has' => CompareSide::FIRST->value, 'page' => 1, 'page_size' => SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_ROWS];
        $query = [];
        foreach ($values as $name => $value) {
            if ($value !== null && ($defaults[$name] === null || (string) $value !== (string) $defaults[$name])) {
                $query[$name] = (string) $value;
            }
        }
        $path = $partial ? self::PARTIAL_PATH : MatchesArea::ofView($view)->path();

        // The `{page}` template the pager fills in stays readable.
        return $path . '?' . str_replace('%7Bpage%7D', '{page}', http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * The address of No Match that keeps the view the address named in place of No Match's own,
     * for a redirect from another area or from an old address, so the page it opens still says
     * which view was asked for. It is the view's own address when the view is there.
     */
    public function askedUrl(): string
    {
        return $this->asked === '' ? $this->url() : $this->url(['view' => $this->asked]);
    }

    /**
     * The address of the CSV file of Episode Orders or of a view of Media Server Matching, with the
     * view, the group, the one series, and the search the page shows, so the file holds the rows
     * on screen, or null in a view that has no CSV file.
     */
    public function csvUrl(): ?string
    {
        $path = match ($this->view) {
            self::ORDERS => self::ORDERS_CSV_PATH,
            self::WRONG, self::WRONG_WAITING => self::WRONG_CSV_PATH,
            default => null,
        };
        if ($path === null) {
            return null;
        }
        $query = array_filter(['view' => $this->view === self::WRONG_WAITING ? $this->view : '', 'group' => $this->group, 'title' => (string) $this->titleId, 'q' => $this->search], static fn(string $value): bool => $value !== '');

        return $query === [] ? $path : $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The address that draws this query again without moving the address bar, for the counts
     * that follow a decision or a scan while the rows stay as they are.
     */
    public function refreshUrl(): string
    {
        return self::REFRESH_PATH . substr($this->url(partial: true), strlen(self::PARTIAL_PATH));
    }

    /** @return list<string> The provider type a Missing or a Matched view names, so a copy of the query keeps the view. */
    private function providers(): array
    {
        $named = $this->missingProvider() ?? $this->matchedProvider();

        return $named === null ? [] : [$named];
    }
}
