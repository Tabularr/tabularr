<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\Library\Merge\MetadataMergeService;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\Models\ArtworkKind;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderAsk;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderLists;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderFailureText;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderListedNow;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Repositories\EpisodeOrderReviewRepository;

/**
 * Metadata Matches' Episode Orders view, the orders a series' Order tab shows, and the side by
 * side list where a person says which episode a file holds.
 *
 * It scores and shows. Choosing an order for the app goes through {@see EpisodeOrderChoices}, and
 * nothing here sets an order on a media server.
 */
class EpisodeOrderReview
{
    public function __construct(
        private readonly EpisodeOrderReviewRepository $review,
        private readonly EpisodeOrderRepository $orders,
        private readonly EpisodeOrderLists $lists,
        private readonly EpisodeOrderUpkeep $upkeep,
        private readonly EpisodeMapRepository $map,
        private readonly MetadataMergeService $merge,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly MetadataProviderEpisodesRegistry $episodes,
        private readonly OrderChangeRepository $changes,
        private readonly ProviderAvailability $availability,
        private readonly ConnectionRepository $connectionRepository,
        private readonly ArtworkProxyUrlBuilder $artworkUrls,
        private readonly MetadataChoiceResolver $metadataChoices,
        private readonly ResultHandler $resultHandler,
        private readonly WrongEpisodeReview $wrong,
        private readonly EpisodeRenameRepository $renames,
        private readonly PlexmatchReaders $plexmatchReaders,
        private readonly MetadataProviderTitleChoiceRepository $titleChoices,
    ) {}

