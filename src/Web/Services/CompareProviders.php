<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\MetadataProvider\Support\ProviderEditPage;
use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareRecordRow;
use App\Web\Presenters\CompareSeasonsRow;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\CompareTitleRow;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Repositories\CompareProvidersRepository;
use App\Web\Repositories\CompareSites;
use App\Web\Repositories\EpisodeOrderReviewRepository;

/**
 * Compare Providers, the area of Metadata Matches for people who add data to TMDB or TheTVDB: where
 * the two sites disagree, from what a scan already keeps, so the page makes no request to either.
 *
 * Each of its views lists one kind of thing one site lacks, for one side at a time, through one
 * query of {@see CompareProvidersRepository} for each view and side. Compare Providers needs both
 * sites usable, and while either is off it lists nothing and the overview says why.
 */
class CompareProviders
{
    public function __construct(
        private readonly CompareProvidersRepository $repository,
        private readonly EpisodeOrderReviewRepository $orders,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly ProviderAvailability $availability,
        private readonly ConnectionRepository $connectionRepository,
        private readonly ArtworkProxyUrlBuilder $artworkUrls,
        private readonly ResultHandler $resultHandler,
        private readonly SharedCounts $kept,
        private readonly ProviderMatchReview $titleMatching,
        private readonly MediaRowEnricher $links,
        private readonly EpisodeMatchingPlaces $places,
    ) {}

    /** Whether both TMDB and TheTVDB are usable, which Compare Providers needs. */
    public function available(): bool
    {
        return $this->sites() !== null;
    }

