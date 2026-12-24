<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TitleYear;
use App\ImageCache\ArtworkCacheEntry;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Library\Models\ArtworkKind;
use App\Library\TitleNames\TitleNameRepository;
use App\Library\ValueObjects\ScanGates;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\ProviderSetup\ProviderTextServers;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderGoneMatches;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\MetadataProvider\MetadataProviderMatchDecisions;
use App\MetadataProvider\MetadataProviderMatching;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\MetadataProvider\Models\PersonDecision;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\MetadataProvider\RequiredProviders;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Presenters\YourMatchRow;

/**
 * Metadata Matches and the detail panel's Match block: the titles waiting with their candidates,
 * each provider's match state for one title, and the actions a person takes on them.
 *
 * No Match and the top bar count ask only about the providers {@see RequiredProviders}
 * names for a title's kind, so changing that setting changes both at once, and they ask about
 * none while {@see MetadataProviderMatching} says matching is off. An action records
 * the decision through {@see MetadataProviderMatchDecisions} and queues a Get Latest from that
 * provider scoped to the title's folder, so the request never waits on the provider.
 */
class ProviderMatchReview
{
    /** The shape of the stored title figures, raised whenever a figure is added or changes its form. */
    private const int FIGURES_SHAPE = 3;

    public function __construct(
        private readonly MetadataProviderMatchRepository $matches,
        private readonly MetadataProviderMatchDecisions $decisions,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly MetadataProviderTitleRepository $rows,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MetadataProviderTitlesRegistry $titlesRegistry,
        private readonly MetadataProviderArtworkRegistry $artworkRegistry,
        private readonly ProviderAvailability $availability,
        private readonly ConnectionRepository $connectionRepository,
        private readonly LibraryScanService $scans,
        private readonly ArtworkCacheStore $artworkCache,
        private readonly MatchEvidenceRepository $evidence,
        private readonly TitleNameRepository $titleNames,
        private readonly TitleArtworkUrls $artworkUrls,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly EpisodeOrderReview $orders,
        private readonly WrongEpisodeReview $wrong,
        private readonly MetadataProviderMatching $matching,
        private readonly MetadataProviderGoneMatches $goneMatches,
        private readonly SharedCounts $kept,
        private readonly ProviderTextServers $providerText,
        private readonly TitleManagerLinks $managerLinks,
    ) {}