    /** Whether the view has a provider whose orders it can show. */
    public function available(): bool
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);

        return $tmdb !== '' && $this->availability->usableConnections($tmdb) !== [];
    }

    /**
     * What one read of the stored episode order groups adds to them, which a caller that reads
     * both {@see counts()} and {@see waitingSeries()} reads once and hands to each.
     *
     * @return Result<EpisodeOrderGroupSnapshot>
     */
    public function snapshot(): Result
    {
        return $this->review->snapshot();
    }

    /**
     * How many series each group holds, the groups in their order. Without what was set, Set in
     * Tabularr and Set in Plex are left out, because nothing waits in them, so the top bar, which
     * reads only what waits, runs neither of their counts.
     *
     * @return Result<array<string, int>> Keyed by group.
     */
    public function counts(?EpisodeOrderGroupSnapshot $snapshot = null, bool $whatWasSet = true): Result
    {
        $taken = $this->snapshotOr($snapshot);
        if ($taken->isFailure()) {
            return $taken;
        }
        $snapshot = $taken->getValue();
        $read = $this->review->counts($snapshot);
        if ($read->isFailure()) {
            return $read;
        }
        $counts = [];
        foreach (EpisodeOrderGroup::cases() as $group) {
            if ($whatWasSet || !$group->listsWhatWasSet()) {
                $counts[$group->value] = $read->getValue()[$group->value] ?? 0;
            }
        }
        if (!$whatWasSet) {
            return Result::successWithArray($counts, 'Episode order groups that can wait counted.', LogLevel::Debug);
        }
        $changed = $this->changes->count();
        if ($changed->isFailure()) {
            return $changed;
        }
        $counts[EpisodeOrderGroup::Changed->value] = $changed->getValue();
        $chosen = $this->titleChoices->chosenOrdersCount($this->service(ExternalIdScheme::Tmdb));
        if ($chosen->isFailure()) {
            return $chosen;
        }
        $counts[EpisodeOrderGroup::Chosen->value] = $chosen->getValue();

        return Result::successWithArray($counts, 'Episode order groups counted.', LogLevel::Debug);
    }

    /**
     * The series that a media server shows a file of as the wrong episode and that wait under
     * Episodes, in one of {@see EpisodeOrderGroup::waiting()}, whose files show right once the
     * series has its order. Media Server Episodes lists their files under Waiting for Episode Matching and
     * the rest under Wrong Episodes. None while Episode Matching is off.
     *
     * @return Result<list<int>>
     */
    public function waitingSeries(?EpisodeOrderGroupSnapshot $snapshot = null): Result
    {
        if (!$this->available()) {
            return Result::successWithArray([], 'Episode Matching is off.', LogLevel::Debug);
        }
        $taken = $this->snapshotOr($snapshot);
        if ($taken->isFailure()) {
            return $taken;
        }
        $snapshot = $taken->getValue();
        $groups = $this->review->wrongSeriesGroups($snapshot);
        if ($groups->isFailure()) {
            return $groups;
        }
        $waiting = array_map(static fn(EpisodeOrderGroup $group): string => $group->value, EpisodeOrderGroup::waiting());

        return Result::successWithArray(array_keys(array_filter($groups->getValue(), static fn(string $group): bool => in_array($group, $waiting, true))), 'Waiting series read.', LogLevel::Debug);
    }

    /**
     * The series a view of Media Server Episodes keeps: Waiting for Episode Matching those that wait under
     * Episodes, and Wrong Episodes every other series. While Episode Matching is off no series waits there,
     * so Wrong Episodes keeps every file and Waiting for Episode Matching none. A view narrowed to one series
     * keeps every file of it, because Metadata Matches opens the one view that lists that series'
     * files, which {@see ProviderMatchReview::wrongViewOf()} names.
     *
     * @return Result<ShownEpisodeSeries|null> Null for every series.
     */
    public function wrongViewSeries(bool $waiting, ?int $titleId = null): Result
    {
        if ($titleId !== null) {
            return Result::successWithNullableObject(null, ShownEpisodeSeries::class, 'One series keeps every file.', LogLevel::Debug);
        }
        $series = $this->waitingSeries();
        if ($series->isFailure()) {
            return $series;
        }
        $ids = $series->getValue();
        $split = match (true) {
            $waiting => ShownEpisodeSeries::only($ids),
            $ids === [] => null,
            default => ShownEpisodeSeries::except($ids),
        };

        return Result::successWithNullableObject($split, ShownEpisodeSeries::class, 'Series of the view read.', LogLevel::Debug);
    }

    /**
     * How many series of a group hold a search's text in their name, year, or folder, which is
     * the total Episode Orders shows while a person searches.
     *
     * @return Result<int>
     */
    public function searchedCount(EpisodeOrderGroup $group, TitleSearch $search): Result
    {
        if ($group === EpisodeOrderGroup::Changed) {
            return $this->changes->count($search);
        }
        if ($group === EpisodeOrderGroup::Chosen) {
            return $this->titleChoices->chosenOrdersCount($this->service(ExternalIdScheme::Tmdb), $search);
        }
        $snapshot = $this->review->snapshot();

        return $snapshot->isFailure() ? $snapshot : $this->review->searchedCount($snapshot->getValue(), $group, $search);
    }

    /**
     * One page of a group. A negative limit reads the group whole. A search keeps the series
     * whose name, year, or folder holds its text.
     *
     * @return Result<list<EpisodeOrderReviewRow>>
     */
    public function page(EpisodeOrderGroup $group, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $snapshot = $this->review->snapshot();
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $listed = $this->review->page($snapshot->getValue(), $tmdb, $this->service(ExternalIdScheme::Tvdb), $group, $limit, $offset, $search);
        if ($listed->isFailure() || $listed->getValue() === []) {
            return $listed->isFailure() ? $listed : Result::successWithArray([], 'Nothing in this group.', LogLevel::Debug);
        }

        return $this->rowsOf($listed->getValue(), $tmdb);
    }

    /**
     * One series as its card shows it now, in the group it is in now, or null for a series with
     * no files. A card draws itself again from it after Use and Undo, so the next step stays in
     * reach and the card says what changed.
     *
     * @return Result<EpisodeOrderReviewRow|null>
     */
    public function rowFor(int $titleId): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $found = $this->review->find($tmdb, $this->service(ExternalIdScheme::Tvdb), $titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if (!is_array($row)) {
            return Result::successWithNullableObject(null, EpisodeOrderReviewRow::class, 'No series with files.', LogLevel::Debug);
        }
        $rows = $this->rowsOf([$row], $tmdb);
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithNullableObject($rows->getValue()[0] ?? null, EpisodeOrderReviewRow::class, 'Series read.', LogLevel::Debug);
    }

    /**
     * The cards of these grouped rows, read 500 series at a time.
     *
     * @param list<array<string, mixed>> $listed
     * @return Result<list<EpisodeOrderReviewRow>>
     */
    private function rowsOf(array $listed, string $tmdb): Result
    {
        $rows = [];
        foreach (array_chunk($listed, 500) as $chunk) {
            $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $chunk);
            $orders = $this->orders->ordersOf($ids, $tmdb);
            $seasons = $this->review->seasons($ids);
            if ($orders->isFailure()) {
                return $orders;
            }
            if ($seasons->isFailure()) {
                return $seasons;
            }
            $failed = $this->orders->failedOf($ids, $tmdb);
            if ($failed->isFailure()) {
                return $failed;
            }
            $byTitle = [];
            foreach ($orders->getValue() as $order) {
                $byTitle[$order->mediaTitleId][] = $order;
            }
            $failures = [];
            foreach ($failed->getValue() as $order) {
                $failures[$order->mediaTitleId][] = EpisodeOrderFailureText::sentence(self::providerLabel($tmdb), $order);
            }
            // What the servers show and who names the files only add to a row, so a failed read
            // is logged and the rows are drawn without them.
            $servers = $this->wrong->seriesOnServers($ids)->log($this->resultHandler, __METHOD__);
            $managers = $this->renames->managersOf($ids)->log($this->resultHandler, __METHOD__);
            foreach ($chunk as $row) {
                $titleId = RowCast::int($row['id'] ?? null);
                $of = $seasons->getValue()[$titleId] ?? ['files' => [], 'listed' => []];
                $manager = $managers->isSuccess() ? $managers->getValue()[$titleId][0] ?? '' : '';
                $rows[] = $this->row(
                    $row,
                    $byTitle[$titleId] ?? [],
                    $of['files'],
                    $of['listed'],
                    $failures[$titleId] ?? [],
                    array_map(fn(array $server): EpisodeServerShows => EpisodeServerShows::of($server, $this->plexmatchReaders->forType($server['service']) !== null, ConnectionTypes::find($server['service'])->label ?? ''), $servers->isSuccess() ? $servers->getValue()[$titleId] ?? [] : []),
                    $manager === '' ? '' : ConnectionTypes::find($manager)->label ?? $manager,
                );
            }
        }

        return Result::successWithArray($rows, 'Episode orders read.', LogLevel::Debug);
    }

    /**
     * One page of the series whose TMDB episode order a person set in Tabularr, the newest first,
     * which Set in Tabularr lists. A negative limit reads them all. A search keeps the series whose
     * name, year, or folder holds its text.
     *
     * @return Result<list<PersonOrderChoice>>
     */
    public function chosen(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        return $this->titleChoices->chosenOrdersPage($this->service(ExternalIdScheme::Tmdb), $limit, $offset, $search);
    }

    /**
     * The sentence that names the views of Episode Matching these series are listed under now,
     * which the toast of a finished Set Episode Order in Plex adds, '' when none is listed.
     *
     * @param list<int> $titleIds
     * @return Result<string>
     */
    public function listedNow(array $titleIds): Result
    {
        $snapshot = $this->review->snapshot();
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $groups = $this->review->groupsOf($snapshot->getValue(), $titleIds);
        if ($groups->isFailure()) {
            return $groups;
        }
        $changed = $this->titleIds(EpisodeOrderGroup::Changed);
        if ($changed->isFailure()) {
            return $changed;
        }
        $byTitle = [];
        foreach ($titleIds as $titleId) {
            $byTitle[$titleId] = EpisodeOrderGroup::tryFrom($groups->getValue()[$titleId] ?? '');
        }

        return Result::successWithString(EpisodeOrderListedNow::sentence($byTitle, array_values(array_intersect($titleIds, $changed->getValue()))), '', LogLevel::Debug);
    }

    /**
     * The series of a group, by title.
     *
     * @return Result<list<int>>
     */
    public function titleIds(EpisodeOrderGroup $group): Result
    {
        if ($group === EpisodeOrderGroup::Chosen) {
            $chosen = $this->chosen(-1, 0);

            return $chosen->isFailure() ? $chosen : Result::successWithArray(array_map(static fn(PersonOrderChoice $choice): int => $choice->titleId, $chosen->getValue()), '', LogLevel::Debug);
        }
        if ($group === EpisodeOrderGroup::Changed) {
            $changes = $this->changes->page(-1, 0);

            return $changes->isFailure() ? $changes : Result::successWithArray(array_values(array_unique(array_filter(array_map(
                static fn(OrderChange $change): ?int => $change->changedSince() ? null : $change->titleId,
                $changes->getValue(),
            ), is_int(...)))), '', LogLevel::Debug);
        }
        $snapshot = $this->review->snapshot();
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $listed = $this->review->page($snapshot->getValue(), $this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb), $group, -1, 0);

        return $listed->isFailure() ? $listed : Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $listed->getValue()), '', LogLevel::Debug);
    }

    /**
     * One page of the series whose order the app set in a media server, the newest first. A
     * search keeps the series whose name, year, or folder holds its text.
     *
     * @return Result<list<OrderChange>>
     */
    public function changes(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        return $this->changes->page($limit, $offset, $search);
    }

    /**
     * Hides a series from the view, or shows it again.
     *
     * @return Result<string> The notice the page shows.
     */
    public function setHidden(int $titleId, bool $hidden): Result
    {
        $done = $this->review->setHidden($titleId, $this->service(ExternalIdScheme::Tmdb), $hidden);

        return $done->isFailure() ? $done : Result::successWithString(
            $hidden ? 'Hidden. It stays under Hidden until you unhide it.' : 'Unhidden. It is back in its group.',
            'Episode orders visibility changed.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every order of a series with how its files fit, for the Order tab and the side by side list.
     * The files are counted now, as the rows of that list are, where a page of series reads the
     * counts of the last merge.
     *
     * @return Result<list<EpisodeOrderLine>> Empty for a title that is no series with files.
     */
    public function linesFor(int $titleId): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $tvdb = $this->service(ExternalIdScheme::Tvdb);
        $found = $this->review->find($tmdb, $tvdb, $titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if (!is_array($row)) {
            return Result::successWithArray([], 'No series with files.', LogLevel::Debug);
        }
        $orders = $this->orders->ordersOf([$titleId], $tmdb, members: true);
        $seasons = $this->review->seasons([$titleId]);
        $files = $this->map->files($titleId);
        $matches = $this->map->matches($titleId, $tmdb);
        if ($orders->isFailure()) {
            return $orders;
        }
        if ($seasons->isFailure()) {
            return $seasons;
        }
        if ($files->isFailure() || $matches->isFailure()) {
            return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $counted = array_map(
            static fn(StoredEpisodeOrder $order): StoredEpisodeOrder => $order->withScore(EpisodeOrderScore::of($files->getValue(), $matches->getValue(), $order->members())),
            $orders->getValue(),
        );
        usort($counted, StoredEpisodeOrder::byFit(...));
        $lines = [];
        // Compare Episodes says when Plex shows the series in the order compared already.
        $plexNow = $this->plexNow($row);
        foreach ($this->lines($row, $counted, $seasons->getValue()[$titleId]['listed'] ?? []) as $line) {
            $line = $line->withInPlexNow($plexNow($line));
            // An order the app stores as the series' own episodes rather than as a list of places.
            if ($counted === [] || $line->service !== $tmdb) {
                $own = $this->ownEpisodes($titleId, $line->service);
                $ownMatches = $this->map->matches($titleId, $line->service);
                if ($own->isFailure() || $ownMatches->isFailure()) {
                    return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
                }
                $line = $line->withScore(EpisodeOrderScore::of($files->getValue(), $ownMatches->getValue(), $own->getValue()));
            }
            $lines[] = $line;
        }

        return Result::successWithArray($lines, 'Episode orders read.', LogLevel::Debug);
    }

    /**
     * The series with files their picked order does not hold, as far as the stored TMDB orders say.
     *
     * @param array<int, EpisodeOrderPick> $picks Keyed by title id.
     * @return Result<list<int>> Title ids.
     */
    public function lacking(array $picks): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $picked = array_filter($picks, static fn(EpisodeOrderPick $pick): bool => $pick->service === $tmdb);
        $titles = [];
        foreach (array_chunk(array_keys($picked), 500) as $chunk) {
            $orders = $this->orders->ordersOf($chunk, $tmdb);
            if ($orders->isFailure()) {
                return $orders;
            }
            foreach ($orders->getValue() as $order) {
                if (($order->score->missing ?? 0) > 0 && $order->value() === EpisodeOrderPanel::valueOf($picked[$order->mediaTitleId]->order)) {
                    $titles[] = $order->mediaTitleId;
                }
            }
        }

        return Result::successWithArray($titles, 'Series without their files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** How many specials of a series are on disk, which no score counts. */
    public function specials(int $titleId): int
    {
        $seasons = $this->review->seasons([$titleId])->log($this->resultHandler, __METHOD__);

        return $seasons->isSuccess() ? $seasons->getValue()[$titleId]['files'][0] ?? 0 : 0;
    }

    /** Whether TMDB holds the series' episodes and its other orders were never fetched. */
    public function canFetch(int $titleId): bool
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $found = $this->review->find($tmdb, $this->service(ExternalIdScheme::Tvdb), $titleId)->log($this->resultHandler, __METHOD__);
        $row = $found->isSuccess() ? $found->getValue() : null;

        // An order that failed was not fetched either.
        return is_array($row) && $this->available()
            && (RowCast::nullableString($row['episode_lists_fetched_at'] ?? null) === null || $this->failures($titleId) !== [])
            && RowCast::nullableString($row['episodes_fetched_at'] ?? null) !== null;
    }

    /**
     * Why orders of a series could not be fetched, one sentence each.
     *
     * @return list<string>
     */
    public function failures(int $titleId): array
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $failed = $this->orders->failedOf([$titleId], $tmdb)->log($this->resultHandler, __METHOD__);

        return $failed->isSuccess() ? array_map(static fn(StoredEpisodeOrder $order): string => EpisodeOrderFailureText::sentence(self::providerLabel($tmdb), $order), $failed->getValue()) : [];
    }

    /**
     * Fetches and scores every TMDB order of a series. A pass does it for a series that does not
     * fit the Aired order, so a person asks for one that fits.
     *
     * @return Result<string> The notice the page shows.
     */
    public function fetchOrders(int $titleId): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $found = $this->review->find($tmdb, $this->service(ExternalIdScheme::Tvdb), $titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $providerId = is_array($found->getValue()) ? RowCast::string($found->getValue()['tmdb_provider_id'] ?? null) : '';
        $connection = $this->availability->usableConnections($tmdb)[0] ?? null;
        $titles = $this->titles->forType($tmdb);
        $episodes = $this->episodes->forType($tmdb);
        if ($connection === null || $titles === null || $episodes === null || $providerId === '') {
            return Result::invalidArgumentFailure('TMDB has no orders of this series to fetch.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $connectionId = $this->connectionRepository->getIdByConfigKey($connection->id);
        if ($connectionId->isFailure()) {
            return Result::databaseFailure($connectionId->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        // The names the orders hold are in the language the title's own episodes are asked in.
        $choices = $this->metadataChoices->forTitles([$titleId]);
        if ($choices->isFailure()) {
            return Result::databaseFailure($choices->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $chosen = $choices->getValue()->for($titleId);
        $pass = new MetadataProviderPass();
        $locale = new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry);
        $answer = $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => $providerId, 'locale' => $locale]], $pass)[0] ?? null;
        if ($answer?->isFailure() === true) {
            return Result::dependencyFailure(ReaderMessage::of($answer), LogLevel::Notice)->withCause($answer)->withCategory(LogCategory::forClass(self::class));
        }
        $title = $answer?->getValue();
        if (!$title instanceof MetadataProviderTitle) {
            return Result::dependencyFailure('TMDB did not answer.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $fetched = $this->lists->fetch($connection, $connectionId->getValue(), $episodes, $locale, $pass, $titleId, $title, EpisodeOrderAsk::Every);
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $scored = $this->upkeep->score([$titleId]);
        if ($scored->isFailure()) {
            return Result::databaseFailure($scored->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // Each order that failed has a line of its own with the reason.
        return $fetched->getValue()->complete
            ? Result::successWithString('', 'Episode orders fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::dependencyFailure('TMDB ended the fetch before every order was asked for. Those that answered are kept.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The side by side list of a series in one order: every file with its episode there.
     *
     * `setInPlex` says whether a media server offers episode orders for the series, so Compare
     * Episodes opens Set Episode Order in Plex for it, and `wish` is the order compared as that
     * dialog names it, or '' where Plex does not list it, so the dialog opens in the order Plex
     * shows.
     *
     * @return Result<array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, rows: list<EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool, setInPlex: bool, wish: string}>
     */
    public function compare(int $titleId, string $service, string $value): Result
    {
        $found = $this->review->find($this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb), $titleId);
        $lines = $this->linesFor($titleId);
        if ($found->isFailure() || $lines->isFailure()) {
            return Result::databaseFailure('The episode orders could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $row = $found->getValue();
        $line = array_find($lines->getValue(), static fn(EpisodeOrderLine $line): bool => $line->service === $service && $line->value === $value)
            ?? array_find($lines->getValue(), static fn(EpisodeOrderLine $line): bool => $line->service === $service && $line->best)
            ?? $lines->getValue()[0] ?? null;
        if (!is_array($row) || $line === null) {
            return Result::invalidArgumentFailure('The series holds no episode order to compare.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $members = $this->members($titleId, $line->service, $line->value);
        $files = $this->map->files($titleId);
        $matches = $this->map->matches($titleId, $line->service);
        if ($members->isFailure() || $files->isFailure() || $matches->isFailure()) {
            return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        [$rows, $free, $held] = $this->compareRows($files->getValue(), $matches->getValue(), $members->getValue());

        return Result::successWithArray([
            'title'    => RowCast::string($row['title'] ?? null),
            'service'  => $line->service,
            'provider' => $line->provider,
            'value'    => $line->value,
            'lines'    => $lines->getValue(),
            'rows'     => $rows,
            'free'     => $free,
            'held'     => $held,
            'answered'  => array_any($rows, static fn(EpisodeCompareRow $compared): bool => $compared->state === EpisodeMatchState::Person),
            'setInPlex' => array_any($lines->getValue(), static fn(EpisodeOrderLine $one): bool => $one->offered !== ''),
            'wish'      => $line->offered === EpisodeOrderLine::OFFERED ? $line->plexWish($line->service === $this->service(ExternalIdScheme::Tvdb) ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb) : '',
        ], 'Episodes compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps what a person said a file holds: `auto` to match it again, `none`, or the provider's
     * episodes it holds, one or more. The episodes are kept once each, in the order the provider
     * lists them, and an episode the provider no longer lists may stay only where the file's answer
     * holds it already, after those listed. The series is merged at once, so its name and date
     * follow.
     *
     * @param list<string> $choice The first value is `auto`, `none`, or an episode, and the rest are further episodes.
     * @return Result<null>
     */
    public function answer(int $titleId, int $entryId, string $service, array $choice): Result
    {
        if (!in_array($service, $this->titles->types(), true)) {
            return Result::invalidArgumentFailure('The provider matches no episodes.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $first = $choice[0] ?? null;
        if ($first === null) {
            return Result::invalidArgumentFailure('The answer names no episode, so nothing was changed.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $before = $this->map->rowsOf($titleId, $service, $entryId);
        if ($before->isFailure()) {
            return Result::databaseFailure($before->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($first === 'auto') {
            $done = $this->map->clearAnswers($titleId, $service, $entryId);
        } else {
            $ids = $first === 'none' ? [] : $this->answeredIds($titleId, $service, $entryId, $choice);
            if ($ids instanceof Result) {
                return $ids;
            }
            $done = $this->map->answer($titleId, $entryId, $service, $ids);
        }
        if ($done->isFailure()) {
            return Result::databaseFailure($done->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($first !== 'auto' && $done->getValue() === 0) {
            return Result::invalidArgumentFailure('The series holds no such episode.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->merged($titleId, $service, $before->getValue(), $entryId);
    }

    /**
     * The episodes a person chose for a file, each once, those the provider lists first in its
     * order and those the file's answer held already that it no longer lists after them.
     *
     * @param list<string> $choice
     * @return list<string>|Result<never>
     */
    private function answeredIds(int $titleId, string $service, int $entryId, array $choice): array|Result
    {
        $held = $this->map->matches($titleId, $service);
        if ($held->isFailure()) {
            return Result::databaseFailure($held->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $answered = $held->getValue()[$entryId] ?? null;
        $kept = $answered?->state === EpisodeMatchState::Person ? array_flip($answered->providerIds) : [];
        $rank = $this->offeredIds($titleId, $service);
        $listed = [];
        $unlisted = [];
        foreach (array_unique($choice) as $id) {
            if (isset($rank[$id])) {
                $listed[$id] = $rank[$id];
            } elseif (isset($kept[$id])) {
                $unlisted[$id] = $kept[$id];
            } else {
                return Result::invalidArgumentFailure('The provider lists no such episode of this series.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }
        asort($listed);
        asort($unlisted);
        // An id of digits is an integer key, so each one is a string again.
        return array_map(strval(...), [...array_keys($listed), ...array_keys($unlisted)]);
    }

    /**
     * Takes back every answer a person gave for a series on one provider.
     *
     * @return Result<null>
     */
    public function clearAnswers(int $titleId, string $service): Result
    {
        $before = $this->map->rowsOf($titleId, $service);
        if ($before->isFailure()) {
            return Result::databaseFailure($before->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $done = $this->map->clearAnswers($titleId, $service);

        return $done->isFailure() ? Result::databaseFailure($done->getMessage())->withCategory(LogCategory::forClass(self::class)) : $this->merged($titleId, $service, $before->getValue());
    }

    /**
     * Merges the series after an answer. A merge that fails puts the series' matches back, so what a
     * person sees refused is not kept.
     *
     * @param list<array<string, mixed>> $before The matches as they were.
     * @param int|null $entryId The one entry answered for.
     * @return Result<null>
     */
    private function merged(int $titleId, string $service, array $before, ?int $entryId = null): Result
    {
        $merged = $this->merge->mergeTitles([$titleId]);
        if ($merged->isSuccess()) {
            return Result::success('Series merged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->map->putBack($titleId, $service, $before, $entryId)->log($this->resultHandler, __METHOD__);

        return Result::databaseFailure($merged->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The order a series that sets none follows on its media server, its library's, named as the
     * Set Episode Order in Plex dialog names it, such as "the library's default, The Movie Database (Aired)",
     * or without a name where the library's order is not known yet. Plex names a library's `aired`
     * Alternate, and a show on it follows TheTVDB's aired order, so the line names both.
     *
     * @param array<string, mixed> $row
     */
    private static function libraryDefault(array $row): string
    {
        $library = RowCast::string($row['library_episode_order'] ?? null);
        if ($library === ShowOrder::LIBRARY_ALTERNATE) {
            return 'the library\'s default, Alternate, which is TVDB Aired';
        }
        $name = ShowOrder::libraryOrderName($library, RowCast::nullableString($row['remote_episode_orders_json'] ?? null));

        return $name === '' ? 'the library\'s default order' : 'the library\'s default, ' . $name;
    }

    /**
     * Where the TMDB order Tabularr numbers the series by came from, in the words the Used in
     * Tabularr tag puts in parentheses after it, such as "from Sonarr" or "your choice", or ''
     * when Tabularr has not chosen one yet or does not know where it came from.
     *
     * @param array<string, mixed> $row
     * @param string $managedBy The media manager that names the series' files, '' for none.
     */
    private static function orderSource(array $row, string $managedBy): string
    {
        if (EpisodeOrder::tryFrom(RowCast::string($row['episode_order'] ?? null)) === null) {
            return '';
        }
        $server = RowCast::nullableString($row['server_service'] ?? null);

        return match (EpisodeOrderSource::tryFrom(RowCast::string($row['episode_order_source'] ?? null))) {
            EpisodeOrderSource::User         => 'your choice',
            EpisodeOrderSource::MediaManager => 'from ' . ($managedBy !== '' ? $managedBy : 'the media manager'),
            EpisodeOrderSource::MediaServer  => 'from ' . ($server !== null ? ConnectionTypes::find($server)->label ?? 'the media server' : 'the media server'),
            EpisodeOrderSource::NfoFile      => 'from the NFO file',
            EpisodeOrderSource::Library      => 'from the library path',
            EpisodeOrderSource::Default      => 'the default',
            null                             => '',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param list<StoredEpisodeOrder> $orders
     * @param array<int, int> $onDisk
     * @param array<string, array<int, int>> $listed
     * @param list<string> $failures
     * @param list<EpisodeServerShows> $servers What each media server shows of the series.
     * @param string $managedBy The media manager that names the series' files, '' for none.
     */
    private function row(array $row, array $orders, array $onDisk, array $listed, array $failures, array $servers = [], string $managedBy = ''): EpisodeOrderReviewRow
    {
        $group = EpisodeOrderGroup::tryFrom(RowCast::string($row['grp'] ?? null)) ?? EpisodeOrderGroup::Needs;
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $shown = $this->lines($row, $orders, $listed);
        ksort($onDisk);
        $order = RowCast::string($row['remote_episode_order_name'] ?? null);
        $newestFits = RowCast::nullableInt($row['newest_episode_fits'] ?? null);
        $plexNow = $this->plexNow($row);
        $shown = array_map(static fn(EpisodeOrderLine $line): EpisodeOrderLine => $line->withInPlexNow($plexNow($line)), $shown);

        return new EpisodeOrderReviewRow(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['title'] ?? null),
            RowCast::nullableInt($row['release_year'] ?? null),
            RowCast::string($row['title_path'] ?? null),
            RowCast::string($row['status'] ?? null),
            $group,
            $onDisk,
            $shown,
            RowCast::nullableString($row['server_service'] ?? null) === null
                ? ''
                : (ConnectionTypes::find(RowCast::string($row['server_service'] ?? null))->label ?? '') . ': ' . ($order !== '' ? $order : self::libraryDefault($row)),
            $this->artworkUrls->build(RowCast::int($row['id'] ?? null), ArtworkKind::Poster->value),
            MetadataProviderTitlePage::url($tmdb, MediaKind::Series->titleKind(), RowCast::string($row['tmdb_provider_id'] ?? null)),
            RowCast::string($row['status'] ?? null) === 'continuing' && $newestFits === 0 && $group === EpisodeOrderGroup::Needs,
            RowCast::nullableString($row['episode_lists_fetched_at'] ?? null) !== null,
            $newestFits === null ? null : $newestFits === 1,
            RowCast::string($row['fetch_failure'] ?? null),
            RowCast::nullableString($row['not_on_provider_at'] ?? null) !== null,
            $failures,
            RowCast::int($row['tvdb_randomized'] ?? null) === 1 && in_array(RowCast::string($row['tvdb_order'] ?? null), ['', EpisodeOrder::Aired->value], true),
            $tmdb,
            RowCast::string($row['tmdb_provider_id'] ?? null),
            $this->plexmatchReaders->forType(RowCast::string($row['server_service'] ?? null)) !== null,
            $servers,
            $managedBy,
            MetadataProviderTitlePage::url($this->service(ExternalIdScheme::Tvdb), MediaKind::Series->titleKind(), RowCast::string($row['tvdb_provider_id'] ?? null)),
            RowCast::string($row['tvdb_provider_id'] ?? null),
            self::orderSource($row, $managedBy),
        );
    }

    /**
     * Which order Plex shows the series in now: the one the show is set to, or its library's when
     * it sets none. The function answers for one line, {@see EpisodeOrderLine::PLEX_CURRENT},
     * {@see EpisodeOrderLine::PLEX_LIBRARY}, or '' for another order or a series no Plex shows.
     *
     * @param array<string, mixed> $row
     * @return \Closure(EpisodeOrderLine): string
     */
    private function plexNow(array $row): \Closure
    {
        $own = RowCast::string($row['remote_episode_order'] ?? null);
        $library = RowCast::string($row['library_episode_order'] ?? null);
        $shown = $own !== '' ? $own : (ShowOrder::LIBRARY_ORDERS[$library] ?? $library);
        $state = $own !== '' ? EpisodeOrderLine::PLEX_CURRENT : EpisodeOrderLine::PLEX_LIBRARY;
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        if (RowCast::nullableString($row['server_service'] ?? null) === null || $shown === '') {
            return static fn(EpisodeOrderLine $line): string => '';
        }

        return static function (EpisodeOrderLine $line) use ($shown, $state, $tmdb): string {
            [$kind, $groupId] = [...explode(':', $line->value, 2), ''];
            $order = EpisodeOrder::tryFrom($kind);
            $id = $order === null ? '' : ServerShow::orderIdOf($line->service === $tmdb ? ExternalIdScheme::Tmdb : ExternalIdScheme::Tvdb, $order, $groupId);

            return $id !== '' && $id === $shown ? $state : '';
        };
    }

    /**
     * The orders of a series: TMDB's, the best first, then TheTVDB's own.
     *
     * @param array<string, mixed> $row
     * @param list<StoredEpisodeOrder> $orders The best fit first.
     * @param array<string, array<int, int>> $listed The episodes each provider's stored list holds by season.
     * @return list<EpisodeOrderLine>
     */
    private function lines(array $row, array $orders, array $listed): array
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $tvdb = $this->service(ExternalIdScheme::Tvdb);
        $offered = $this->offers($row);
        $inUse = [RowCast::string($row['episode_order'] ?? null), RowCast::string($row['episode_order_name'] ?? null)];
        $request = RowCast::string($row['episode_order_request'] ?? null);
        $inUseId = str_starts_with($request, 'id:') && RowCast::int($row['episode_order_fell_back'] ?? null) === 0 ? substr($request, 3) : '';
        $lines = [];
        foreach ($orders as $index => $order) {
            $used = $inUseId !== ''
                ? $order->orderId === $inUseId
                : $order->order->value === $inUse[0] && ($inUse[1] === '' || strcasecmp($order->label(), $inUse[1]) === 0)
                    && !array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->inUse);
            $lines[] = new EpisodeOrderLine($tmdb, self::providerLabel($tmdb), $order->label(), $order->value(), $order->seasons, $order->score, $used, $this->offeredText($offered, $order->order, $order->orderId), $index === 0 && $order->score !== null);
        }
        if ($lines === [] && RowCast::nullableInt($row['episodes_at_number'] ?? null) !== null) {
            $order = EpisodeOrder::tryFrom($inUse[0]) ?? EpisodeOrder::Aired;
            $lines[] = new EpisodeOrderLine($tmdb, self::providerLabel($tmdb), $inUse[1] !== '' ? $inUse[1] : $order->label(), $order->value . ':', $listed[$tmdb] ?? [], self::storedScore($row, 'episodes_'), true, $this->offeredText($offered, $order, ''), true);
        }
        if (RowCast::nullableInt($row['tvdb_at_number'] ?? null) !== null) {
            $order = EpisodeOrder::tryFrom(RowCast::string($row['tvdb_order'] ?? null)) ?? EpisodeOrder::Aired;
            $name = RowCast::string($row['tvdb_order_name'] ?? null);
            $lines[] = new EpisodeOrderLine($tvdb, self::providerLabel($tvdb), $name !== '' ? $name : $order->label(), $order->value . ':', $listed[$tvdb] ?? [], self::storedScore($row, 'tvdb_'), true);
        }

        return $lines;
    }

    /**
     * The counts of a provider's title row, or null for one that an update left to the next merge.
     *
     * @param array<string, mixed> $row
     */
    private static function storedScore(array $row, string $prefix): ?EpisodeOrderScore
    {
        $review = RowCast::nullableInt($row[$prefix . 'to_review'] ?? null);

        return $review === null ? null : new EpisodeOrderScore(
            RowCast::int($row[$prefix . 'at_number'] ?? null),
            RowCast::int($row[$prefix . 'at_another'] ?? null),
            $review,
            RowCast::int($row[$prefix . 'without_match'] ?? null),
            null,
        );
    }

    /**
     * TMDB's orders the series' media server offers, or null when none offers any.
     *
     * @param array<string, mixed> $row
     * @return array<string, true>|null
     */
    private function offers(array $row): ?array
    {
        $json = RowCast::nullableString($row['remote_episode_orders_json'] ?? null);
        if ($json === null) {
            return null;
        }
        $offers = [];
        foreach (Json::decodeArrayOrEmpty($json) as $order) {
            $tmdb = is_array($order) && is_string($order['tmdb'] ?? null) ? $order['tmdb'] : '';
            if ($tmdb !== '') {
                $offers[$tmdb] = true;
            }
        }

        return $offers;
    }

    /** @param array<string, true>|null $offers */
    private function offeredText(?array $offers, EpisodeOrder $order, string $orderId): string
    {
        return match (true) {
            $offers === null => '',
            isset($offers[$orderId !== '' ? $orderId : $order->value]) => EpisodeOrderLine::OFFERED,
            $offers === [] => EpisodeOrderLine::OFFERED_UNKNOWN,
            default => EpisodeOrderLine::NOT_OFFERED,
        };
    }

    /**
     * The places of an order's episodes, with their names and dates.
     *
     * @return Result<EpisodeOrderMembers>
     */
    private function members(int $titleId, string $service, string $value): Result
    {
        $names = [];
        $stored = $this->orders->ordersOf([$titleId], $service, members: true);
        if ($stored->isFailure()) {
            return $stored;
        }
        $chosen = null;
        foreach ($stored->getValue() as $order) {
            $chosen = $order->value() === $value ? $order : $chosen;
            foreach ($order->order === EpisodeOrder::Aired ? $order->members()->members : [] as $member) {
                $names[$member['id']] = ['name' => $member['name'], 'date' => $member['date']];
            }
        }
        $own = $this->ownEpisodes($titleId, $service);
        if ($own->isFailure()) {
            return $own;
        }
        $listed = $own->getValue();
        foreach ($listed->members as $member) {
            $names[$member['id']] ??= ['name' => $member['name'], 'date' => $member['date']];
        }
        $members = $chosen === null ? $listed : $chosen->members();

        return Result::successWithObject(new EpisodeOrderMembers($members->absolute, array_map(
            static fn(array $member): array => ['name' => $names[$member['id']]['name'] ?? '', 'date' => $names[$member['id']]['date'] ?? null] + $member,
            $members->members,
        )), 'Order read.', LogLevel::Debug);
    }

    /**
     * The episodes the provider's stored list holds.
     *
     * @return Result<EpisodeOrderMembers>
     */
    private function ownEpisodes(int $titleId, string $service): Result
    {
        $titles = $this->map->titles([$titleId]);
        if ($titles->isFailure()) {
            return $titles;
        }
        $title = array_find($titles->getValue(), static fn($candidate): bool => $candidate->service === $service);
        if ($title === null) {
            return Result::successWithObject(new EpisodeOrderMembers(false, []), 'No episodes.', LogLevel::Debug);
        }
        $episodes = $this->map->episodes($titleId, $title->connectionId);

        return $episodes->isFailure()
            ? $episodes
            : Result::successWithObject(EpisodeOrderMembers::of($title->absolute ? EpisodeOrder::Absolute : EpisodeOrder::Aired, $episodes->getValue()), 'Episodes read.', LogLevel::Debug);
    }

    /**
     * The episodes the provider lists for a series in any of its orders, each with its place in the
     * first list that holds it, the provider's own list first.
     *
     * @return array<string, int>
     */
    private function offeredIds(int $titleId, string $service): array
    {
        $ids = [];
        $own = $this->ownEpisodes($titleId, $service)->log($this->resultHandler, __METHOD__);
        $stored = $this->orders->ordersOf([$titleId], $service, members: true)->log($this->resultHandler, __METHOD__);
        $lists = [
            ...($own->isSuccess() ? [$own->getValue()] : []),
            ...($stored->isSuccess() ? array_map(static fn(StoredEpisodeOrder $order): EpisodeOrderMembers => $order->members(), $stored->getValue()) : []),
        ];
        foreach ($lists as $list) {
            foreach ($list->members as $member) {
                $ids[$member['id']] ??= count($ids);
            }
        }
        unset($ids['']);

        return $ids;
    }

    /**
     * The rows, and the order's episodes any file's list offers: those no file is sure to be, and
     * those one is, with the file that holds each.
     *
     * @param list<FileEpisode> $files
     * @param array<int, EpisodeMatch> $matches
     * @return array{0: list<EpisodeCompareRow>, 1: list<array{value: string, label: string}>, 2: list<array{value: string, label: string}>}
     */
    private function compareRows(array $files, array $matches, EpisodeOrderMembers $members): array
    {
        $places = $members->places();
        $byId = [];
        foreach ($members->members as $member) {
            if ($member['id'] !== '') {
                $byId[$member['id']] ??= $member;
            }
        }
        $holders = [];
        foreach ($files as $file) {
            $match = $matches[$file->entryId] ?? null;
            foreach ($match === null || $match->state === EpisodeMatchState::Review ? [] : $match->providerIds as $id) {
                $holders[$id][] = self::numberOf($file);
            }
        }
        $free = [];
        $held = [];
        foreach ($byId as $id => $member) {
            $label = self::label($members, $member);
            if (isset($holders[$id])) {
                $held[] = ['value' => $member['id'], 'label' => $label . ' (' . ListWords::joined($holders[$id]) . ')'];
            } else {
                $free[] = ['value' => $member['id'], 'label' => $label];
            }
        }
        $onDisk = array_any($files, static fn(FileEpisode $file): bool => $file->fileName !== '');
        $rows = [];
        foreach ($files as $file) {
            if (($onDisk && $file->fileName === '') || $file->seasonNumber === null) {
                continue;
            }
            $match = $matches[$file->entryId] ?? null;
            $state = $match->state ?? EpisodeMatchState::None;
            $shown = array_values(array_filter(array_map(static fn(string $id): ?array => $byId[$id] ?? null, $match->providerIds ?? []), is_array(...)));
            $rows[] = new EpisodeCompareRow(
                $file->entryId,
                self::numberOf($file),
                $file->name !== '' ? $file->name : $file->fileName,
                $file->date ?? '',
                implode(', ', array_map(static fn(array $member): string => self::place($members, $member), $shown)),
                implode(' / ', array_map(static fn(array $member): string => $member['name'], $shown)),
                (string) ($shown[0]['date'] ?? ''),
                $state,
                $match === null ? [] : EpisodeProof::labelsOf($match->proofs),
                $file->seasonNumber < 1 ? null : EpisodeOrderScore::fit($file, $match, $members, $places),
                self::choices($match, $members, $byId),
                match (true) {
                    $state !== EpisodeMatchState::Person => 'auto',
                    $match === null || $match->providerIds === [] => 'none',
                    default => $match->providerIds[0],
                },
                $state === EpisodeMatchState::Person ? array_map(static fn(string $id): array => self::choice($id, $members, $byId), array_slice($match->providerIds ?? [], 1)) : [],
            );
        }

        return [$rows, $free, $held];
    }

    /**
     * What a file's first list holds before the order's episodes: the app's own match, none, and
     * what the file is matched to now. A person's answer gives its first episode here and each
     * further one a list of its own. An answer the order does not list stays chosen.
     *
     * @param array<string, array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null}> $byId
     * @return list<array{value: string, label: string}>
     */
    private static function choices(?EpisodeMatch $match, EpisodeOrderMembers $members, array $byId): array
    {
        $choices = [['value' => 'auto', 'label' => 'Automatic'], ['value' => 'none', 'label' => 'No Episode']];
        $person = $match?->state === EpisodeMatchState::Person;
        foreach ($person ? array_slice($match->providerIds, 0, 1) : $match->providerIds ?? [] as $id) {
            if (isset($byId[$id]) || $person) {
                $choices[] = self::choice($id, $members, $byId);
            }
        }

        return $choices;
    }

    /**
     * One episode as a list offers it, or as one the order does not list.
     *
     * @param array<string, array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null}> $byId
     * @return array{value: string, label: string}
     */
    private static function choice(string $id, EpisodeOrderMembers $members, array $byId): array
    {
        return ['value' => $id, 'label' => isset($byId[$id]) ? self::label($members, $byId[$id]) : EpisodeOrderFit::Missing->label()];
    }

    /**
     * An episode as a menu offers it: its place in the order and its name. An option holds text, where
     * no element can isolate the name, so a name that reads right to left is isolated by marks and a
     * number at its end stays there.
     *
     * @param array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null} $member
     */
    private static function label(EpisodeOrderMembers $members, array $member): string
    {
        return trim(self::place($members, $member) . ' ' . LogText::name($member['name']));
    }

    /** A file's own number, as S02E01. */
    private static function numberOf(FileEpisode $file): string
    {
        return sprintf('S%02dE%02d', $file->seasonNumber ?? 0, $file->number);
    }

    /** @param array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null} $member */
    private static function place(EpisodeOrderMembers $members, array $member): string
    {
        return $members->absolute && $member['absolute'] !== null ? '#' . $member['absolute'] : sprintf('S%02dE%02d', $member['season'], $member['number']);
    }

    /** The provider type of an id scheme, or ''. */
    private function service(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }

    /**
     * The snapshot a caller read, or a new one when it read none.
     *
     * @return Result<EpisodeOrderGroupSnapshot>
     */
    private function snapshotOr(?EpisodeOrderGroupSnapshot $snapshot): Result
    {
        return $snapshot === null ? $this->review->snapshot() : Result::successWithObject($snapshot, 'The snapshot read before.', LogLevel::Debug);
    }

    private static function providerLabel(string $service): string
    {
        return ConnectionTypes::find($service)->label ?? $service;
    }
}