    /**
     * The count of every view on both sides, or null while either site is off.
     *
     * @return Result<CompareFigures|null>
     */
    public function figures(): Result
    {
        $sites = $this->sites();
        if ($sites === null) {
            return Result::successWithNullableObject(null, CompareFigures::class, 'Compare Providers needs both TMDB and TVDB.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $seasons = $this->seasonsCounted($sites, null);
        if ($seasons->isFailure()) {
            return $seasons;
        }
        $counts = [];
        foreach (CompareSide::cases() as $side) {
            $titles = $this->titlesCounted($side, $sites, null);
            if ($titles->isFailure()) {
                return $titles;
            }
            $records = $this->recordsCounted($side, $sites, null);
            if ($records->isFailure()) {
                return $records;
            }
            $counts[$side->value] = [
                ReviewMatchesQuery::COMPARE_TITLES  => $titles->getValue(),
                ReviewMatchesQuery::COMPARE_RECORDS => array_sum($records->getValue()),
                ReviewMatchesQuery::COMPARE_SEASONS => $side === CompareSide::Tvdb ? $seasons->getValue()['noOrder'] : $seasons->getValue()['differ'],
            ];
        }

        return Result::successWithObject(new CompareFigures($counts), 'Compare Providers counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of a view of Compare Providers: its rows, its total under the search, the count of
     * the whole view on the side shown, which the page writes beside the view's name, and for
     * Only on TVDB or TMDB how many titles wait under Title: No Match instead and whether its titles carry the
     * having site's count of votes, which orders them, and for Unlinked Records how many records
     * name another record and how many name none.
     *
     * The provider type of the site that has the titles and of the site that lacks them name the
     * logos in the headings of Unlinked Records.
     *
     * @return Result<array{titles: list<CompareTitleRow>, records: list<CompareRecordRow>, seasons: list<CompareSeasonsRow>, names: array{other: int, none: int}, undecided: int, ranked: bool, total: int, whole: int, page: int, pages: int, available: bool, hasType?: string, lacksType?: string}>
     */
    public function page(ReviewMatchesQuery $query): Result
    {
        $empty = ['titles' => [], 'records' => [], 'seasons' => [], 'names' => ['other' => 0, 'none' => 0], 'undecided' => 0, 'ranked' => false, 'total' => 0, 'whole' => 0, 'page' => 1, 'pages' => 1];
        $sites = $this->sites();
        if ($sites === null) {
            return Result::successWithArray($empty + ['available' => false], 'Compare Providers is off.', LogLevel::Debug);
        }
        $search = $query->titleSearch();
        $side = $query->side;
        $view = $query->view;
        $names = ['other' => 0, 'none' => 0];
        $undecided = 0;
        if ($view === ReviewMatchesQuery::COMPARE_RECORDS) {
            $counted = $this->recordsCounted($side, $sites, $search);
            if ($counted->isFailure()) {
                return $counted;
            }
            $names = $counted->getValue();
            $total = $query->group === '' ? array_sum($names) : $names[$query->group] ?? 0;
            $unsearched = $search === null ? $counted : $this->recordsCounted($side, $sites, null);
            if ($unsearched->isFailure()) {
                return $unsearched;
            }
            $whole = array_sum($unsearched->getValue());
        } elseif ($view === ReviewMatchesQuery::COMPARE_SEASONS) {
            $counted = $this->seasonsCounted($sites, $search);
            if ($counted->isFailure()) {
                return $counted;
            }
            $total = $side === CompareSide::Tvdb ? $counted->getValue()['noOrder'] : $counted->getValue()['differ'];
            $unsearched = $search === null ? $counted : $this->seasonsCounted($sites, null);
            if ($unsearched->isFailure()) {
                return $unsearched;
            }
            $whole = $side === CompareSide::Tvdb ? $unsearched->getValue()['noOrder'] : $unsearched->getValue()['differ'];
        } else {
            $counted = $this->titlesCounted($side, $sites, $search);
            $waiting = $this->titlesCounted($side, $sites, null, MetadataProviderMatchState::Review);
            if ($counted->isFailure()) {
                return $counted;
            }
            if ($waiting->isFailure()) {
                return $waiting;
            }
            $total = $counted->getValue();
            $undecided = $waiting->getValue();
            $unsearched = $search === null ? $counted : $this->titlesCounted($side, $sites, null);
            if ($unsearched->isFailure()) {
                return $unsearched;
            }
            $whole = $unsearched->getValue();
        }
        $pages = max(1, (int) ceil($total / $query->pageSize));
        $page = min($query->page, $pages);
        $offset = ($page - 1) * $query->pageSize;
        $rows = match ($view) {
            ReviewMatchesQuery::COMPARE_RECORDS => $this->records($side, $sites, $query, $offset),
            ReviewMatchesQuery::COMPARE_SEASONS => $this->seasons($side, $sites, $query, $offset),
            default => $this->titleRows($side, $sites, $query, $offset),
        };
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_replace($empty, $rows->getValue(), [
                'names' => $names, 'undecided' => $undecided, 'total' => $total, 'whole' => $whole, 'page' => $page, 'pages' => $pages, 'available' => true,
                'hasType' => $sites->type($side->has()), 'lacksType' => $sites->type($side->lacks()),
            ]),
            'Compare Providers read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The count of Only on TVDB or TMDB on one side, or with `$state` Review the count of the titles
     * that wait under Title: No Match instead, stored until a table it read changes for the same reason and
     * under the same rule as {@see self::recordsCounted()}.
     *
     * @return Result<int>
     */
    private function titlesCounted(CompareSide $side, CompareSites $sites, ?TitleSearch $search, MetadataProviderMatchState $state = MetadataProviderMatchState::NotFound): Result
    {
        if ($search !== null) {
            return $this->repository->titlesCount($side, $sites, $search, $state);
        }

        return $this->kept->remember(
            'compare-titles:' . $state->value . ':' . $side->value . ':' . $sites->tvdbType . ':' . $sites->tvdb . ':' . $sites->tmdbType . ':' . $sites->tmdb,
            fn(): Result => $this->repository->titlesCount($side, $sites, null, $state),
        );
    }

    /**
     * The counts of Unlinked Records on one side. The Matches list draws the count of the whole
     * view on every page of Metadata Matches, and it reads every title both sites hold, which takes
     * about 140 ms on a large library, so that count is stored once for every worker in
     * {@see SharedCounts} and kept until a write lands in a table it reads. A count under a search
     * is read each time, because a stored count's key is never a person's input.
     *
     * @return Result<array{other: int, none: int}>
     */
    private function recordsCounted(CompareSide $side, CompareSites $sites, ?TitleSearch $search): Result
    {
        if ($search !== null) {
            return $this->repository->recordsCounts($side, $sites, $search);
        }

        return $this->kept->remember(
            'compare-records:' . $side->value . ':' . $sites->tvdbType . ':' . $sites->tvdb . ':' . $sites->tmdbType . ':' . $sites->tmdb,
            fn(): Result => $this->repository->recordsCounts($side, $sites),
        );
    }

    /**
     * The counts of Different Seasons, stored until a table they read changes for the same reason and
     * under the same rule as {@see self::recordsCounted()}.
     *
     * @return Result<array{differ: int, noOrder: int}>
     */
    private function seasonsCounted(CompareSites $sites, ?TitleSearch $search): Result
    {
        if ($search !== null) {
            return $this->repository->seasonsCounts($sites, $search);
        }

        return $this->kept->remember(
            'compare-seasons:' . $sites->tvdbType . ':' . $sites->tvdb . ':' . $sites->tmdbType . ':' . $sites->tmdb,
            fn(): Result => $this->repository->seasonsCounts($sites),
        );
    }

    /** @return Result<array{titles: list<CompareTitleRow>, ranked: bool}> */
    private function titleRows(CompareSide $side, CompareSites $sites, ReviewMatchesQuery $query, int $offset): Result
    {
        $read = $this->repository->titlesPage($side, $sites, $query->titleSearch(), $query->pageSize, $offset);
        if ($read->isFailure()) {
            return $read;
        }
        $has = $sites->type($side->has());
        $lacks = $sites->type($side->lacks());
        $named = [];
        foreach ($read->getValue() as $row) {
            if ($row['namedId'] !== '') {
                $named[$row['id']] = ['kind' => $row['kind'] ?? MediaKind::Series, 'id' => $row['namedId']];
            }
        }
        $gone = $this->titleMatching->goneIds($lacks, $named);
        $cards = $this->titleMatching->compareRows($lacks, array_map(static fn(array $row): int => $row['id'], $read->getValue()));
        if ($cards->isFailure()) {
            return $cards;
        }
        $rows = [];
        $ranked = false;
        $connections = $this->managerConnections($read->getValue());
        foreach ($read->getValue() as $row) {
            $ranked = $ranked || ($row['votes'] ?? 0) > 0;
            $kind = ($row['kind'] ?? MediaKind::Series)->titleKind();
            $namedGone = isset($gone[$row['id']]);
            // The manager that names the title's ID opens it, so a person told to remove the title
            // there and add it again reaches it at once. A manager that is off gives no link.
            $manager = $row['namedId'] === '' ? null : $this->links->buildMediaManagerLink($row['namedConnection'] ?? null, $row['namedSlug'] ?? '', null);
            $opens = $manager !== null && $manager['available'] && $manager['in_use'];
            $rows[] = new CompareTitleRow(
                $row['id'],
                $row['kind'],
                $row['title'],
                $row['year'],
                $row['hasId'],
                MetadataProviderTitlePage::url($has, $kind, $row['hasId']),
                CompareTitleRow::knows($side->lacksLabel(), $row['markedNotOn'], ConnectionTypes::find($row['namedBy'])->label ?? $row['namedBy'], $row['namedId'], $namedGone, $row['kind'] ?? MediaKind::Series),
                MetadataProviderTitlePage::searchUrl($lacks, $kind, $row['title']),
                MetadataProviderTitlePage::addUrl($lacks, $kind),
                $namedGone,
                $cards->getValue()[$row['id']] ?? null,
                $opens ? $manager['url'] : '',
                $opens ? $manager['label'] : '',
                CompareTitleRow::goneHtml($side->lacksLabel(), $row['markedNotOn'], ConnectionTypes::find($row['namedBy'])->label ?? $row['namedBy'], $row['namedId'], $namedGone),
                $opens ? $connections[$row['namedConnection'] ?? 0] ?? '' : '',
            );
        }

        return Result::successWithArray(['titles' => $rows, 'ranked' => $ranked], 'Missing titles read.', LogLevel::Debug);
    }

    /**
     * The name of each connection a row's media manager link opens, by its id, for the kinds of which
     * more than one connection is on. A kind with one connection on names none, because the kind's
     * own name says which it is.
     *
     * @param list<array<string, mixed>> $rows The rows of Only on TVDB or TMDB as the repository reads them.
     * @return array<int, string>
     */
    private function managerConnections(array $rows): array
    {
        if (array_filter($rows, static fn(array $row): bool => ($row['namedConnection'] ?? null) !== null) === []) {
            return [];
        }
        $listed = $this->connectionRepository->listConnections()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return [];
        }
        $on = array_filter($listed->getValue(), static fn(array $connection): bool => $connection['enabled']);
        $kinds = array_count_values(array_map(static fn(array $connection): string => strtolower($connection['type']), $on));
        $names = [];
        foreach ($on as $connection) {
            if (($kinds[strtolower($connection['type'])] ?? 0) > 1) {
                $names[$connection['id']] = $connection['name'];
            }
        }

        return $names;
    }

    /** @return Result<array{records: list<CompareRecordRow>}> */
    private function records(CompareSide $side, CompareSites $sites, ReviewMatchesQuery $query, int $offset): Result
    {
        $read = $this->repository->recordsPage($side, $sites, $query->group, $query->titleSearch(), $query->pageSize, $offset);
        if ($read->isFailure()) {
            return $read;
        }
        $has = $sites->type($side->has());
        $lacks = $sites->type($side->lacks());
        $rows = [];
        foreach ($read->getValue() as $row) {
            $kind = ($row['kind'] ?? MediaKind::Series)->titleKind();
            $rows[] = new CompareRecordRow(
                $row['id'],
                $row['kind'],
                $row['title'],
                $row['year'],
                $row['lacksId'],
                MetadataProviderTitlePage::url($lacks, $kind, $row['lacksId']),
                $row['lacksNames'],
                $row['hasId'],
                MetadataProviderTitlePage::url($has, $kind, $row['hasId']),
                $row['hasNames'],
                MetadataProviderTitlePage::editUrl($lacks, $kind, $row['lacksId'], $row['lacksSlug'], ProviderEditPage::Ids),
            );
        }

        return Result::successWithArray(['records' => $rows], 'Unlinked records read.', LogLevel::Debug);
    }

    /**
     * One page of Different Seasons, the series in which the most seasons differ first.
     *
     * The count of seasons that differ is the one the page shows above each table, which depends
     * on which TMDB order fits best and on how the table names its rows, so every series of the
     * view is read in order by name and ranked through {@see CompareSeasonsRow::ranked()} before
     * the page is cut from them. A view holds about a thousand series on a large library, and only
     * the page's series also have their files on disk read.
     *
     * @return Result<array{seasons: list<CompareSeasonsRow>}>
     */
    private function seasons(CompareSide $side, CompareSites $sites, ReviewMatchesQuery $query, int $offset): Result
    {
        $read = $this->repository->seasonsPage($side, $sites, $query->titleSearch(), PHP_INT_MAX, 0);
        if ($read->isFailure() || $read->getValue() === []) {
            return $read->isFailure() ? $read : Result::successWithArray(['seasons' => []], 'No series split differently.', LogLevel::Debug);
        }
        $listed = $this->repository->seasonsOf($sites, array_map(static fn(array $row): int => $row['id'], $read->getValue()));
        if ($listed->isFailure()) {
            return $listed;
        }
        $series = MediaKind::Series->titleKind();
        $rows = [];
        foreach ($read->getValue() as $row) {
            $of = $listed->getValue()[$row['id']];
            $rows[] = new CompareSeasonsRow(
                $row['id'],
                $row['title'],
                $row['year'],
                $this->artworkUrls->build($row['id'], ArtworkKind::Poster->value),
                $row['tmdbId'],
                MetadataProviderTitlePage::url($sites->tmdbType, $series, $row['tmdbId']),
                $row['tvdbId'],
                MetadataProviderTitlePage::url($sites->tvdbType, $series, $row['tvdbId']),
                MetadataProviderTitlePage::seasonsUrl($sites->tmdbType, $row['tmdbId']),
                MetadataProviderTitlePage::seasonsUrl($sites->tvdbType, $row['tvdbId'], $of['tvdbSlug']),
                [],
                $of['tmdb'],
                self::orderName($of['tmdbOrder']),
                $of['tvdb'],
                self::orderName($of['tvdbOrder']),
                array_map(static fn(array $order): array => ['name' => self::orderName($order['name'])] + $order, $of['orders']),
            );
        }
        $page = array_slice(CompareSeasonsRow::ranked($rows), $offset, $query->pageSize);
        if ($page === []) {
            return Result::successWithArray(['seasons' => []], 'No series split differently on this page.', LogLevel::Debug);
        }
        $ids = array_map(static fn(CompareSeasonsRow $row): int => $row->titleId, $page);
        $disk = $this->orders->seasons($ids);
        if ($disk->isFailure()) {
            return $disk;
        }
        // A failed read of where the cards stand leaves Open in Episode Matching out, and the tables stay.
        $places = $this->places->of($ids)->log($this->resultHandler, __METHOD__);
        $placed = $places->isSuccess() ? $places->getValue() : [];

        return Result::successWithArray(
            ['seasons' => array_map(static fn(CompareSeasonsRow $row): CompareSeasonsRow => $row->withOnDisk($disk->getValue()[$row->titleId]['files'] ?? [], $placed[$row->titleId] ?? null), $page)],
            'Series split differently read.',
            LogLevel::Debug,
        );
    }

    /** The name of an order as a row of the season table shows it, such as Aired for `aired`. */
    private static function orderName(string $name): string
    {
        return EpisodeOrder::tryFrom($name)?->label() ?? ($name === '' ? EpisodeOrder::Aired->label() : $name);
    }

    /** Both sites with the first usable connection of each, or null while either has none. */
    private function sites(): ?CompareSites
    {
        $found = [];
        foreach ([ExternalIdScheme::Tvdb, ExternalIdScheme::Tmdb] as $scheme) {
            $type = array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme);
            if ($type === null) {
                return null;
            }
            $ids = [];
            foreach ($this->availability->usableConnections($type) as $connection) {
                $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
                if ($id->isSuccess() && $id->getValue() > 0) {
                    $ids[] = $id->getValue();
                }
            }
            if ($ids === []) {
                return null;
            }
            $found[$scheme->value] = [$type, min($ids)];
        }

        return new CompareSites($found['tvdb'][0], $found['tvdb'][1], $found['tmdb'][0], $found['tmdb'][1]);
    }
}