    /**
     * One page of a Metadata Matches view, each title with what the files say of it and its
     * candidates, and the view's total under the query's type and search.
     *
     * No Match lists the titles Tabularr could not match by itself on a provider their kind needs,
     * in two halves the query's group chooses: the titles in review there, which have candidates,
     * oldest attempt first, and the titles whose search found nothing there, by title. Its `groups`
     * count each half of the whole library, which its switch shows, and `elsewhere` counts the half
     * not shown under the query's type and search, for the line that points to it. Set
     * by You lists the title matches a person decided on a usable provider, newest first. A
     * Missing view lists every title of the type that no connection of the provider holds a
     * fetched row for, by title. Hidden lists the titles a person hid that are still missing the
     * provider, and no other view lists them. Episode Orders lists a group of series
     * through {@see EpisodeOrderReview}, and the two views of Media Server Matching the files a
     * media server shows wrong through {@see WrongEpisodeReview}, split by whether their series
     * waits under Episode Matching.
     *
     * While neither TMDB nor TVDB has a usable connection, every group of Episode Matching lists and
     * counts no series, as {@see MatchesOverview} counts none in it, and `episodes` is false, so the
     * page says that Episode Matching needs TMDB or TVDB. Nothing stored in a group is read or
     * removed then, so each group lists its series again once either provider is usable.
     *
     * The query's search narrows the rows of the view shown, and its total and pages with them,
     * while each group's count stays the whole group's. The counts of every view are the Matches
     * list's, which {@see MatchesOverview} reads.
     *
     * A view of Title Matching also counts each kind of the whole view, with no search, for its heading
     * and its toggle, because the type shown may hold none of the view, as Missing TheTVDB on
     * series often does while it lists only movies. A view of Media Server Matching counts the
     * files of its kinds in `groups`, of the one series it may be narrowed to, and in `whole`
     * the files of the whole view, which the count beside its name shows as the Matches list does.
     *
     * `absent` is the sentence that says which view the address named and why it is not there,
     * when No Match is shown in its place, and '' otherwise.
     *
     * @return Result<array{rows: list<ReviewMatchRow>, orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, chosen: list<array{choice: PersonOrderChoice, provider: string, poster: string}>, wrong: list<array{row: ShownEpisodeRow, link: string}>, yours: list<YourMatchRow>, seriesFiles?: array<int, int>, groups: array<string, int>, whole: int, kinds: array<string, int>, series: string, total: int, page: int, pages: int, label: string, episodes: bool, absent: string, elsewhere?: int}>
     */
    public function page(ReviewMatchesQuery $query): Result
    {
        $episodes = $this->orders->available();
        if ($query->isOrders() && !$episodes) {
            return Result::successWithArray([
                'rows' => [], 'orders' => [], 'changes' => [], 'chosen' => [], 'wrong' => [], 'yours' => [], 'groups' => [], 'whole' => 0, 'kinds' => [], 'series' => '',
                'total' => 0, 'page' => 1, 'pages' => 1, 'label' => $this->viewLabel($query), 'episodes' => false, 'absent' => $this->absentView($query->asked),
            ], 'Episode Matching needs TMDB or TVDB, so it lists no series.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $services = $this->services();
        $groups = [];
        $whole = 0;
        $series = '';
        if ($query->isOrders()) {
            $orders = $this->orders->counts();
            if ($orders->isFailure()) {
                return $orders;
            }
            $groups = $orders->getValue();
        }
        $serverHalves = [];
        if ($query->isWrong()) {
            $split = $this->orders->serverGroups($this->wrong->kinds());
            if ($split->isFailure()) {
                return $split;
            }
            $serverHalves = $split->getValue();
            // No halves while every kind of wrong file is off, so the page says where to turn one on.
            $groups = $this->wrong->kinds() === [] ? [] : [EpisodeOrderGroup::Switch->value => 0, EpisodeOrderGroup::Needs->value => 0];
            foreach ($serverHalves as $titleId => $half) {
                if ($query->titleId === null || $query->titleId === $titleId) {
                    $groups[$half] = ($groups[$half] ?? 0) + 1;
                }
            }
            $whole = count($serverHalves);
            if ($query->titleId !== null) {
                $name = $this->wrong->seriesName($query->titleId);
                if ($name->isFailure()) {
                    return $name;
                }
                $series = $name->getValue() !== '' ? $name->getValue() : 'A series that is gone';
            }
        }
        $search = $query->titleSearch();
        $schemes = $this->ownSchemes($services);
        $elsewhere = null;
        if ($query->isNotFound()) {
            $halves = $this->noMatchGroups();
            if ($halves->isFailure()) {
                return $halves;
            }
            $groups = $halves->getValue();
            $other = $this->viewTotal($services, $schemes, $query->withGroup($query->hasCandidates() ? ReviewMatchesQuery::NO_MATCH_NONE : ReviewMatchesQuery::NO_MATCH_CANDIDATES), [], $search);
            if ($other->isFailure()) {
                return $other;
            }
            $elsewhere = $other->getValue();
        }
        if ($query->isHidden()) {
            $hiddenGroups = $this->hiddenGroups($services, $schemes);
            if ($hiddenGroups->isFailure()) {
                return $hiddenGroups;
            }
            $groups = $hiddenGroups->getValue();
            $whole = array_sum($groups);
        }
        $found = $this->viewTotal($services, $schemes, $query, $groups, $search);
        if ($found->isFailure()) {
            return $found;
        }
        $total = $found->getValue();
        $kinds = [];
        if (!$query->isOrders() && !$query->isWrong() && !$query->isHiddenFiles()) {
            foreach ([MediaKind::Movie, MediaKind::Series] as $kind) {
                $count = $this->viewTotal($services, $schemes, $query->withType($kind->value), [], null);
                if ($count->isFailure()) {
                    return $count;
                }
                $kinds[$kind->value] = $count->getValue();
            }
        }
        $pages = max(1, (int) ceil($total / $query->pageSize));
        $page = min($query->page, $pages);
        $offset = ($page - 1) * $query->pageSize;
        $model = [
            'rows' => [], 'orders' => [], 'changes' => [], 'chosen' => [], 'wrong' => [], 'yours' => [], 'groups' => $groups, 'whole' => $whole, 'kinds' => $kinds, 'series' => $series,
            'total' => $total, 'page' => $page, 'pages' => $pages, 'label' => $this->viewLabel($query), 'episodes' => $episodes,
            'absent' => $this->absentView($query->asked),
        ] + ($elsewhere === null ? [] : ['elsewhere' => $elsewhere]);
        if ($query->isOrders() && $query->orderGroup() === EpisodeOrderGroup::Chosen) {
            $chosen = $this->orders->chosen($query->pageSize, $offset, $search);

            if ($chosen->isFailure()) {
                return $chosen;
            }
            $posters = $this->artworkUrls->posters(array_map(static fn(PersonOrderChoice $choice): int => $choice->titleId, $chosen->getValue()));

            return Result::successWithArray(['chosen' => array_map(
                fn(PersonOrderChoice $choice): array => ['choice' => $choice, 'provider' => self::label($choice->service), 'poster' => $posters[$choice->titleId] ?? ''],
                $chosen->getValue(),
            )] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($query->isOrders() && $query->orderGroup() === EpisodeOrderGroup::Changed) {
            $changes = $this->orders->changes($query->pageSize, $offset, $search);

            return $changes->isFailure()
                ? $changes
                : Result::successWithArray(['changes' => $changes->getValue()] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($query->isOrders()) {
            $orders = $this->orders->page($query->orderGroup(), $query->pageSize, $offset, $search);

            return $orders->isFailure()
                ? $orders
                : Result::successWithArray(['orders' => $orders->getValue()] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($query->isHiddenFiles()) {
            $files = $this->wrong->hiddenPage($query->pageSize, $offset, $search);
            $seriesFiles = $files->isFailure() ? $files : $this->wrong->seriesFiles($this->wrong->kinds(), $files->getValue(), hidden: true);

            return $seriesFiles->isFailure()
                ? $seriesFiles
                : Result::successWithArray(['wrong' => $files->getValue(), 'seriesFiles' => $seriesFiles->getValue()] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($query->isWrong()) {
            $cards = $this->orders->serverPage($query->serverHalf(), $this->wrong->kinds(), $query->pageSize, $offset, $search, $query->titleId);

            return $cards->isFailure()
                ? $cards
                : Result::successWithArray(['orders' => $cards->getValue()['rows']] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($query->isYours()) {
            $decisions = $this->choices->decisionsPage(array_keys($services), $query->kinds(), $query->pageSize, $offset, $search);

            if ($decisions->isFailure()) {
                return $decisions;
            }
            $posters = $this->artworkUrls->posters(array_map(static fn(PersonDecision $decision): int => $decision->titleId, $decisions->getValue()));

            return Result::successWithArray(['yours' => array_map(
                static fn(PersonDecision $decision): YourMatchRow => new YourMatchRow($decision, self::label($decision->service), $posters[$decision->titleId] ?? ''),
                $decisions->getValue(),
            )] + $model, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $missing = $query->missingProvider();
        $connectionIds = $missing === null ? null : ($services[$missing] ?? null);
        $matched = $query->matchedProvider();
        $matchedIds = $matched === null ? null : ($services[$matched] ?? null);
        $listed = match (true) {
            $query->isHidden()     => $this->matches->hiddenPage($services, $query->kinds(), $query->pageSize, $offset, $search, $schemes),
            $matchedIds !== null && $matched !== null => $this->matches->matchedPage($matched, $matchedIds, $query->kinds(), $query->pageSize, $offset, $search, $schemes),
            $query->isNotFound() && !$query->hasCandidates() => $this->matches->notFoundPage($this->notFoundScope($services, $query->kinds()), $query->pageSize, $offset, $search),
            $connectionIds !== null && $missing !== null => $this->matches->missingPage($missing, $connectionIds, $query->kinds(), $query->pageSize, $offset, $search, $schemes),
            default                => $this->matches->reviewPage($this->reviewScope($services, $query->kinds()), $query->pageSize, $offset, $search),
        };
        if ($listed->isFailure()) {
            return $listed;
        }
        $rows = $this->rowsOf($listed->getValue(), $services, $missing !== null || $query->isHidden() || ($query->isNotFound() && !$query->hasCandidates()), $matched !== null);
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            ['rows' => $rows->getValue()] + $model,
            NameMark::fromStars('*Metadata Matches* read.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sentence that says which view an address named and why it is not there, while No Match
     * is shown in its place: the Missing or the Matched view of a provider is not there while the
     * provider is turned off, and any other name is a view Metadata Matches does not have. '' for an
     * address that named no such view.
     */
    private function absentView(string $asked): string
    {
        if ($asked === '') {
            return '';
        }
        foreach ([ReviewMatchesQuery::MISSING_PREFIX => 'Missing ', ReviewMatchesQuery::MATCHED_PREFIX => 'Matched '] as $prefix => $name) {
            $type = str_starts_with($asked, $prefix) ? substr($asked, strlen($prefix)) : '';
            if ($type !== '' && $this->titlesRegistry->forType($type) !== null) {
                $label = self::label($type);

                return NameMark::fromStars('The address names the *Title*: ') . $name . $label . ' view, which is not there while ' . $label . ' is turned off, so ' . MatchesViewName::qualified(ReviewMatchesQuery::NOT_FOUND) . ' is shown in its place.';
            }
        }

        return NameMark::fromStars('The address names a view that *Metadata Matches* does not have, so ') . MatchesViewName::qualified(ReviewMatchesQuery::NOT_FOUND) . ' is shown in its place.';
    }

    /** The name of the view the query shows, as the Matches list names it. */
    public function viewLabel(ReviewMatchesQuery $query): string
    {
        $provider = $query->missingProvider() ?? $query->matchedProvider();

        return MatchesViewName::label($query->view, $query->isOrders() ? $query->orderGroup()->value : '', $provider === null ? '' : self::label($provider), $query->isCompare() ? $query->side : null);
    }

    /**
     * The counts of the Title Matching area that the Metadata Matches overview and the Matches list draw, of
     * the whole library: the titles of No Match with candidates, those not found by provider, each provider's Missing split by
     * whether the title's kind needs the provider, Hidden, the movies and series of
     * the library, those that lack a match their kind needs, and each provider's Matched view.
     *
     * Without `$full`, it reads only what can wait, for the top bar: both halves of No Match, and, while Match Titles by Name is off, each provider's titles of a kind that needs
     * it, and every other count reads 0. Matched waits for nothing, so it is read only in full.
     *
     * The counts take about 300 ms on a large library, and the overview, the Matches list and the
     * top bar read them on every page of Metadata Matches, so they are stored once for every
     * worker in {@see SharedCounts} and kept until a table they read changes. The settings and the
     * connections they follow are part of the key.
     *
     * @return Result<array{toDecide: int, notFound: array<string, int>, hidden: int, missing: list<array{service: string, label: string, count: int, needed: int, unneeded: array<string, int>, fetchFailed: int}>, titles: int, lacking: int, matched: list<array{service: string, label: string, count: int}>, yours: int}>
     */
    public function titleFigures(bool $full = true): Result
    {
        $services = $this->services();
        $schemes = $this->ownSchemes($services);
        $needed = $this->neededKinds($services);
        $neededNames = array_map(static fn(array $kinds): array => array_map(static fn(MediaKind $kind): string => $kind->value, $kinds), $needed);
        // A stored value outlives an update, so the key names the shape of the figures, and a value
        // of another shape, such as one without Set by You, is counted again rather than read.
        $key = 'title-figures:' . self::FIGURES_SHAPE . ':' . (Json::encodeValue([$full, $this->matching->isOn(), $services, $schemes, $neededNames]) ?? '');
        $counted = $this->kept->remember($key, fn(): Result => $this->countTitles($full, $services, $schemes, $needed));
        if ($counted->isFailure()) {
            return $counted;
        }

        return $counted;
    }

    /**
     * The counts {@see titleFigures()} keeps.
     *
     * @param array<string, non-empty-list<int>> $services
     * @param array<string, string> $schemes
     * @param array<string, list<MediaKind>> $needed
     * @return Result<array{toDecide: int, notFound: array<string, int>, hidden: int, missing: list<array{service: string, label: string, count: int, needed: int, unneeded: array<string, int>, fetchFailed: int}>, titles: int, lacking: int, matched: list<array{service: string, label: string, count: int}>, yours: int}>
     */
    private function countTitles(bool $full, array $services, array $schemes, array $needed): Result
    {
        $all = [MediaKind::Movie, MediaKind::Series];
        $toDecide = $this->matches->reviewCount($this->reviewScope($services, $all));
        if ($toDecide->isFailure()) {
            return $toDecide;
        }
        $notFound = $this->matches->missingCounts($this->notFoundScope($services, $all), MetadataProviderMatchRepository::ONLY_NOT_FOUND);
        if ($notFound->isFailure()) {
            return $notFound;
        }
        $notFoundByLabel = [];
        foreach ($notFound->getValue() as $service => $count) {
            $notFoundByLabel[self::label($service)] = $count;
        }
        if (!$full) {
            $missing = [];
            foreach ($this->matching->isOn() ? [] : $services as $service => $connectionIds) {
                $count = ($needed[$service] ?? []) === [] ? Result::successWithInt(0) : $this->matches->missingCount($service, $connectionIds, $needed[$service], null, $schemes);
                if ($count->isFailure()) {
                    return $count;
                }
                $missing[] = ['service' => $service, 'label' => self::label($service), 'count' => $count->getValue(), 'needed' => $count->getValue(), 'unneeded' => [], 'fetchFailed' => 0];
            }

            return Result::successWithArray(
                ['toDecide' => $toDecide->getValue(), 'notFound' => $notFoundByLabel, 'hidden' => 0, 'missing' => $missing, 'titles' => 0, 'lacking' => 0, 'matched' => [], 'yours' => 0],
                'Titles waiting counted.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $fetchFailed = $this->matches->missingCounts(array_map(static fn(array $ids): array => [$ids, $all], $services), MetadataProviderMatchRepository::ONLY_FETCH_FAILED);
        if ($fetchFailed->isFailure()) {
            return $fetchFailed;
        }
        $missing = [];
        foreach ($services as $service => $connectionIds) {
            $byKind = [];
            foreach ($all as $kind) {
                $count = $this->matches->missingCount($service, $connectionIds, [$kind], null, $schemes);
                if ($count->isFailure()) {
                    return $count;
                }
                $byKind[$kind->value] = $count->getValue();
            }
            $neededKinds = array_map(static fn(MediaKind $kind): string => $kind->value, $needed[$service] ?? []);
            $missing[] = [
                'service'     => $service,
                'label'       => self::label($service),
                'count'       => array_sum($byKind),
                'needed'      => array_sum(array_intersect_key($byKind, array_flip($neededKinds))),
                'unneeded'    => array_diff_key($byKind, array_flip($neededKinds)),
                'fetchFailed' => $fetchFailed->getValue()[$service] ?? 0,
            ];
        }
        $matched = [];
        foreach ($services as $service => $connectionIds) {
            $count = $this->matches->matchedCount($service, $connectionIds, $all, null, $schemes);
            if ($count->isFailure()) {
                return $count;
            }
            $matched[] = ['service' => $service, 'label' => self::label($service), 'count' => $count->getValue()];
        }
        $yours = $this->choices->decisionsCount(array_keys($services), $all);
        if ($yours->isFailure()) {
            return $yours;
        }
        $hidden = $this->matches->hiddenCount($services, $all, null, $schemes);
        $titles = $this->matches->titlesCount();
        $lackingScope = [];
        foreach ($services as $service => $connectionIds) {
            $lackingScope[$service] = [$connectionIds, $needed[$service] ?? []];
        }
        $lacking = $this->matches->lackingCount($lackingScope, $schemes);
        if ($hidden->isFailure()) {
            return $hidden;
        }
        if ($titles->isFailure()) {
            return $titles;
        }
        if ($lacking->isFailure()) {
            return $lacking;
        }

        return Result::successWithArray([
            'toDecide' => $toDecide->getValue(),
            'notFound' => $notFoundByLabel,
            'hidden'   => $hidden->getValue(),
            'missing'  => $missing,
            'titles'   => $titles->getValue(),
            'lacking'  => $lacking->getValue(),
            'matched'  => $matched,
            'yours'    => $yours->getValue(),
        ], 'Titles counted for the overview.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The type each Missing view starts on, keyed by view: the one kind that needs the provider,
     * or every kind when both do, so Missing TheTVDB starts on series under the default settings,
     * because a movie does not need TheTVDB.
     *
     * @return array<string, string>
     */
    public function startTypes(): array
    {
        $types = [];
        foreach ($this->neededKinds($this->services()) as $service => $kinds) {
            $types[ReviewMatchesQuery::MISSING_PREFIX . $service] = count($kinds) === 1 ? $kinds[0]->value : ReviewMatchesQuery::ALL;
        }

        return $types;
    }

    /**
     * The half of Media Server: No Match that lists one series, `switch` for Wrong Order or `needs`
     * for No Perfect Match, or '' while no media server shows a file of it wrong or the halves
     * cannot be read. Media Server: No Match narrowed to one series opens on this half, so the page
     * never lists the series under the name and the count of the other half.
     */
    public function serverHalfOf(int $titleId): string
    {
        $groups = $this->orders->serverGroups($this->wrong->kinds())->log($this->resultHandler, __METHOD__);

        return $groups->isSuccess() ? $groups->getValue()[$titleId] ?? '' : '';
    }

    /**
     * The half No Match opens on when the address names none: the titles with candidates, unless
     * none has candidates and a title has none, so the page opens on what it holds.
     */
    public function noMatchGroup(): string
    {
        $groups = $this->noMatchGroups()->log($this->resultHandler, __METHOD__);

        return $groups->isSuccess() && ($groups->getValue()[ReviewMatchesQuery::NO_MATCH_CANDIDATES] ?? 0) === 0 && ($groups->getValue()[ReviewMatchesQuery::NO_MATCH_NONE] ?? 0) > 0
            ? ReviewMatchesQuery::NO_MATCH_NONE
            : ReviewMatchesQuery::NO_MATCH_CANDIDATES;
    }

    /**
     * How many titles each half of No Match lists, of the whole library, which its switch counts,
     * from the figures the Matches list counts them by, so the two always agree.
     *
     * @return Result<array{candidates: int, none: int}>
     */
    private function noMatchGroups(): Result
    {
        $figures = $this->titleFigures(false);
        if ($figures->isFailure()) {
            return $figures;
        }

        return Result::successWithArray([
            ReviewMatchesQuery::NO_MATCH_CANDIDATES => $figures->getValue()['toDecide'],
            ReviewMatchesQuery::NO_MATCH_NONE       => array_sum($figures->getValue()['notFound']),
        ], NameMark::fromStars('Title: No *Match* counted.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The group Hidden opens on when the address names none: the hidden titles, unless no title
     * is hidden and a file is, so a person who hid only files finds them on the first look.
     */
    public function hiddenGroup(): string
    {
        $services = $this->services();
        $groups = $this->hiddenGroups($services, $this->ownSchemes($services))->log($this->resultHandler, __METHOD__);

        return $groups->isSuccess() && ($groups->getValue()[ReviewMatchesQuery::HIDDEN_TITLES] ?? 0) === 0 && ($groups->getValue()[ReviewMatchesQuery::HIDDEN_FILES] ?? 0) > 0
            ? ReviewMatchesQuery::HIDDEN_FILES
            : ReviewMatchesQuery::HIDDEN_TITLES;
    }

    /**
     * How many movies and series and how many files a person hid, of the whole library, which
     * Hidden's switch counts.
     *
     * @param array<string, non-empty-list<int>> $services
     * @param array<string, string> $schemes
     * @return Result<array{titles: int, files: int}>
     */
    private function hiddenGroups(array $services, array $schemes): Result
    {
        $titles = $this->matches->hiddenCount($services, [MediaKind::Movie, MediaKind::Series], null, $schemes);
        if ($titles->isFailure()) {
            return $titles;
        }
        $files = $this->wrong->hiddenCount();
        if ($files->isFailure()) {
            return $files;
        }

        return Result::successWithArray([ReviewMatchesQuery::HIDDEN_TITLES => $titles->getValue(), ReviewMatchesQuery::HIDDEN_FILES => $files->getValue()], 'Hidden counted.', LogLevel::Debug);
    }

    /**
     * Whether TMDB is usable, which the Title Matching card of the overview says when it is not. It
     * asks the connections alone, without the database ids {@see services()} reads, because the
     * overview reads those for its counts already and a page waits on each statement.
     */
    public function tmdbIsUsable(): bool
    {
        return array_any(
            ConnectionRole::MetadataProvider->types(),
            fn(string $type): bool => $this->titlesRegistry->forType($type)?->idScheme() === ExternalIdScheme::Tmdb
                && $this->availability->usableConnections($type) !== [],
        );
    }

    /** Whether Match Titles by Name is on, which No Match says when it lists nothing because it is off. */
    public function matchingIsOn(): bool
    {
        return $this->matching->isOn();
    }

    /**
     * The provider types a Missing view can name: the usable ones with a title service.
     *
     * @return list<string>
     */
    public function missingProviders(): array
    {
        return array_keys($this->services());
    }

    /**
     * Each usable provider's match state for a title, none for a title that is no movie or series.
     * `searchMatchId` is the ID a provider matched the title to by searching its name, which no
     * person confirmed, and the dialog's Confirm sends it to {@see confirm()}, as a candidate's
     * Confirm does. It is '' for every other state.
     *
     * @return Result<list<array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string}>>
     */
    public function states(int $titleId): Result
    {
        $sources = $this->sourceIds->sourcesFor([$titleId], []);
        if ($sources->isFailure()) {
            return $sources;
        }
        $title = $sources->getValue()[$titleId] ?? null;
        if ($title === null) {
            return Result::successWithArray([], 'No match block for this title.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $folder = basename(PathNormalizer::normalize($title->titlePath));

        $out = [];
        foreach ($this->services() as $service => $connectionIds) {
            $label = self::label($service);
            $confirmed = $this->choices->confirmedIds($service, [$titleId]);
            $declined = $this->choices->notOnProvider($service, [$titleId]);
            $hidden = $this->choices->hiddenIds($service, [$titleId]);
            if ($confirmed->isFailure()) {
                return $confirmed;
            }
            if ($declined->isFailure()) {
                return $declined;
            }
            if ($hidden->isFailure()) {
                return $hidden;
            }
            $entry = ['service' => $service, 'label' => $label, 'titleKind' => $title->kind->value, 'decided' => false, 'posters' => $this->artworkRegistry->forType($service) !== null, 'candidates' => [], 'searchMatchId' => ''];
            $confirmedId = $confirmed->getValue()[$titleId] ?? null;
            $declinedFolder = $declined->getValue()[$titleId] ?? null;
            if ($confirmedId !== null) {
                $gone = $this->goneMatches->gone($service, [$titleId => ['kind' => $title->kind, 'id' => $confirmedId]]) !== [];
                $out[] = [
                    'state'   => $gone ? 'record_gone' : 'matched',
                    'text'    => 'You confirmed ' . $label . ' ID ' . $confirmedId . '.' . ($gone ? ' ' . MetadataProviderGoneMatches::text($label) : ''),
                    'decided' => true,
                ] + $entry;
                continue;
            }
            if ($declinedFolder !== null) {
                $out[] = ['state' => 'not_on_provider', 'decided' => true, 'text' => $declinedFolder === $folder
                    ? 'You marked this title as not on ' . $label . '.'
                    : 'You marked this title as not on ' . $label . ' under another folder name, so the next scan that reads this title searches again.'] + $entry;
                continue;
            }
            $state = $this->automaticState($titleId, $connectionIds, $entry);
            if ($hidden->getValue() !== [] && $state['state'] !== 'matched') {
                $state['text'] = $state['state'] === 'review'
                    ? NameMark::fromStars('Hidden in *Metadata Matches*. No candidate was close enough to accept.')
                    : $state['text'] . NameMark::fromStars(' Hidden in *Metadata Matches*.');
            }
            $out[] = $state;
        }

        return Result::successWithArray($out, 'Match states read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The other names Tabularr has for a title, which Search Match in the Metadata Matches dialog
     * offers under its field. A failed read offers none, because the names only help a search.
     *
     * @return list<string>
     */
    public function otherNames(int $titleId): array
    {
        $names = $this->titleNames->otherNamesFor([$titleId])->log($this->resultHandler, __METHOD__);

        return $names->isSuccess() ? array_values($names->getValue()[$titleId] ?? []) : [];
    }

    /**
     * Confirms a candidate and queues the title's fetch. A record whose name was read heads the
     * box the notice stands in, with its poster, as the candidate did, so the notice does not name
     * it again: it says "Confirmed as this title's TMDB record", and names the title as Tabularr
     * knows it, with its year, only where that name differs from the record's, because a person
     * who confirmed several titles reads which one each box is about. A record whose name was not
     * read heads nothing, so the notice names it by its ID and names the title, as in "Confirmed
     * TMDB 1140848 for Sunday Best (2025)".
     *
     * Where a media server takes the title's text from the Tabularr Metadata Provider, the fetch
     * ends by asking it to refresh the title, which the notice says, and where the IDs that server
     * holds for the title name another record of the provider, the notice says that the server
     * matched another show or movie and that its Fix Match changes it, because the text the
     * provider gives follows the server's own match.
     *
     * @param string $record The record's name with its year, or '' when it was not read.
     * @return Result<string> The notice the page shows.
     */
    public function confirm(int $titleId, string $service, string $providerId, string $record = ''): Result
    {
        $done = $this->decisions->confirm($titleId, $service, $providerId);
        // A second tab or a second click confirms a match the title already has, which fetches
        // nothing new, so no fetch is queued and no media server is asked to refresh it again.
        $already = $done->isNoOp();
        if ($done->isFailure()) {
            return $done;
        }
        $label = self::label($service);
        $held = $this->matches->heldTitle($titleId)->log($this->resultHandler, __METHOD__);
        $heldTitle = $held->isSuccess() ? $held->getValue() : [];
        $title = TitleYear::name($heldTitle['title'] ?? '', $heldTitle['year'] ?? null);
        // The box heads the notice with the record's name, so the title is named only where it differs.
        $sameName = $title === '' || mb_strtolower($title) === mb_strtolower($record);
        if ($already) {
            $again = match (true) {
                $record === '' => $label . ' ' . trim($providerId) . ' was already confirmed' . ($title !== '' ? ' for ' . $title : ''),
                $sameName => 'This ' . $label . ' record was already confirmed for this title',
                default => 'This ' . $label . ' record was already confirmed for the title Tabularr knows as ' . $title,
            };

            return Result::successWithString($again . ', so nothing was sent again.', 'Match already confirmed.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $named = match (true) {
            $record === '' => 'Confirmed ' . $label . ' ' . trim($providerId) . ($title !== '' ? ' for ' . $title : '') . '.',
            $sameName => 'Confirmed as this title\'s ' . $label . ' record.',
            default => 'Confirmed as the ' . $label . ' record of the title Tabularr knows as ' . $title . '.',
        };
        $servers = $this->providerText->servers($titleId);
        if ($servers === []) {
            return $this->queued($titleId, $service, $named . ' ' . $label . ' fetches this title in the background.');
        }
        $names = ListWords::joined(array_map(static fn(array $server): string => $server['connection']->name, $servers), 'and');
        $scheme = $this->titlesRegistry->forType($service)?->idScheme()->value;
        $other = array_filter($servers, static function (array $server) use ($scheme, $providerId): bool {
            $ids = $scheme === null ? [] : ($server[$scheme . 'Ids'] ?? []);

            return $ids !== [] && !in_array(trim($providerId), $ids, true);
        });
        $after = ' Then ' . $names . ' refreshes the title to take the new text.';
        foreach ($other as $server) {
            $name = $server['connection']->name;
            $after .= ' ' . $name . ' matched another ' . (($heldTitle['kind'] ?? '') === MediaKind::Series->value ? 'show' : 'movie') . ' to this title, and Fix Match in ' . $name . ' changes it.';
        }

        return $this->queued($titleId, $service, $named . ' ' . $label . ' fetches this title in the background.', $after);
    }

    /**
     * Where the record of a candidate and what Tabularr knows of the title disagree, which the
     * row of Metadata Matches lists after the person confirms that candidate. It is read before
     * the decision, because the decision forgets the candidates a search kept. The candidate a
     * search kept is compared when its details were read, and any other, such as one Search
     * Match found, is read again from the provider by its ID, which is one request.
     *
     * A record that holds nothing to compare is a no-op, so the caller says nothing, and a failure
     * is a comparison that could not be made, which carries the provider's reason when the
     * provider gave no answer.
     *
     * @return Result<ConfirmedMatchDifferences>
     */
    public function differences(int $titleId, string $service, string $providerId): Result
    {
        $connectionIds = $this->services()[$service] ?? null;
        if ($connectionIds === null) {
            return Result::invalidArgumentFailure('No usable connection of that provider.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $title = $this->matches->heldTitle($titleId);
        if ($title->isFailure()) {
            return $title;
        }
        $held = $title->getValue();
        $kind = MediaKind::tryFrom($held['kind'] ?? '');
        if ($kind === null) {
            return Result::invalidArgumentFailure('The title is not a movie or a series.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $kept = $this->matches->candidates($connectionIds[0], [$titleId]);
        if ($kept->isFailure()) {
            return $kept;
        }
        $candidate = array_find($kept->getValue()[$titleId] ?? [], static fn(MatchCandidate $candidate): bool => $candidate->providerId === trim($providerId) && $candidate->facts?->detailsRead === true);
        if ($candidate === null) {
            $read = $this->search($titleId, $service, $providerId);
            if ($read->isFailure()) {
                return $read;
            }
            $candidate = $read->getValue()[0] ?? null;
        }
        $details = $this->details($titleId, $service, $kind);
        if ($details->isFailure()) {
            return $details;
        }
        $names = $this->titleNames->otherNamesFor([$titleId]);
        if ($names->isFailure()) {
            return $names;
        }
        $rows = $candidate === null ? null : $details->getValue()->differences($candidate, $held['title'] ?? '', $held['year'] ?? null, $names->getValue()[$titleId] ?? []);
        if ($candidate === null || $rows === null) {
            return Result::noOp('The record of the candidate holds nothing to compare.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new ConfirmedMatchDifferences($service, self::label($service), $rows, record: TitleYear::name($candidate->title, $candidate->year), posterPath: $this->hasPosters($service) ? $candidate->posterPath : '', sources: $details->getValue()->sources), 'Differences read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks a title as not on the provider and queues the merge that clears its fields.
     *
     * @return Result<string>
     */
    public function markNotOnProvider(int $titleId, string $service): Result
    {
        $done = $this->decisions->markNotOnProvider($titleId, $service);

        return $done->isFailure() ? $done : $this->queued($titleId, $service, 'Marked as not on ' . self::label($service) . '. It is not searched again until its folder name changes.');
    }

    /**
     * Clears a person's decision and queues a match by name.
     *
     * @return Result<string>
     */
    public function clear(int $titleId, string $service): Result
    {
        $done = $this->decisions->clear($titleId, $service);

        return $done->isFailure() ? $done : $this->queued($titleId, $service, 'Cleared. ' . self::label($service) . ' matches this title again in the background.');
    }

    /**
     * Hides a title from Metadata Matches for the provider, or shows it again. It queues nothing,
     * because the title's match does not change.
     *
     * @return Result<string>
     */
    public function setHidden(int $titleId, string $service, bool $hidden): Result
    {
        if (!isset($this->services()[$service])) {
            return Result::invalidArgumentFailure('No usable connection of that provider.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $done = $this->choices->setHidden($titleId, $service, $hidden);
        if ($done->isFailure()) {
            return $done;
        }

        return Result::successWithString(
            $hidden
                ? NameMark::fromStars('Hidden. It stays under *Hidden* until you unhide it.')
                : NameMark::fromStars('Unhidden. It is listed under *Title*: No *Match* or *Title*: Missing ') . self::label($service) . ' again.',
            $hidden ? NameMark::fromStars('Title hidden from *Metadata Matches*.') : NameMark::fromStars('Title unhidden in *Metadata Matches*.'),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Queues the provider's Missing pass over every library, which fetches each title holding an
     * id with no fetched row and searches by name each title no source names. It reads no disk
     * and asks no other source, so it is the Missing view's own scan.
     *
     * @return Result<string>
     */
    public function searchMissing(string $service): Result
    {
        if (!isset($this->services()[$service])) {
            return Result::invalidArgumentFailure('No usable connection of that provider.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->scans->launchForLibraries(null, ScanGates::searchMissingMetadataProvider($service), null, 'manual');
        if ($launched->isFailure()) {
            return Result::runtimeFailure('The search could not be queued: ' . rtrim(ReaderMessage::of($launched), '.') . '.', LogLevel::Warning)->withCause($launched)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $launch = $launched->isSuccess() ? $launched->getValue() : null;
        $label = self::label($service);

        return Result::successWithString(
            $launch instanceof ScanLaunch && !$launch->deduplicated
                ? 'Queued a search for what ' . $label . ' is missing. The counts follow when it ends.'
                : 'A search for what ' . $label . ' is missing is already queued.',
            NameMark::fromStars('*Search Missing* queued.'),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The candidates a Search Match finds for a title.
     *
     * @return Result<list<MatchCandidate>>
     */
    public function search(int $titleId, string $service, string $query): Result
    {
        if (!isset($this->services()[$service])) {
            return Result::invalidArgumentFailure('No usable connection of that provider.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->decisions->search($titleId, $service, $query);
    }

    /**
     * A candidate's poster from the provider's image host, cached under its own key so the
     * provider image expiry deletes it, or that the provider answered it has none, which is kept as a
     * miss. A provider that did not answer says nothing of the poster, so the answer is null then and
     * the poster is asked for again at the next look, once
     * {@see SettingsRegistry::METADATA_PROVIDER_IMAGE_PAUSE_SECONDS} have gone by. After a provider that
     * was away one request alone finds out whether it is back, see
     * {@see SettingsRegistry::METADATA_PROVIDER_IMAGE_AWAY_SECONDS}.
     */
    public function poster(string $service, string $path): ?ArtworkCacheEntry
    {
        $key = MetadataProviderImageKeys::CANDIDATE_PREFIX . $service . ':' . $path;
        $cached = $this->artworkCache->read($key);
        if ($cached !== null) {
            return $cached;
        }
        $connection = $this->availability->usableConnections($service)[0] ?? null;
        $artwork = $this->artworkRegistry->forType($service);
        $image = $service . ':' . $path;
        if ($connection === null || $artwork === null || $this->isPosterPaused($service) || $this->isPosterPaused($image)) {
            return null;
        }
        $away = $service . ':away';
        $wasAway = $this->isPosterPaused($away);
        if ($wasAway) {
            $this->pausePoster($service);
        }
        $diagnostics = new ArtworkFetchDiagnostics(quiet: true);
        $poster = $artwork->fetchTitleArt($connection, $path, ArtworkKind::Poster, diagnostics: $diagnostics);
        if ($wasAway && ($poster !== null || $diagnostics->answered)) {
            foreach ([$service, $away] as $paused) {
                $this->artworkCache->forgetMiss(MetadataProviderImageKeys::CANDIDATE_PAUSE_PREFIX . $paused);
            }
        }
        if ($poster !== null) {
            $this->artworkCache->storeImage($key, $poster);

            return ArtworkCacheEntry::image($poster);
        }
        if (!$diagnostics->mayAnswerLater) {
            $this->artworkCache->storeMiss($key);

            return ArtworkCacheEntry::miss();
        }
        $this->pausePoster($image);
        if (!$diagnostics->answered) {
            // One request without an answer can be a dropped connection, and a second one is a provider that is away.
            $once = $service . ':once';
            if ($wasAway || $this->isPosterPaused($once)) {
                $this->pausePoster($service);
                $this->pausePoster($away, SettingsRegistry::METADATA_PROVIDER_IMAGE_AWAY_SECONDS);
            } else {
                $this->pausePoster($once);
            }
        }

        return null;
    }

    private function isPosterPaused(string $what): bool
    {
        return $this->artworkCache->read(MetadataProviderImageKeys::CANDIDATE_PAUSE_PREFIX . $what) !== null;
    }

    private function pausePoster(string $what, int $seconds = SettingsRegistry::METADATA_PROVIDER_IMAGE_PAUSE_SECONDS): void
    {
        $this->artworkCache->storeMiss(MetadataProviderImageKeys::CANDIDATE_PAUSE_PREFIX . $what, '', $seconds);
    }

    /** Whether the provider type has an artwork service, so its candidates show posters. */
    public function hasPosters(string $service): bool
    {
        return $this->artworkRegistry->forType($service) !== null;
    }

    /** The provider's display name, such as TMDB. */
    public static function label(string $service): string
    {
        return ConnectionTypes::find($service)->label ?? $service;
    }

    /**
     * How many rows the view shown lists under the query's type, and under its search when one is
     * given, which is the total and the pager's count.
     *
     * @param array<string, non-empty-list<int>> $services
     * @param array<string, string> $schemes Each provider type's own id scheme, as {@see self::ownSchemes()} gives it.
     * @param array<string, int> $groups The groups of Episode Orders, or the halves of Media Server: No Match.
     * @return Result<int>
     */
    private function viewTotal(array $services, array $schemes, ReviewMatchesQuery $query, array $groups, ?TitleSearch $search): Result
    {
        if ($query->isOrders()) {
            return $search === null
                ? Result::successWithInt($groups[$query->group] ?? 0, 'Group counted.', LogLevel::Debug)
                : $this->orders->searchedCount($query->orderGroup(), $search);
        }
        if ($query->isWrong()) {
            $found = $search === null ? null : $this->orders->serverPage($query->serverHalf(), $this->wrong->kinds(), 0, 0, $search, $query->titleId);

            return match (true) {
                $found === null => Result::successWithInt($groups[$query->group] ?? 0, 'Half counted.', LogLevel::Debug),
                $found->isFailure() => $found,
                default => Result::successWithInt($found->getValue()['total'], 'Half searched.', LogLevel::Debug),
            };
        }
        if ($query->isHiddenFiles()) {
            return $search === null ? Result::successWithInt($groups[ReviewMatchesQuery::HIDDEN_FILES] ?? 0, 'Hidden files counted.', LogLevel::Debug) : $this->wrong->hiddenCount($search);
        }
        $missing = $query->missingProvider();
        $connectionIds = $missing === null ? null : ($services[$missing] ?? null);
        if ($query->isNotFound() && !$query->hasCandidates()) {
            $counts = $this->matches->missingCounts($this->notFoundScope($services, $query->kinds()), MetadataProviderMatchRepository::ONLY_NOT_FOUND, $search);

            return $counts->isFailure() ? $counts : Result::successWithInt(array_sum($counts->getValue()), 'Titles not found counted.', LogLevel::Debug);
        }

        if ($query->isYours()) {
            return $this->choices->decisionsCount(array_keys($services), $query->kinds(), $search);
        }
        $matched = $query->matchedProvider();
        $matchedIds = $matched === null ? null : ($services[$matched] ?? null);

        return match (true) {
            $query->isHidden() => $this->matches->hiddenCount($services, $query->kinds(), $search, $schemes),
            $matchedIds !== null && $matched !== null => $this->matches->matchedCount($matched, $matchedIds, $query->kinds(), $search, $schemes),
            $connectionIds !== null && $missing !== null => $this->matches->missingCount($missing, $connectionIds, $query->kinds(), $search, $schemes),
            default => $this->matches->reviewCount($this->reviewScope($services, $query->kinds()), $search),
        };
    }

    /**
     * The kinds each usable provider type is needed for, which are those the Movie Matching and
     * Series Matching settings name. Episode Matching asks for no match of its own, because it
     * compares the orders of whichever provider a series is matched on.
     *
     * @param array<string, non-empty-list<int>> $services
     * @return array<string, list<MediaKind>>
     */
    private function neededKinds(array $services): array
    {
        return RequiredProviders::fromConfig($this->config)->kindsByType($this->titlesRegistry, array_keys($services));
    }

    /**
     * The provider types No Match asks about, each with its connections and the kinds given that
     * need it, none while Match Titles by Name is off, because no search runs then.
     *
     * @param array<string, non-empty-list<int>> $services
     * @param list<MediaKind> $kinds
     * @return array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}>
     */
    private function notFoundScope(array $services, array $kinds): array
    {
        if (!$this->matching->isOn()) {
            return [];
        }
        $scope = [];
        foreach ($this->neededKinds($services) as $service => $needed) {
            $scope[$service] = [$services[$service], array_values(array_filter($needed, static fn(MediaKind $kind): bool => in_array($kind, $kinds, true)))];
        }

        return $scope;
    }

    /**
     * The kinds each usable connection is asked about in No Match's half with candidates: those its provider is needed
     * for, within the kinds given.
     *
     * @param array<string, non-empty-list<int>> $services
     * @param list<MediaKind> $kinds
     * @return array<int, list<MediaKind>>
     */
    private function reviewScope(array $services, array $kinds): array
    {
        // While Match Titles by Name is off, no title waits to be confirmed, whatever earlier searches left.
        if (!$this->matching->isOn()) {
            return [];
        }
        $scope = [];
        foreach ($this->neededKinds($services) as $service => $needed) {
            $asked = array_values(array_filter($needed, static fn(MediaKind $kind): bool => in_array($kind, $kinds, true)));
            foreach ($services[$service] as $connectionId) {
                $scope[$connectionId] = $asked;
            }
        }

        return $scope;
    }

    /**
     * The page's rows: each listed title with its candidates, what its files say, its other
     * names and its poster. A row of a Matched view is `confirmed` when a person confirmed the
     * match and `matched` when a source or a search did, and it carries the candidates a search
     * kept for it, so its Confirm still picks another, and what each provider's record says of the
     * title, which its comparison lays beside what Tabularr knows.
     *
     * @param list<array{connectionId: int, mediaTitleId: int, kind: ?MediaKind, title: string, titlePath: string, year: ?int, ids: array<string, string>, attemptState?: ?MetadataProviderMatchState, fetchFailed?: bool, confirmedId?: string, notOnProviderFolder?: ?string}> $listed
     * A row of Only on TVDB or TMDB on Compare Providers, `$compared`, has the state `none`, because the
     * title has no match on the provider, no candidates, and the providers' records for its comparison.
     *
     * @param array<string, non-empty-list<int>> $services
     * @return Result<list<ReviewMatchRow>>
     */
    private function rowsOf(array $listed, array $services, bool $missing, bool $matched = false, bool $compared = false): Result
    {
        $serviceOf = [];
        foreach ($services as $service => $connectionIds) {
            foreach ($connectionIds as $connectionId) {
                $serviceOf[$connectionId] = $service;
            }
        }
        $states = [];
        $kinds = [];
        $inReview = [];
        foreach ($listed as $index => $row) {
            $folder = basename(PathNormalizer::normalize($row['titlePath']));
            $states[$index] = match (true) {
                $compared => 'none',
                $matched => ($row['confirmedId'] ?? '') !== '' ? 'confirmed' : 'matched',
                $missing => self::missingState($row, $folder),
                default  => 'review',
            };
            if ($row['kind'] !== null) {
                $kinds[$row['mediaTitleId']] = $row['kind'];
            }
            if ($states[$index] === 'review' || $matched) {
                $inReview[$row['connectionId']][] = $row['mediaTitleId'];
            }
        }
        // A confirmed match whose record the provider answered it no longer holds says so.
        $confirmedByService = [];
        foreach ($listed as $index => $row) {
            $service = $serviceOf[$row['connectionId']] ?? null;
            if (!$matched && $states[$index] === 'confirmed' && $service !== null && $row['kind'] !== null) {
                $confirmedByService[$service][$row['mediaTitleId']] = ['kind' => $row['kind'], 'id' => $row['confirmedId'] ?? ''];
            }
        }
        foreach ($confirmedByService as $service => $confirmed) {
            $gone = $this->goneMatches->gone($service, $confirmed);
            foreach ($listed as $index => $row) {
                if ($states[$index] === 'confirmed' && ($serviceOf[$row['connectionId']] ?? null) === $service && isset($gone[$row['mediaTitleId']])) {
                    $states[$index] = 'record_gone';
                }
            }
        }
        $candidates = [];
        foreach ($inReview as $connectionId => $titleIds) {
            $read = $this->matches->candidates($connectionId, $titleIds);
            if ($read->isFailure()) {
                return $read;
            }
            $candidates[$connectionId] = $read->getValue();
        }
        $evidence = $kinds === [] ? Result::successWithArray([]) : $this->evidence->evidence($kinds);
        $names = $kinds === [] ? Result::successWithArray([]) : $this->titleNames->otherNamesFor(array_keys($kinds));
        if ($evidence->isFailure()) {
            return $evidence;
        }
        if ($names->isFailure()) {
            return $names;
        }
        // A Matched view compares what each provider's record says of the title with what Tabularr knows.
        $records = ($matched || $compared) && $kinds !== [] ? $this->rows->recordFacts(array_keys($kinds)) : Result::successWithArray([]);
        if ($records->isFailure()) {
            return $records;
        }
        // The heading of what Tabularr knows names the source that gave the most of each title's details.
        $sources = $this->evidence->metadataSources(array_keys($kinds));
        if ($sources->isFailure()) {
            return $sources;
        }

        // The comparison's columns: TheTVDB, then TMDB, the order in which the area names them.
        $compared = array_keys($services);
        usort($compared, fn(string $a, string $b): int => ($this->titlesRegistry->forType($a)?->idScheme() === ExternalIdScheme::Tvdb ? 0 : 1) <=> ($this->titlesRegistry->forType($b)?->idScheme() === ExternalIdScheme::Tvdb ? 0 : 1));
        $compared = array_combine($compared, $compared);
        $idLabels = $this->idLabels();
        // The IDs TMDB or TheTVDB answered they no longer hold, from the answers a fetch recorded.
        $held = [];
        foreach ($listed as $row) {
            if ($row['kind'] !== null) {
                $held[$row['mediaTitleId']] = ['kind' => $row['kind'], 'ids' => $row['ids']];
            }
        }
        $goneIds = $this->goneMatches->goneIds($held);
        $titleIds = array_values(array_map(static fn(array $row): int => $row['mediaTitleId'], $listed));
        $posters = $this->artworkUrls->posters($titleIds);
        // A failed read of the manager links leaves the rows without them, which is no reason to
        // fail the page.
        $managerLinks = $this->managerLinks->forTitles($titleIds)->log($this->resultHandler, __METHOD__);
        $managerLinks = $managerLinks->isSuccess() ? $managerLinks->getValue() : [];
        $rows = [];
        foreach ($listed as $index => $row) {
            $service = $serviceOf[$row['connectionId']] ?? null;
            if ($service === null || $row['kind'] === null) {
                continue;
            }
            $titleId = $row['mediaTitleId'];
            $rows[] = new ReviewMatchRow(
                titleId: $titleId,
                service: $service,
                label: self::label($service),
                title: $row['title'],
                folder: basename(PathNormalizer::normalize($row['titlePath'])),
                kind: $row['kind'],
                year: $row['year'],
                poster: $posters[$titleId] ?? '',
                evidence: $evidence->getValue()[$titleId] ?? new MatchEvidence(),
                ids: $row['ids'],
                otherNames: array_values(array_filter($names->getValue()[$titleId] ?? [], static fn(string $name): bool => $name !== $row['title'])),
                state: $states[$index],
                posters: $this->artworkRegistry->forType($service) !== null,
                candidates: $candidates[$row['connectionId']][$titleId] ?? [],
                idLabels: $idLabels,
                idColumn: $this->idColumn($service),
                titlePath: $row['titlePath'],
                records: $matched || $compared ? array_map(static fn(string $type): ?ProviderRecordFacts => $records->getValue()[$titleId][$type] ?? null, $compared) : [],
                goneIds: $goneIds[$titleId] ?? [],
                sources: $sources->getValue()[$titleId] ?? [],
                managerLink: $managerLinks[$titleId] ?? null,
            );
        }

        return Result::successWithArray($rows, NameMark::fromStars('*Metadata Matches* rows built.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of Title Matching for these titles on one provider, keyed by title, which Missing
     * Titles on Compare Providers draws as Title Matching draws its titles: the poster, the name,
     * the folder, what the files say, Search Match, and the comparison of what Tabularr, TheTVDB,
     * and TMDB each say of the title. A provider that is turned off gives no row.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, ReviewMatchRow>>
     */
    public function compareRows(string $service, array $titleIds): Result
    {
        $services = $this->services();
        $connectionId = $services[$service][0] ?? null;
        if ($connectionId === null || $titleIds === []) {
            return Result::successWithArray([], 'No title to draw.', LogLevel::Debug);
        }
        $titles = $this->matches->titlesOf($titleIds);
        if ($titles->isFailure()) {
            return $titles;
        }
        $rows = $this->rowsOf(array_map(static fn(array $title): array => $title + ['connectionId' => $connectionId], $titles->getValue()), $services, false, compared: true);
        if ($rows->isFailure()) {
            return $rows;
        }
        $byTitle = [];
        foreach ($rows->getValue() as $row) {
            $byTitle[$row->titleId] = $row;
        }

        return Result::successWithArray($byTitle, 'Missing titles drawn.', LogLevel::Debug);
    }

    /**
     * The titles among these whose ID on a provider, as a media manager names it, the provider
     * answered it holds nothing under, which happens when the provider deleted the record or merged
     * it into another title's record.
     *
     * @param array<int, array{kind: MediaKind, id: string}> $named Keyed by title.
     * @return array<int, true> Keyed by title.
     */
    public function goneIds(string $service, array $named): array
    {
        return $this->goneMatches->gone($service, $named);
    }

    /**
     * The Details of a title on a provider, for the candidates a Search Match on Metadata Matches
     * finds.
     *
     * @return Result<ReviewMatchDetails>
     */
    public function details(int $titleId, string $service, MediaKind $kind): Result
    {
        $evidence = $this->evidence->evidence([$titleId => $kind]);
        if ($evidence->isFailure()) {
            return $evidence;
        }
        $ids = $this->matches->heldIds($titleId);
        if ($ids->isFailure()) {
            return $ids;
        }

        $gone = $this->goneMatches->goneIds([$titleId => ['kind' => $kind, 'ids' => $ids->getValue()]]);
        $sources = $this->evidence->metadataSources([$titleId]);
        if ($sources->isFailure()) {
            return $sources;
        }

        return Result::successWithObject(
            new ReviewMatchDetails($service, self::label($service), $kind, $evidence->getValue()[$titleId] ?? new MatchEvidence(), $ids->getValue(), $this->idLabels(), $this->idColumn($service), $gone[$titleId] ?? [], $sources->getValue()[$titleId] ?? []),
            NameMark::fromStars('*Metadata Matches* details read.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each provider type's own id scheme, such as `tmdb`, which the Missing and Hidden views read
     * to list a confirmed match whose record the provider no longer holds. It takes the services
     * its caller already read, so one reading of the figures or of a page looks each connection
     * up once.
     *
     * @param array<string, non-empty-list<int>> $services
     * @return array<string, string>
     */
    private function ownSchemes(array $services): array
    {
        $schemes = [];
        foreach (array_keys($services) as $service) {
            $titles = $this->titlesRegistry->forType($service);
            if ($titles !== null) {
                $schemes[$service] = $titles->idScheme()->value;
            }
        }

        return $schemes;
    }

    /** The `media_titles` column of a provider's own id, such as `tmdb_id`, or '' for a type with no title service. */
    private function idColumn(string $service): string
    {
        $titles = $this->titlesRegistry->forType($service);

        return $titles === null ? '' : $titles->idScheme()->value . '_id';
    }

    /**
     * The name of each metadata provider with a title service, keyed by the id scheme it
     * stands on, such as `tvdb` => TheTVDB. Movie Matching and Series Matching offer these.
     *
     * @return array<string, string>
     */
    public function schemeLabels(): array
    {
        $out = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $titles = $this->titlesRegistry->forType($type);
            if ($titles !== null) {
                $out[$titles->idScheme()->value] = self::label($type);
            }
        }

        return $out;
    }

    /**
     * The name of the provider whose own id each `media_titles` id column holds, such as
     * `tvdb_id` => TheTVDB.
     *
     * @return array<string, string>
     */
    private function idLabels(): array
    {
        $out = [];
        foreach ($this->schemeLabels() as $scheme => $label) {
            $out[$scheme . '_id'] = $label;
        }

        return $out;
    }

    /**
     * What keeps a title on a Missing view: a person's decision first, then a failed fetch,
     * then the matcher's last attempt.
     *
     * @param array{attemptState?: ?MetadataProviderMatchState, fetchFailed?: bool, confirmedId?: string, notOnProviderFolder?: ?string} $row
     */
    private static function missingState(array $row, string $folder): string
    {
        return match (true) {
            ($row['notOnProviderFolder'] ?? null) === $folder => 'not_on_provider',
            ($row['confirmedId'] ?? '') !== '' => 'confirmed',
            $row['fetchFailed'] ?? false => 'fetch_failed',
            ($row['attemptState'] ?? null) === MetadataProviderMatchState::Review => 'review',
            ($row['attemptState'] ?? null) === MetadataProviderMatchState::NotFound => 'not_found',
            ($row['attemptState'] ?? null) === MetadataProviderMatchState::Accepted => 'pending',
            default => 'none',
        };
    }

    /**
     * The state the sync left: a provider row, the matcher's last attempt, or nothing yet.
     *
     * @param list<int> $connectionIds
     * @param array{service: string, label: string, titleKind: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string} $entry
     * @return array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string}
     */
    private function automaticState(int $titleId, array $connectionIds, array $entry): array
    {
        $label = $entry['label'];
        foreach ($connectionIds as $connectionId) {
            $row = $this->rows->rowsFor($connectionId, [$titleId])->log($this->resultHandler, __METHOD__);
            $held = $row->isSuccess() ? ($row->getValue()[$titleId] ?? null) : null;
            if ($held !== null && $held->isFetched()) {
                $method = MetadataProviderColumnGroups::matchMethodLabels()[$held->matchKind->value] ?? '';
                $search = $held->matchKind === MetadataProviderMatchKind::Search;
                $score = $search && $held->matchScore !== null
                    ? sprintf(', scored %d%%', (int) round($held->matchScore * 100))
                    : '';

                return ['state' => 'matched', 'text' => 'Matched to ' . $label . ' ID ' . $held->providerId . ' by ' . $method . $score . '.', 'searchMatchId' => $search ? $held->providerId : ''] + $entry;
            }
        }
        foreach ($connectionIds as $connectionId) {
            $attempt = $this->matches->attemptsFor($connectionId, [$titleId])->log($this->resultHandler, __METHOD__);
            $last = $attempt->isSuccess() ? ($attempt->getValue()[$titleId] ?? null) : null;
            if ($last?->state === MetadataProviderMatchState::Review) {
                $candidates = $this->matches->candidates($connectionId, [$titleId])->log($this->resultHandler, __METHOD__);
                $entry['candidates'] = $candidates->isSuccess() ? ($candidates->getValue()[$titleId] ?? []) : [];

                return ['state' => 'review', 'text' => NameMark::fromStars('Waits in *Metadata Matches*. No candidate was close enough to accept.')] + $entry;
            }
            if ($last?->state === MetadataProviderMatchState::NotFound) {
                return ['state' => 'not_found', 'text' => $label . ' found nothing for the folder name.'] + $entry;
            }
        }

        return ['state' => 'none', 'text' => 'Not matched. No source names a ' . $label . ' ID yet, and the search by name waits for the apps that cover this title to answer.'] + $entry;
    }

    /**
     * Queues the decided title's fetch, whose scan asks the media servers that take the Tabularr
     * Metadata Provider's text to refresh the title once it ends. `$after` follows the notice only
     * when the fetch was queued, because it says what the fetch does next.
     *
     * @return Result<string>
     */
    private function queued(int $titleId, string $service, string $notice, string $after = ''): Result
    {
        $sources = $this->sourceIds->sourcesFor([$titleId], []);
        $title = $sources->isSuccess() ? ($sources->getValue()[$titleId] ?? null) : null;
        $launched = $title === null
            ? Result::invalidArgumentFailure('The title has no folder.', LogLevel::Notice)
            : $this->scans->launchForFolders([$title->titlePath], ScanGates::forcePopulateMetadataProvider($service), 'manual', [$titleId => $title->titlePath]);
        $launched->log($this->resultHandler, __METHOD__);

        return Result::successWithString(
            $launched->isSuccess() ? $notice . $after : rtrim($notice, '.') . ', but the update could not be queued: ' . rtrim(ReaderMessage::of($launched), '.') . '.',
            'Match decision recorded.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The usable metadata provider types with a title service, each with its connections'
     * database ids, lowest first. The types follow their id schemes' order, TMDB then TheTVDB,
     * so the Missing views read in that order.
     *
     * @return array<string, non-empty-list<int>>
     */
    private function services(): array
    {
        $out = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if ($this->titlesRegistry->forType($type) === null) {
                continue;
            }
            $ids = [];
            foreach ($this->availability->usableConnections($type) as $connection) {
                $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
                if ($id->isSuccess() && $id->getValue() > 0) {
                    $ids[] = $id->getValue();
                }
            }
            if ($ids !== []) {
                sort($ids);
                $out[$type] = $ids;
            }
        }
        $rank = fn(string $type): int => (int) array_search($this->titlesRegistry->forType($type)?->idScheme(), ExternalIdScheme::cases(), true);
        uksort($out, static fn(string $a, string $b): int => $rank($a) <=> $rank($b));

        return $out;
    }
}
