<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionTypes;
use App\Core\AppVersion;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\TitlePage;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\MediaKindEntryParsers;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\OrderFollowUpRepository;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\MediaServerService;
use App\MediaServer\Plexmatch\PlexmatchNoLineRepository;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Sync\RenamedSeriesReads;
use App\MetadataProvider\EpisodeMap\EpisodeCopy;
use App\MetadataProvider\EpisodeMap\EpisodeFiles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeName;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Tasks\User\Metadata\AbstractPlexmatchTask;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderFailureText;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderListedNow;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OrderNamedText;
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
        private readonly EpisodeMapRepository $map,
        private readonly MetadataMergeService $merge,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly OrderChangeRepository $changes,
        private readonly ProviderAvailability $availability,
        private readonly TitleArtworkUrls $artworkUrls,
        private readonly ResultHandler $resultHandler,
        private readonly WrongEpisodeReview $wrong,
        private readonly EpisodeRenameRepository $renames,
        private readonly PlexmatchReaders $plexmatchReaders,
        private readonly MetadataProviderTitleChoiceRepository $titleChoices,
        private readonly NextEpisodeWarning $nextEpisodes,
        private readonly EpisodeOrderFetch $fetch,
        private readonly MediaKindEntryParsers $names,
        private readonly MediaServerShowOrdersRegistry $showOrders,
        private readonly EpisodeOrderChain $chain,
        private readonly TaskRegistry $tasks,
        private readonly PlexmatchRepository $plexmatch,
        private readonly MediaRowEnricher $links,
        private readonly PlexmatchNoLineRepository $plexmatchNoLines,
        private readonly KeptOrderRepository $keptOrders,
        private readonly OrderFollowUpRepository $followUps,
        private readonly DateFormatterFactory $dates,
        private readonly SeriesRuns $runs,
        private readonly RenamedSeriesReads $renamedReads,
    ) {}

    /**
     * When Tabularr reads each of these series again on each media server that is still applying the
     * order Set Episode Order set, as a time of day, by title and then by the connection's row id, so
     * the card says that server is still applying the order and shows no count for it. A server that
     * showed the same files otherwise at two reads in a row is left out, so the card counts them. It
     * only changes what a card says, so a failed read is logged and the cards count as before.
     *
     * @param list<int> $titleIds
     * @return array<int, array<int, string>>
     */
    public function applyingOrders(array $titleIds): array
    {
        $next = $this->followUps->nextReads($titleIds)->log($this->resultHandler, __METHOD__);
        $zone = $this->dates->create()->timezone();
        $applying = [];
        foreach ($next->isSuccess() ? $next->getValue() : [] as $titleId => $byConnection) {
            foreach ($byConnection as $connectionId => $at) {
                $applying[$titleId][$connectionId] = EpisodeServerShows::readAgainAt($at, $zone, time());
            }
        }

        return $applying;
    }

    /**
     * When Tabularr reads each of these series again on each media server that has not listed files
     * of it that were renamed, as the card says it, by title and then by the connection's row id. A
     * run that still renames the files, or a library scan that still works, records its reads at its
     * end, so until then the card says the read follows the run.
     *
     * @param array<int, string> $folders The series' folders, by title ID.
     * @return array<int, array<int, string>>
     */
    public function renamedReads(array $folders): array
    {
        $zone = $this->dates->create()->timezone();
        $at = [];
        foreach ($this->renamedReads->nextReads(array_keys($folders)) as $titleId => $byConnection) {
            foreach ($byConnection as $connectionId => $dueAt) {
                $at[$titleId][$connectionId] = EpisodeServerShows::readAgainAt($dueAt, $zone, time());
            }
        }
        foreach ([[$this->runs->renamingSince($folders), true, 'after the run that renames them ends'], [$this->runs->scanningSince($folders), false, 'before the library scan that runs now ends, or soon after it']] as [$since, $appChange, $words]) {
            foreach ($this->renamedReads->duringRuns($since, $appChange) as $titleId => $connectionIds) {
                foreach ($connectionIds as $connectionId) {
                    $at[$titleId][$connectionId] ??= $words;
                }
            }
        }

        return $at;
    }

    /**
     * When Tabularr tries again to read each of these series on each media server that gave no answer
     * after files of it were renamed, as the card says it, with the time the last of them was renamed,
     * by title and then by the connection's row id. The time is '' once the wait has ended and no read
     * is planned. That server's last read knew the old file names, so its count says nothing until it
     * answers.
     *
     * @param list<int> $titleIds
     * @return array<int, array<int, array{at: string, renamed: int}>>
     */
    private function unansweredReads(array $titleIds): array
    {
        $zone = $this->dates->create()->timezone();

        return array_map(
            static fn(array $byConnection): array => array_map(static fn(array $silent): array => ['at' => $silent['at'] === null ? '' : EpisodeServerShows::readAgainAt($silent['at'], $zone, time()), 'renamed' => $silent['renamed']], $byConnection),
            $this->renamedReads->unanswered($titleIds),
        );
    }

    /**
     * When Tabularr tries again to read one series on one server that gave no answer after files of
     * it were renamed, '' where no read is planned, and null where the server answered, or where the
     * read made at `$readAt` is from after the last rename, whose count then holds.
     */
    public function unansweredReadAt(int $titleId, int $connectionId, int $readAt): ?string
    {
        $silent = $this->unansweredReads([$titleId])[$titleId][$connectionId] ?? null;

        return $silent === null || $readAt > $silent['renamed'] ? null : $silent['at'];
    }

    /** {@see renamedReads()} of one series on one server, '' where its count holds. */
    public function renamedReadAt(int $titleId, int $connectionId): string
    {
        $title = $this->renames->title($titleId)->log($this->resultHandler, __METHOD__);
        $folder = $title->isSuccess() ? $title->getValue()['titlePath'] ?? '' : '';

        return $folder === '' ? '' : $this->renamedReads([$titleId => $folder])[$titleId][$connectionId] ?? '';
    }

    /**
     * Each series' files whose names hold no episode number, such as `Season 01/The Lonely
     * Pride.mkv`, keyed by the series' ID, the series in the order of their names. A scan gives
     * such a file an item of its own, and Tabularr never guesses its episode from its title, so
     * No Episode Number and the series' card list it until a person renames it with its season and
     * episode. A file whose name holds a number that names no episode, such as S08E00, is left out,
     * because its name has a number.
     *
     * @return Result<array<int, list<array{id: int, path: string}>>>
     */
    public function filesWithoutEpisodeNumber(): Result
    {
        $read = $this->review->unplacedSeriesFiles();
        if ($read->isFailure()) {
            return $read;
        }
        $bySeries = [];
        foreach ($read->getValue() as $file) {
            if ($this->names->parse(MediaKind::Series, $file['path'], true)->entryNumbers === []) {
                $bySeries[$file['title']][] = ['id' => $file['id'], 'path' => $file['path']];
            }
        }

        return Result::successWithArray($bySeries, 'Files without an episode number read.', LogLevel::Debug);
    }

    /**
     * The series No Episode Number lists that a search finds, one page in the order of their names.
     * A negative limit reads them all.
     *
     * @return Result<list<int>>
     */
    private function seriesWithoutEpisodeNumber(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $files = $this->filesWithoutEpisodeNumber();

        return $files->isFailure() ? $files : $this->review->seriesAmong(array_keys($files->getValue()), $limit, $offset, $search);
    }

    /**
     * Whether Episode Matching is on, which it is while TMDB or TVDB has a usable connection,
     * because it compares the orders of each provider that is on.
     */
    public function available(): bool
    {
        return array_any(
            [$this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb)],
            fn(string $service): bool => $service !== '' && $this->availability->usableConnections($service) !== [],
        );
    }

    /**
     * What one read of the stored episode order groups adds to them, which a caller that reads
     * {@see counts()} more than once reads once and hands to each.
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
        $unnumbered = $this->filesWithoutEpisodeNumber();
        if ($unnumbered->isFailure()) {
            return $unnumbered;
        }
        $counts[EpisodeOrderGroup::NoEpisodeNumber->value] = count($unnumbered->getValue());
        if (!$whatWasSet) {
            return Result::successWithArray($counts, 'Episode order groups that can wait counted.', LogLevel::Debug);
        }
        $changed = $this->changes->count();
        if ($changed->isFailure()) {
            return $changed;
        }
        $counts[EpisodeOrderGroup::Changed->value] = $changed->getValue();
        $chosen = $this->titleChoices->chosenOrdersCount($this->providers());
        if ($chosen->isFailure()) {
            return $chosen;
        }
        $counts[EpisodeOrderGroup::Chosen->value] = $chosen->getValue();

        return Result::successWithArray($counts, 'Episode order groups counted.', LogLevel::Debug);
    }

    /**
     * The half of Media Server: No Match each series a media server shows a file of as the wrong
     * episode is in, `switch` for Wrong Order and `needs` for the other, keyed by the series' id,
     * counting the files of these kinds alone. Media Server Matching asks only what each media server
     * shows, so a series is here whatever group of Episode Matching it is in.
     *
     * @param list<ShownEpisodeKind> $kinds The kinds of wrong file that are on.
     * @return Result<array<int, string>>
     */
    public function serverGroups(array $kinds): Result
    {
        return $this->review->serverGroups(
            array_map(static fn(ShownEpisodeKind $kind): string => $kind->value, $kinds),
            $this->service(ExternalIdScheme::Tmdb),
            $this->service(ExternalIdScheme::Tvdb),
            $this->orderListServers(),
        );
    }

    /**
     * One page of a half of Media Server: No Match as cards, by title, narrowed to the series a
     * search finds by name, year, folder, or ID, or to one series, with how many series the half
     * holds after the search. A negative limit reads the half whole, and a limit of 0 only counts.
     *
     * @param list<ShownEpisodeKind> $kinds The kinds of wrong file that are on.
     * @return Result<array{rows: list<EpisodeOrderReviewRow>, total: int}>
     */
    public function serverPage(EpisodeOrderGroup $half, array $kinds, int $limit, int $offset, ?TitleSearch $search = null, ?int $titleId = null): Result
    {
        $groups = $this->serverGroups($kinds);
        if ($groups->isFailure()) {
            return $groups;
        }
        $ids = array_keys(array_filter($groups->getValue(), static fn(string $group, int $id): bool => $group === $half->value && ($titleId === null || $id === $titleId), ARRAY_FILTER_USE_BOTH));
        $total = $search === null ? Result::successWithArray($ids) : $this->review->seriesAmong($ids, -1, 0, $search);
        $listed = $total->isFailure() || $limit === 0 ? $total : $this->review->seriesAmong($ids, $limit, $offset, $search);
        if ($listed->isFailure()) {
            return $listed;
        }
        $count = count($total->getValue());
        if ($limit === 0 || $listed->getValue() === []) {
            return Result::successWithArray(['rows' => [], 'total' => $count], NameMark::fromStars('*Media Server*: No *Match* counted.'), LogLevel::Debug);
        }
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $read = $this->review->rowsOf($listed->getValue(), $tmdb, $this->service(ExternalIdScheme::Tvdb), $this->orderListServers());
        if ($read->isFailure()) {
            return $read;
        }
        $rows = $this->rowsOf($read->getValue(), $tmdb);

        return $rows->isFailure()
            ? $rows
            : Result::successWithArray(['rows' => $rows->getValue(), 'total' => $count], NameMark::fromStars('*Media Server*: No *Match* page read.'), LogLevel::Debug);
    }

    /**
     * How many series of a group a search finds by name, year, folder, or ID, which is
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
            return $this->titleChoices->chosenOrdersCount($this->providers(), $search);
        }
        if ($group === EpisodeOrderGroup::NoEpisodeNumber) {
            $series = $this->seriesWithoutEpisodeNumber(-1, 0, $search);

            return $series->isFailure() ? $series : Result::successWithInt(count($series->getValue()), '', LogLevel::Debug);
        }
        $snapshot = $this->review->snapshot();

        return $snapshot->isFailure() ? $snapshot : $this->review->searchedCount($snapshot->getValue(), $group, $search);
    }

    /**
     * One page of a group. A negative limit reads the group whole. A search keeps the series
     * the search finds by name, year, folder, or ID.
     *
     * @return Result<list<EpisodeOrderReviewRow>>
     */
    public function page(EpisodeOrderGroup $group, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        if ($group === EpisodeOrderGroup::NoEpisodeNumber) {
            $series = $this->seriesWithoutEpisodeNumber($limit, $offset, $search);
            $listed = $series->isFailure() ? $series : $this->review->rowsOf($series->getValue(), $tmdb, $this->service(ExternalIdScheme::Tvdb), $this->orderListServers());
            if ($listed->isFailure() || $listed->getValue() === []) {
                return $listed->isFailure() ? $listed : Result::successWithArray([], 'No series has a file without an episode number.', LogLevel::Debug);
            }

            return $this->rowsOf($listed->getValue(), $tmdb);
        }
        $snapshot = $this->review->snapshot();
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $listed = $this->review->page($snapshot->getValue(), $tmdb, $this->service(ExternalIdScheme::Tvdb), $this->orderListServers(), $group, $limit, $offset, $search);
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
        $found = $this->review->find($tmdb, $this->service(ExternalIdScheme::Tvdb), $this->orderListServers(), $titleId);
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
        // The files without an episode number only add to a card, so a failed read draws the cards without them.
        $unnumbered = $this->filesWithoutEpisodeNumber()->log($this->resultHandler, __METHOD__);
        $unnumbered = $unnumbered->isSuccess() ? $unnumbered->getValue() : [];
        foreach (array_chunk($listed, 500) as $chunk) {
            $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $chunk);
            $stored = $this->storedOrders($ids);
            $seasons = $this->review->seasons($ids);
            if ($stored->isFailure()) {
                return $stored;
            }
            if ($seasons->isFailure()) {
                return $seasons;
            }
            ['orders' => $byTitle, 'failures' => $failures] = $stored->getValue();
            // What the servers show, who names the files, and the next episode only add to a row, so
            // a failed read is logged and the rows are drawn without them.
            $servers = $this->wrong->seriesOnServers($ids)->log($this->resultHandler, __METHOD__);
            $nextEpisodes = $this->nextEpisodes->episodesOf($ids)->log($this->resultHandler, __METHOD__);
            [$managers, $apps, $wanted] = $this->appsOf($ids, $tmdb);
            $hints = $this->hintsOrders($chunk);
            $plexmatchOff = $this->plexmatchOff($ids);
            $keptReads = $this->keptReads($apps->isSuccess() ? $apps->getValue() : []);
            // The files named for other episodes than Sonarr's only add a warning and the Sonarr panel to a card, so a failed read draws the cards without them.
            $toRename = $this->map->namedOtherwiseFiles($ids)->log($this->resultHandler, __METHOD__);
            // The files to review keep a panel from saying Not needed, so a failed read is logged and every order is counted as one with files to review.
            $toReview = $this->review->filesToReview($ids)->log($this->resultHandler, __METHOD__);
            // The files known by their number alone only decide whether the card says that TVDB's order is randomized, so a failed read is logged and the card says it.
            $byNumber = $this->review->filesKnownByNumberAlone($ids)->log($this->resultHandler, __METHOD__);
            // The files to choose the episodes of only add the card's Choose Episodes button, so a failed read draws the cards without it.
            $toChoose = $this->map->waitingUnmanaged($ids)->log($this->resultHandler, __METHOD__);
            $applying = $this->applyingOrders($ids);
            $folders = array_combine($ids, array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $chunk));
            $renamed = $this->renamedReads($folders);
            $silent = $this->unansweredReads($ids);
            $runs = $this->runs->of($folders);
            $posters = $this->artworkUrls->posters($ids);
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
                    array_map(fn(array $server): EpisodeServerShows => EpisodeServerShows::of($server, $this->readsHints($server['service']), ConnectionTypes::find($server['service'])->label ?? '', $applying[$titleId][$server['connectionId']] ?? '', $renamed[$titleId][$server['connectionId']] ?? '', $silent[$titleId][$server['connectionId']]['at'] ?? null), $servers->isSuccess() ? $servers->getValue()[$titleId] ?? [] : []),
                    $manager === '' ? '' : ConnectionTypes::find($manager)->label ?? $manager,
                    $nextEpisodes->isSuccess() ? $nextEpisodes->getValue()[$titleId] ?? null : null,
                    array_map(static fn(array $file): string => $file['path'], $unnumbered[$titleId] ?? []),
                    $apps->isSuccess() ? $apps->getValue()[$titleId] ?? [] : [],
                    $wanted->isSuccess() ? $wanted->getValue()[$titleId] ?? [] : [],
                    $hints[$titleId] ?? '',
                    $plexmatchOff[$titleId] ?? '',
                    $keptReads[$titleId] ?? [],
                    $toRename->isSuccess() ? count($toRename->getValue()[$titleId] ?? []) : 0,
                    $toRename->isSuccess() ? count($toRename->getValue()[$titleId] ?? []) : 0,
                    $toReview->isSuccess() ? $toReview->getValue()[$titleId] ?? [] : null,
                    $byNumber->isSuccess() ? $byNumber->getValue()[$titleId] ?? [] : null,
                    $toChoose->isSuccess() ? $toChoose->getValue()[$titleId] ?? [] : [],
                    $posters[$titleId] ?? '',
                );
                $built = $rows[array_key_last($rows)] = $rows[array_key_last($rows)]->withRuns($runs[$titleId] ?? []);
                $named = $this->namedInTabularr($built);
                if ($named > 0) {
                    $rows[array_key_last($rows)] = $built->withNamedInTabularr($named);
                }
            }
        }

        return Result::successWithArray($rows, 'Episode orders read.', LogLevel::Debug);
    }

    /**
     * The Plex order whose episode numbers a `.plexmatch` Tabularr wrote gives each of these series'
     * files, by title. An emptied file gives none. It only adds a warning to a card, so a failed read
     * is logged and the cards are drawn without it.
     *
     * @param list<array<string, mixed>> $listed
     * @return array<int, string>
     */
    private function hintsOrders(array $listed): array
    {
        $records = $this->plexmatch->ofTitlesAt(array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $listed))->log($this->resultHandler, __METHOD__);
        $orders = [];
        foreach ($records->isSuccess() ? $records->getValue() : [] as $record) {
            if ($record->titleId !== null && $record->state === PlexmatchState::Written && $record->order !== '') {
                $orders[$record->titleId] = $record->order;
            }
        }

        return $orders;
    }

    /**
     * The connections of each series' media servers that hold a read of the series Set Episode
     * Order in Media Servers kept, by title. Each such cell asks for the count of the kept read as
     * the page is drawn, which takes the place of the sync's count only where the kept read is
     * newer, see {@see SetEpisodeOrderPreview::keptShows()}, so the list query stays as it is. It
     * reads only which reads are kept, one query for each server, and a failed read is logged and
     * the cells count from the sync.
     *
     * @param array<int, array{servers?: list<array{connectionId: int}>}> $apps The orders the apps use, by title, as {@see appsOf()} gives them.
     * @return array<int, list<int>>
     */
    private function keptReads(array $apps): array
    {
        $waiting = [];
        foreach ($apps as $titleId => $orders) {
            foreach ($orders['servers'] ?? [] as $server) {
                if ($server['connectionId'] > 0) {
                    $waiting[$server['connectionId']][] = $titleId;
                }
            }
        }
        $kept = [];
        foreach ($waiting as $connectionId => $titleIds) {
            $states = $this->keptOrders->states($connectionId, array_values(array_unique($titleIds)))->log($this->resultHandler, __METHOD__);
            foreach ($states->isSuccess() ? array_keys($states->getValue()) : [] as $titleId) {
                $kept[$titleId][] = $connectionId;
            }
        }

        return $kept;
    }

    /** Whether a media server of this type reads the .plexmatch files Tabularr writes. */
    public function readsHints(string $service): bool
    {
        return $this->plexmatchReaders->forType($service) !== null;
    }

    /**
     * Why the last run of Write .plexmatch Files found no line for each of these series, in the
     * words of the run's row, by title, while nothing the run planned from changed since. It only
     * turns a card's button off, so a failed read is logged and the cards are drawn with it on.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function plexmatchOff(array $ids): array
    {
        $found = $this->plexmatchNoLines->current($ids)->log($this->resultHandler, __METHOD__);

        return array_map(
            static fn(array $one): string => AbstractPlexmatchTask::noLineSkip($one['cause'], $one['order'])->reason . '.',
            $found->isSuccess() ? $found->getValue() : [],
        );
    }

    /**
     * The stored orders of these series, TMDB's and then TVDB's, each provider's best fit first, and
     * why each order that failed could not be fetched, both by title.
     *
     * @param non-empty-list<int> $ids
     * @return Result<array{orders: array<int, list<StoredEpisodeOrder>>, failures: array<int, list<OrderNamedText>>}>
     */
    private function storedOrders(array $ids): Result
    {
        $orders = [];
        $failures = [];
        foreach ([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb] as $scheme) {
            $service = $this->service($scheme);
            if ($service === '') {
                continue;
            }
            $read = $this->orders->ordersOf($ids, $service, scheme: $scheme);
            if ($read->isFailure()) {
                return $read;
            }
            $failed = $this->orders->failedOf($ids, $service);
            if ($failed->isFailure()) {
                return $failed;
            }
            foreach ($read->getValue() as $order) {
                $orders[$order->mediaTitleId][] = $order;
            }
            foreach ($failed->getValue() as $order) {
                $failures[$order->mediaTitleId][] = EpisodeOrderFailureText::sentence(self::providerLabel($service), $order);
            }
        }

        return Result::successWithArray(['orders' => $orders, 'failures' => $failures], 'Episode orders read.', LogLevel::Debug);
    }

    /**
     * Who names the files of these series, the orders the apps number or show them in, and the
     * order of TMDB and of TheTVDB Tabularr is to fetch each in now, by provider type, which a Set
     * in Tabularr changes the moment it is saved, before the episodes are fetched in it. Each only adds to a card, so a failed read is
     * logged and the card is drawn without it.
     *
     * @param non-empty-list<int> $ids
     * @return array{0: Result<array<int, list<string>>>, 1: Result<array<int, array{manager?: array{service: string, order: string, name: string, connectionId?: int, slug?: string}, servers?: list<array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo: bool, readsFrom: string, key?: string, remoteId?: string, run?: array{status: string, wish: string, error: string}}>, tabularr?: array<string, array{chosenAt: string, changedAt: string}>}>>, 2: Result<array<int, array<string, ResolvedEpisodeOrder>>>}
     */
    private function appsOf(array $ids, string $tmdb): array
    {
        $tvdb = $this->service(ExternalIdScheme::Tvdb);
        $wanted = Result::successWithArray([], 'Orders resolved.', LogLevel::Debug);
        $byTitle = [];
        foreach (array_filter([$tmdb, $tvdb], static fn(string $service): bool => $service !== '') as $service) {
            $resolved = $this->chain->resolve($service, $ids)->log($this->resultHandler, __METHOD__);
            if ($resolved->isFailure()) {
                $wanted = $resolved;
                break;
            }
            foreach ($resolved->getValue() as $titleId => $order) {
                $byTitle[$titleId][$service] = $order;
            }
        }

        return [
            $this->renames->managersOf($ids)->log($this->resultHandler, __METHOD__),
            $this->review->appOrders($ids, $tmdb, $tvdb, $this->tasks->keyFor(SetEpisodeOrderSystemTask::class), $this->orderListServers())->log($this->resultHandler, __METHOD__),
            $wanted->isFailure() ? $wanted : Result::successWithArray($byTitle, 'Orders resolved.', LogLevel::Debug),
        ];
    }

    /**
     * The lines with Closest marked, which {@see EpisodeOrderReviewRow::closestOf()} chooses
     * among the orders of both providers by what the apps use.
     *
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeOrderUser> $users
     * @return list<EpisodeOrderLine>
     */
    private static function withClosest(array $lines, array $users): array
    {
        $closest = EpisodeOrderReviewRow::closestOf($lines, $users);

        return array_map(static fn(EpisodeOrderLine $line, int $index): EpisodeOrderLine => $line->withBest($index === $closest), $lines, array_keys($lines));
    }

    /**
     * One page of the series whose episode order of TMDB or TheTVDB a person set in Tabularr, the newest first,
     * which Set in Tabularr lists. A negative limit reads them all. A search keeps the series it
     * finds by name, year, folder, or ID.
     *
     * @return Result<list<PersonOrderChoice>>
     */
    public function chosen(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        return $this->titleChoices->chosenOrdersPage($this->providers(), $limit, $offset, $search);
    }

    /**
     * The sentences that name the views of Episode Matching and the half of Media Server: No Match
     * these series are listed under now, which the toast of a finished Set Episode Order in Media
     * Servers adds, '' when none is listed. When the halves of Media Server: No Match cannot be read,
     * the sentences name only Episode Matching.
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
        $halves = $this->serverGroups($this->wrong->kinds())->log($this->resultHandler, __METHOD__);
        $byTitle = [];
        $halfOf = $halves->isSuccess() ? [] : null;
        foreach ($titleIds as $titleId) {
            $byTitle[$titleId] = EpisodeOrderGroup::tryFrom($groups->getValue()[$titleId] ?? '');
            if ($halfOf !== null) {
                $halfOf[$titleId] = EpisodeOrderGroup::tryFrom($halves->getValue()[$titleId] ?? '');
            }
        }

        return Result::successWithString(EpisodeOrderListedNow::sentence($byTitle, array_values(array_intersect($titleIds, $changed->getValue())), $halfOf), '', LogLevel::Debug);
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
        if ($group === EpisodeOrderGroup::NoEpisodeNumber) {
            return $this->seriesWithoutEpisodeNumber(-1, 0);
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
        $listed = $this->review->page($snapshot->getValue(), $this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb), $this->orderListServers(), $group, -1, 0);

        return $listed->isFailure() ? $listed : Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $listed->getValue()), '', LogLevel::Debug);
    }

    /**
     * One page of the series whose order the app set in a media server, the newest first. A
     * search keeps the series the search finds by name, year, folder, or ID.
     *
     * @return Result<list<OrderChange>>
     */
    public function changes(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        return $this->changes->page($limit, $offset, $search);
    }

    /**
     * Hides a series from the view, or shows it again. The hide is kept on the row of a person's
     * choices of TMDB, or of TVDB where TMDB is not installed, and the grouping reads either, so a
     * series matched on TVDB alone hides too and a hide saved on TMDB's row keeps working.
     *
     * @return Result<string> The notice the page shows.
     */
    public function setHidden(int $titleId, bool $hidden): Result
    {
        $service = $this->service(ExternalIdScheme::Tmdb);
        $done = $this->review->setHidden($titleId, $service !== '' ? $service : $this->service(ExternalIdScheme::Tvdb), $hidden);

        return $done->isFailure() ? $done : Result::successWithString(
            $hidden ? NameMark::fromStars('Hidden. It stays under *Hidden* until you unhide it.') : 'Unhidden. It is back in its group.',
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
        $found = $this->review->find($tmdb, $tvdb, $this->orderListServers(), $titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if (!is_array($row)) {
            return Result::successWithArray([], 'No series with files.', LogLevel::Debug);
        }
        $seasons = $this->review->seasons([$titleId]);
        $files = $this->map->files($titleId);
        if ($seasons->isFailure()) {
            return $seasons;
        }
        if ($files->isFailure()) {
            return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $counted = [];
        $storedOf = [];
        // Each provider's orders are counted through the matches of its own episodes, the best first.
        foreach ([[ExternalIdScheme::Tmdb, $tmdb], [ExternalIdScheme::Tvdb, $tvdb]] as [$scheme, $service]) {
            if ($service === '') {
                continue;
            }
            $orders = $this->orders->ordersOf([$titleId], $service, members: true, scheme: $scheme);
            $matches = $this->map->matches($titleId, $service);
            if ($orders->isFailure()) {
                return $orders;
            }
            if ($matches->isFailure()) {
                return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
            }
            $ofProvider = array_map(
                static fn(StoredEpisodeOrder $order): StoredEpisodeOrder => $order->withScore(EpisodeOrderScore::of($files->getValue(), $matches->getValue(), $order->members())),
                $orders->getValue(),
            );
            usort($ofProvider, StoredEpisodeOrder::byFit(...));
            $counted = [...$counted, ...$ofProvider];
            $storedOf[$service] = $ofProvider !== [];
        }
        $lines = [];
        // Compare Episodes says when Plex shows the series in the order compared already.
        $plexNow = $this->plexNow($row);
        foreach ($this->lines($row, $counted, $seasons->getValue()[$titleId]['listed'] ?? []) as $line) {
            $line = $line->withInPlexNow($plexNow($line));
            // An order the app stores as the series' own episodes rather than as a list of places.
            if (!($storedOf[$line->service] ?? false)) {
                $own = $this->ownEpisodes($titleId, $line->service);
                $ownMatches = $this->map->matches($titleId, $line->service);
                if ($own->isFailure() || $ownMatches->isFailure()) {
                    return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
                }
                $line = $line->withScore(EpisodeOrderScore::of($files->getValue(), $ownMatches->getValue(), $own->getValue()));
            }
            $lines[] = $line;
        }
        // Closest follows the same rule as on the series' card, over the counts of now.
        [$managers, $apps, $wanted] = $this->appsOf([$titleId], $tmdb);
        $manager = $managers->isSuccess() ? $managers->getValue()[$titleId][0] ?? '' : '';
        $managedBy = $manager === '' ? '' : ConnectionTypes::find($manager)->label ?? $manager;
        $users = $this->users($row, $lines, $apps->isSuccess() ? $apps->getValue()[$titleId] ?? [] : [], self::orderSource($row, $managedBy), $wanted->isSuccess() ? $wanted->getValue()[$titleId] ?? [] : [], $managedBy);

        return Result::successWithArray(self::withClosest($lines, $users), 'Episode orders read.', LogLevel::Debug);
    }

    /**
     * The series with files their picked order does not hold, as far as the stored orders of TMDB
     * and TVDB say.
     *
     * @param array<int, EpisodeOrderPick> $picks Keyed by title id.
     * @return Result<list<int>> Title ids.
     */
    public function lacking(array $picks): Result
    {
        $titles = [];
        foreach ([$this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb)] as $service) {
            $picked = array_filter($picks, static fn(EpisodeOrderPick $pick): bool => $service !== '' && $pick->service === $service);
            foreach (array_chunk(array_keys($picked), 500) as $chunk) {
                $orders = $this->orders->ordersOf($chunk, $service);
                if ($orders->isFailure()) {
                    return $orders;
                }
                foreach ($orders->getValue() as $order) {
                    if (($order->score->missing ?? 0) > 0 && $order->value() === EpisodeOrderPanel::valueOf($picked[$order->mediaTitleId]->order)) {
                        $titles[] = $order->mediaTitleId;
                    }
                }
            }
        }

        return Result::successWithArray($titles, 'Series without their files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether Fetch Other Orders on the series' card has something to ask for: a provider holds
     * the series' episodes and its orders were never fetched, or an order of either failed, while
     * a connection of that provider is on. Whether a provider's orders were fetched is read from
     * its title row's stamp rather than from the stored orders, because the Aired order of a
     * series whose files fit it is not stored, so a series a provider offers only that order for
     * stores none.
     *
     * @param array<string, mixed> $row
     * @param list<OrderNamedText> $failures Why orders of the series could not be fetched.
     */
    private function canFetchOrders(array $row, array $failures): bool
    {
        $tmdbOwed = RowCast::nullableString($row['episodes_fetched_at'] ?? null) !== null
            && RowCast::nullableString($row['episode_lists_fetched_at'] ?? null) === null
            && $this->fetch->availableFor(ExternalIdScheme::Tmdb);
        $tvdbOwed = RowCast::nullableInt($row['tvdb_at_number'] ?? null) !== null
            && RowCast::nullableString($row['tvdb_lists_fetched_at'] ?? null) === null
            && $this->fetch->availableFor(ExternalIdScheme::Tvdb);

        // An order that failed was not fetched either.
        return $tmdbOwed || $tvdbOwed || ($failures !== [] && $this->fetch->available());
    }

    /**
     * Fetches and scores every order TMDB and TVDB offer for a series. A provider's pass does it
     * for a series that does not fit that provider's Aired order, so a person asks for one that
     * fits.
     *
     * @return Result<list<string>> The names of the providers whose orders were fetched.
     */
    public function fetchOrders(int $titleId): Result
    {
        return $this->fetch->fetch($titleId);
    }

    /**
     * The side by side list of a series in one order: every file with its episode there.
     *
     * The list starts blank, because nothing chooses an order for the person: asked for no order,
     * or for an order the series does not have, it holds every order of the series to choose from
     * and no file, with an empty service and value. Only an order the person chose fills it.
     *
     * @return Result<array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, rows: list<EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool}>
     */
    public function compare(int $titleId, string $service, string $value): Result
    {
        $found = $this->review->find($this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb), $this->orderListServers(), $titleId);
        $lines = $this->linesFor($titleId);
        if ($found->isFailure() || $lines->isFailure()) {
            return Result::databaseFailure('The episode orders could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $row = $found->getValue();
        if (!is_array($row) || $lines->getValue() === []) {
            return Result::invalidArgumentFailure('The series holds no episode order to compare.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $line = array_find($lines->getValue(), static fn(EpisodeOrderLine $line): bool => $line->service === $service && $line->value === $value);
        $title = RowCast::string($row['title'] ?? null);
        if ($line === null) {
            return Result::successWithArray([
                'title' => $title, 'service' => '', 'provider' => '', 'value' => '', 'lines' => $lines->getValue(), 'rows' => [], 'free' => [], 'held' => [], 'answered' => false,
            ], 'No order is chosen to compare yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $members = $this->members($titleId, $line->service, $line->value);
        $files = $this->map->filesAndCopies($titleId, $this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb));
        $matches = $this->map->matches($titleId, $line->service);
        if ($members->isFailure() || $files->isFailure() || $matches->isFailure()) {
            return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        // A file to play only adds a button, so a failed read draws the list without them.
        $playable = $this->map->playable($titleId)->log($this->resultHandler, __METHOD__);
        [$rows, $free, $held] = $this->compareRows($files->getValue()->files, $matches->getValue(), $members->getValue(), $playable->isSuccess() ? $playable->getValue() : [], $files->getValue()->copies);

        return Result::successWithArray([
            'title'    => $title,
            'service'  => $line->service,
            'provider' => $line->provider,
            'value'    => $line->value,
            'lines'    => $lines->getValue(),
            'rows'     => $rows,
            'free'     => $free,
            'held'     => $held,
            'answered' => array_any($rows, static fn(EpisodeCompareRow $compared): bool => $compared->state === EpisodeMatchState::Person),
        ], 'Episodes compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether two orders of one series give the episode of each of its files the same season and episode
     * number, so files named by the numbers of the one stand at their episodes in the other too. False
     * where an order cannot be read or a file's episode is in only one of them. A file that Tabularr knows
     * no episode of in either is left out.
     */
    public function numberedAlike(int $titleId, EpisodeOrderLine $one, EpisodeOrderLine $other): bool
    {
        $numbers = [];
        foreach ([$one, $other] as $line) {
            $compared = $this->compare($titleId, $line->service, $line->value)->log($this->resultHandler, __METHOD__);
            $rows = $compared->isSuccess() ? $compared->getValue()['rows'] : [];
            $numbers[] = array_column(array_map(static fn(EpisodeCompareRow $row): array => [$row->entryId, $row->orderNumber], $rows), 1, 0);
        }

        return $numbers[0] === $numbers[1] && array_any($numbers[0], static fn(string $number): bool => $number !== '');
    }

    /**
     * What Reorder Files lists for a series no media manager manages: the order Tabularr
     * numbers the series by, each file of it with the episode Tabularr matched it to there, '' where
     * Tabularr is not sure, and the title Tabularr gives that file's episode, and every episode of the
     * order to choose from, by the provider's id, with its title. A series Tabularr numbers by no order
     * holds no file.
     *
     * @return Result<array{service: string, value: string, label: string, files: list<array{entryId: int, fileName: string, now: string, title: string}>, episodes: list<array{key: string, label: string, title: string}>}>
     */
    public function reorderChoices(int $titleId): Result
    {
        $row = $this->rowFor($titleId);
        if ($row->isFailure()) {
            return $row;
        }

        return $this->choicesIn($titleId, $row->getValue()?->numberingLine());
    }

    /**
     * {@see reorderChoices()} in the order of this line, the one Tabularr numbers the series by, or
     * none for no line.
     *
     * @return Result<array{service: string, value: string, label: string, files: list<array{entryId: int, fileName: string, now: string, title: string}>, episodes: list<array{key: string, label: string, title: string}>}>
     */
    private function choicesIn(int $titleId, ?EpisodeOrderLine $line): Result
    {
        if ($line === null) {
            return Result::successWithArray(['service' => '', 'value' => '', 'label' => '', 'files' => [], 'episodes' => []], 'Tabularr numbers the series by no order.', LogLevel::Debug);
        }
        $members = $this->members($titleId, $line->service, $line->value);
        $files = $this->map->files($titleId);
        $matches = $this->map->matches($titleId, $line->service);
        $named = $this->map->entryTitles($titleId);
        if ($members->isFailure() || $files->isFailure() || $matches->isFailure() || $named->isFailure()) {
            return Result::databaseFailure('The episodes could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $episodes = [];
        foreach ($members->getValue()->members as $member) {
            if ($member['id'] !== '') {
                $episodes[$member['id']] ??= ['key' => $member['id'], 'label' => self::label($members->getValue(), $member), 'title' => $member['name']];
            }
        }
        $listed = [];
        foreach ($files->getValue() as $file) {
            if ($file->managed || $file->fileName === '' || $file->seasonNumber === null) {
                continue;
            }
            $match = $matches->getValue()[$file->entryId] ?? null;
            $sure = $match !== null && $match->state !== EpisodeMatchState::Review && $match->state !== EpisodeMatchState::None;
            $listed[] = ['entryId' => $file->entryId, 'fileName' => $file->fileName, 'now' => $sure ? $match->providerIds[0] ?? '' : '', 'title' => $named->getValue()[$file->entryId] ?? ''];
        }

        return Result::successWithArray([
            'service' => $line->service, 'value' => $line->value, 'label' => trim($line->provider . ' ' . $line->label), 'files' => $listed, 'episodes' => array_values($episodes),
        ], 'The episodes to choose from read.', LogLevel::Debug);
    }

    /**
     * How many files of a series no media manager manages are named for other episodes than the ones
     * Tabularr has them on, which the card's notice says: a file whose name gives neither its episode's
     * title in the order Tabularr numbers the series by nor the title Tabularr gives the episode, by the
     * comparison Reorder Files makes, {@see FileNamedOtherwise::namedForAnother()}. A file whose
     * episode Tabularr is not sure of is none of them. It only adds the notice to a card, so a failed
     * read is logged and counts none.
     */
    private function namedInTabularr(EpisodeOrderReviewRow $row): int
    {
        $line = $row->numberingLine();
        if ($row->managedBy !== '' || $line === null || $row->onDisk === []) {
            return 0;
        }
        $choices = $this->choicesIn($row->titleId, $line)->log($this->resultHandler, __METHOD__);
        if ($choices->isFailure()) {
            return 0;
        }
        $titles = array_column($choices->getValue()['episodes'], 'title', 'key');

        return count(array_filter($choices->getValue()['files'], static fn(array $file): bool => $file['now'] !== '' && FileNamedOtherwise::namedForAnother($file['fileName'], (string) ($titles[$file['now']] ?? ''), $file['title'])));
    }

    /**
     * Keeps several answers for a series together with the step that needs them, such as queueing
     * the rename Reorder Files starts, so all of them stand or none does. When an answer or the step
     * fails, the series' matches on the provider are put back as they were before the first answer,
     * an entry that had no match loses the one it was given, and the series is merged again, so the
     * person who saw the failure keeps nothing of it.
     *
     * @template T
     * @param array<int, list<string>> $answers What each entry is answered to be, by entry, as {@see answer()} takes it.
     * @param callable(): Result<T> $then
     * @return Result<T>
     */
    public function answerTogether(int $titleId, string $service, array $answers, callable $then): Result
    {
        $before = $this->map->rowsOf($titleId, $service);
        if ($before->isFailure()) {
            return Result::databaseFailure($before->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $failed = null;
        foreach ($answers as $entryId => $choice) {
            $answered = $this->answer($titleId, $entryId, $service, $choice);
            if ($answered->isFailure()) {
                $failed = $answered;
                break;
            }
        }
        $done = $failed ?? $then();
        if ($done->isSuccess()) {
            return $done;
        }
        $held = array_fill_keys(array_map(static fn(array $row): int => RowCast::int($row['media_entry_id'] ?? null), $before->getValue()), true);
        $this->map->putBack($titleId, $service, $before->getValue())->log($this->resultHandler, __METHOD__);
        foreach (array_keys($answers) as $entryId) {
            if (!isset($held[$entryId])) {
                $this->map->putBack($titleId, $service, [], $entryId)->log($this->resultHandler, __METHOD__);
            }
        }
        $this->merge->mergeTitles([$titleId])->log($this->resultHandler, __METHOD__);

        return $done;
    }

    /**
     * Keeps what a person said a file holds: `auto` to match it again, `none`, or the provider's
     * episodes it holds, one or more. The episodes are kept once each, in the order the provider
     * lists them, and an episode the provider no longer lists may stay only where the file's answer
     * holds it already, after those listed. The series is merged at once, so its name and date
     * follow. A file Sonarr manages takes no answer, because it is on the episode Sonarr has it on.
     *
     * @param list<string> $choice The first value is `auto`, `none`, or an episode, and the rest are further episodes.
     * @return Result<null>
     */
    public function answer(int $titleId, int $entryId, string $service, array $choice): Result
    {
        if (!in_array($service, $this->titles->types(), true)) {
            return Result::invalidArgumentFailure('The provider matches no episodes.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $files = $this->map->files($titleId);
        if ($files->isFailure()) {
            return Result::databaseFailure($files->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if (array_any($files->getValue(), static fn(FileEpisode $file): bool => $file->entryId === $entryId && $file->managed)) {
            return Result::invalidArgumentFailure('Sonarr manages this file, so it holds the episode Sonarr has it on, and nothing was changed.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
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
     * Set Episode Order in Media Servers dialog names it, such as "the library's default, The Movie Database (Aired)",
     * or without a name where the library's order is not known yet. Plex names a library's `aired`
     * Alternate, and a show on it follows TheTVDB's aired order, so the line names both.
     *
     * @param array<string, mixed> $row
     */
    private static function libraryDefault(array $row): string
    {
        $library = RowCast::string($row['library_episode_order'] ?? null);
        if ($library === ShowOrder::LIBRARY_ALTERNATE) {
            return NameMark::fromStars('the library\'s default, Alternate, which is *TVDB Aired*');
        }
        $name = ShowOrder::libraryOrderName($library, RowCast::nullableString($row['remote_episode_orders_json'] ?? null));

        return $name === '' ? 'the library\'s default order' : 'the library\'s default, ' . $name;
    }

    /**
     * Where the order Tabularr numbers the series by came from, TMDB's or TVDB's as
     * {@see numberedByTvdb()} says, in the words the tooltip of Tabularr's icon in the Used By
     * column puts in parentheses after it, such as "from Sonarr", "from Plex", or "your choice", or
     * '' when Tabularr has not chosen one yet or does not know where it came from. Sonarr numbers
     * the files in TVDB's order of its kind, so on TVDB's order the media manager says "from", and
     * on TMDB's it says "matches". An order the provider did not offer is replaced by one the rest
     * of the chain resolves, whose source is not stored, so the episodes fetched in its place get ''.
     *
     * @param array<string, mixed> $row
     * @param string $managedBy The media manager that names the series' files, '' for none.
     */
    private static function orderSource(array $row, string $managedBy): string
    {
        $tvdb = self::numberedByTvdb($row);
        $column = static fn(string $name): mixed => $row[$tvdb ? 'tvdb_order' . substr($name, strlen('episode_order')) : $name] ?? null;
        if (EpisodeOrder::tryFrom(RowCast::string($column('episode_order'))) === null) {
            return '';
        }
        $source = EpisodeOrderSource::tryFrom(RowCast::string($column('episode_order_source')));
        // A TheTVDB row fetched before its source was stored says nothing of Sonarr, while TMDB's row of the same kind of order does, which is how the rule chose TheTVDB.
        if ($tvdb && $source !== EpisodeOrderSource::MediaManager && $source !== EpisodeOrderSource::User
            && RowCast::string($row['episode_order_source'] ?? null) === EpisodeOrderSource::MediaManager->value
            && RowCast::string($row['episode_order'] ?? null) === RowCast::string($row['tvdb_order'] ?? null)) {
            $source = EpisodeOrderSource::MediaManager;
        }
        $fellBack = RowCast::int($column('episode_order_fell_back')) === 1;
        if ($source === null || $fellBack) {
            return '';
        }
        $server = RowCast::nullableString($row['server_service'] ?? null);

        return $source->tag(
            ($tvdb && $source === EpisodeOrderSource::MediaManager) || EpisodeOrderSource::requestNamesTheOrder(RowCast::string($column('episode_order_request')), $fellBack),
            $managedBy,
            $server !== null ? ConnectionTypes::find($server)->label ?? '' : '',
        );
    }

    /**
     * The media server types that show a series in an order chosen from a list, such as Plex, whose
     * item gives a card its server line and its In Plex column. Jellyfin and Emby take each episode's
     * number from its file, so they are left out, and a card shows each of their servers in a column
     * of its own.
     *
     * @return list<string>
     */
    private function orderListServers(): array
    {
        return array_values(array_filter(
            $this->showOrders->types(),
            fn(string $type): bool => $this->showOrders->forType($type)?->numbersEpisodesByFile() === false,
        ));
    }

    /**
     * Whether Tabularr numbers the series by TVDB's stored order rather than TMDB's, which the
     * row's `numbered_by_tvdb` holds as
     * {@see \App\MetadataProvider\Support\MetadataProviderNumberingRow::byTvdbSql()} decides it.
     *
     * @param array<string, mixed> $row
     */
    private static function numberedByTvdb(array $row): bool
    {
        return RowCast::int($row['numbered_by_tvdb'] ?? null) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<StoredEpisodeOrder> $orders
     * @param array<int, int> $onDisk
     * @param array<string, array<int, int>> $listed
     * @param list<OrderNamedText> $failures
     * @param list<EpisodeServerShows> $servers What each media server shows of the series.
     * @param string $managedBy The media manager that names the series' files, '' for none.
     * @param array{episode: NextEpisode, servers: list<string>}|null $nextEpisode The next episode to warn of, or null.
     * @param list<string> $withoutEpisodeNumber The paths of the series' files whose names hold no episode number.
     * @param array{manager?: array{service: string, order: string, name: string, connectionId?: int, slug?: string}, servers?: list<array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string, remoteId?: string}>} $apps
     *        The orders the media manager and the media servers number or show the series in.
     * @param array<string, ResolvedEpisodeOrder> $wanted The order of each provider Tabularr is to fetch the series in now, by provider type.
     * @param string $hintsOrder The Plex order of the hints of the `.plexmatch` Tabularr wrote for the series, '' for none.
     * @param string $plexmatchOff Why the last run of Write .plexmatch Files found no line for the series, '' for none.
     * @param list<int> $keptReads The connections whose only read of the series is the one Set Episode Order kept.
     * @param int $namedOtherwise The series' files named for other episodes than the ones Sonarr has them under, {@see FileNamedOtherwise}.
     * @param int $toRename The series' files Rename in Sonarr covers, which are the same files.
     * @param array<string, int>|null $toReview The series' files to review by provider type, or null
     *                                         where they could not be read, which counts one for each.
     * @param array<string, int>|null $byNumber The series' files to review that only their episode number
     *                                          speaks for, by provider type, or null where they could not be
     *                                          read, which counts one for each.
     * @param list<int> $toChoose The series' files Sonarr does not manage that wait for a person, by media entry.
     */
    private function row(array $row, array $orders, array $onDisk, array $listed, array $failures, array $servers = [], string $managedBy = '', ?array $nextEpisode = null, array $withoutEpisodeNumber = [], array $apps = [], array $wanted = [], string $hintsOrder = '', string $plexmatchOff = '', array $keptReads = [], int $namedOtherwise = 0, int $toRename = 0, ?array $toReview = [], ?array $byNumber = [], array $toChoose = [], string $poster = ''): EpisodeOrderReviewRow
    {
        $group = EpisodeOrderGroup::tryFrom(RowCast::string($row['grp'] ?? null)) ?? EpisodeOrderGroup::Needs;
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $shown = array_map(
            static fn(EpisodeOrderLine $line): EpisodeOrderLine => $line->withSeriesToReview($toReview === null ? 1 : $toReview[$line->service] ?? 0),
            $this->lines($row, $orders, $listed),
        );
        ksort($onDisk);
        $order = RowCast::string($row['remote_episode_order_name'] ?? null);
        $newestFits = RowCast::nullableInt($row['newest_episode_fits'] ?? null);
        $plexNow = $this->plexNow($row);
        $shown = array_map(static fn(EpisodeOrderLine $line): EpisodeOrderLine => $line->withInPlexNow($plexNow($line)), $shown);
        $users = $this->users($row, $shown, $apps, self::orderSource($row, $managedBy), $wanted, $managedBy);
        $shown = self::withClosest($shown, $users);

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
            $poster,
            MetadataProviderTitlePage::url($tmdb, MediaKind::Series->titleKind(), RowCast::string($row['tmdb_provider_id'] ?? null)),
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
            $this->canFetchOrders($row, $failures),
            $nextEpisode['episode'] ?? null,
            $nextEpisode['servers'] ?? [],
            $withoutEpisodeNumber,
            $users,
            $hintsOrder,
            $plexmatchOff,
            $keptReads,
            $namedOtherwise,
            $toRename,
            tvdbByNumberAlone: $byNumber === null ? 1 : $byNumber[$this->service(ExternalIdScheme::Tvdb)] ?? 0,
            toChoose: $toChoose,
        );
    }

    /**
     * The apps that use an order of the series, in the order of their icons in the Used By column:
     * Tabularr on the order it numbers the series by, TMDB's or TVDB's, the media manager on
     * TheTVDB's order it numbers the files in, and each media server on the order it shows the
     * series in. A server's name gives its icon's place among the servers, so the icons line up on
     * every card. Each tooltip names the app and says why it uses the order, and an order the
     * season table has no row for is named with the words "which this table has no row for".
     *
     * @param array<string, mixed> $row
     * @param list<EpisodeOrderLine> $lines
     * @param array{manager?: array{service: string, order: string, name: string, connectionId?: int, slug?: string}, servers?: list<array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string, remoteId?: string, run?: array{status: string, wish: string, error: string}}>, tabularr?: array<string, array{chosenAt: string, changedAt: string}>} $apps
     * @param string $source Where Tabularr's order came from, in {@see EpisodeOrderSource::tag()}'s words, or ''.
     * @param array<string, ResolvedEpisodeOrder> $wanted The order of each provider the chain resolves now, by provider type, which a person's choice waits for.
     * @param string $managedBy The media manager that names the series' files, '' for none.
     * @return list<EpisodeOrderUser>
     */
    private function users(array $row, array $lines, array $apps, string $source, array $wanted = [], string $managedBy = ''): array
    {
        $users = [];
        $tabularr = $this->tabularrUser($row, $lines, $wanted, $apps['tabularr'] ?? [], $source, $managedBy);
        if ($tabularr !== null) {
            $users[] = $tabularr->withLink(TitlePage::path(RowCast::int($row['id'] ?? null), RowCast::string($row['title'] ?? null)), AppVersion::NAME);
        }
        $manager = $apps['manager'] ?? null;
        // A series manager that answers no order, such as Sonarr 4, numbers every series in TVDB's aired order, the only one it knows.
        $managed = $manager === null ? null : EpisodeOrder::fromMediaManager($manager['order'])
            ?? (trim($manager['order']) === '' ? EpisodeOrder::Aired : null);
        if ($manager !== null && $managed !== null) {
            $tvdb = array_find_key($lines, fn(EpisodeOrderLine $line): bool => $line->service === $this->service(ExternalIdScheme::Tvdb)
                && explode(':', $line->value, 2)[0] === $managed->value
                && ($managed !== EpisodeOrder::Alternate || strcasecmp(trim($line->label), trim($manager['name'])) === 0));
            $type = ConnectionTypes::find($manager['service']);
            $label = $type->label ?? $manager['service'];
            $name = $tvdb !== null ? $lines[$tvdb]->name() : self::providerLabel($this->service(ExternalIdScheme::Tvdb)) . ' ' . ($manager['name'] !== '' ? $manager['name'] : $managed->label());
            $link = $this->links->buildMediaManagerLink($manager['connectionId'] ?? null, $manager['slug'] ?? '', null);
            $user = new EpisodeOrderUser($type->logo ?? '', $label, $label . ' numbers the files of this series in ' . $name . ', the episode order the series has in ' . $label . self::rowless($tvdb) . '.', $tvdb, connectionId: $manager['connectionId'] ?? 0, typeLabel: $label, connectionName: $manager['connectionName'] ?? '');
            $users[] = $link['available'] && $link['in_use'] ? $user->withLink($link['url'], $label) : $user;
        }
        $servers = $apps['servers'] ?? [];
        usort($servers, static fn(array $a, array $b): int => [strtolower($a['name']), $a['connectionId']] <=> [strtolower($b['name']), $b['connectionId']]);
        foreach ($servers as $server) {
            $type = ConnectionTypes::find($server['service']);
            $name = $server['name'] !== '' ? $server['name'] : $type->label ?? $server['service'];
            $orders = $this->showOrders->forType($server['service']);
            if ($orders !== null && !$orders->numbersEpisodesByFile()) {
                $users[] = $this->serverLink($this->asPlex($this->plexUser($server, $name, $type->logo ?? '', $lines), $server, $lines), $server, $name);
                continue;
            }
            [$rows, $wishes, $read] = $this->displayLists($server, $lines);
            $user = self::displayMove($server, $name, $type->logo ?? '', $lines, $wishes) ?? self::displayOrderUser($server, $name, $type->logo ?? '', $lines, $wishes);
            $users[] = $this->serverLink($user->asServer(EpisodeOrderUser::DISPLAY_ORDER, $server['connectionId'], $type->label ?? $server['service'], $rows, $read, wishes: $wishes, connectionKey: $server['key'] ?? ''), $server, $name);
        }

        return $users;
    }

    /**
     * A media server's icon with the address of the server's page of the series, which the Used By
     * column links it to, as Media Server Matching's Open in does, or the icon as it is where the
     * server has no web address, is off, or holds no id of the series.
     *
     * @param array{connectionId: int, service: string, remoteId?: string} $server
     */
    private function serverLink(EpisodeOrderUser $user, array $server, string $name): EpisodeOrderUser
    {
        $service = MediaServerService::tryFrom($server['service']);
        $link = $service === null ? null : $this->links->buildMediaServerLink($service, $server['connectionId'], $server['remoteId'] ?? '');

        return $link !== null && $link['available'] && $link['in_use'] ? $user->withLink($link['url'], $name) : $user;
    }

    /**
     * Tabularr's icon: on the order it numbers the series by, TMDB's or TVDB's as
     * {@see numberedByTvdb()} says, or while Tabularr fetches the episodes a person's Set in
     * Tabularr or its Undo asked for, on the order it numbers the series by once the fetch has
     * finished. A Set in Tabularr and its Undo change the order the chain resolves the moment they
     * are saved, and each fetch they queue writes the order it fetched as the stored request, so a
     * provider whose stored request does not name the order the chain resolves yet waits for its
     * fetch, and the icon is a spinner on the row of the order the person chose, or after an Undo
     * to the default, of the order Tabularr chooses itself, which {@see tvdbOnceFetched()} says.
     * A TheTVDB order a person chose also waits while TMDB's rows still hold the TMDB order the
     * person chose before, because Tabularr numbers the series by TMDB's order until TMDB is
     * fetched again. A fetch that failed
     * since the person set the order clears the stored request and says why, and the icon is the
     * failure's mark. An order no person set or took back waits for no fetch here, because nothing
     * queued one, so its icon stays on the order the episodes are stored in.
     *
     * @param array<string, mixed> $row
     * @param list<EpisodeOrderLine> $lines
     * @param array<string, ResolvedEpisodeOrder> $wanted The order of each provider the chain resolves now, by provider type.
     * @param array<string, array{chosenAt: string, changedAt: string}> $times When a person last set each provider's order and when its rows last changed, by provider type.
     * @param string $source Where the stored order came from, in {@see EpisodeOrderSource::tag()}'s words, or ''.
     */
    private function tabularrUser(array $row, array $lines, array $wanted, array $times, string $source, string $managedBy): ?EpisodeOrderUser
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $tvdb = $this->service(ExternalIdScheme::Tvdb);
        $chosen = array_find_key($wanted, static fn(ResolvedEpisodeOrder $order): bool => $order->source === EpisodeOrderSource::User);
        $pending = array_values(array_filter([$tmdb, $tvdb], fn(string $service): bool => $this->pending($row, $service, $wanted[$service] ?? null)));
        // The provider Tabularr numbers the series by once every fetch the person queued has finished.
        $target = $chosen ?? (self::tvdbOnceFetched($lines, $wanted, $tmdb, $tvdb) ? $tvdb : $tmdb);
        // A person's order waits for its own fetch, and a TheTVDB one also while TMDB's rows still number the series.
        $waiting = $chosen !== null ? in_array($chosen, $pending, true) || ($chosen === $tvdb) !== self::numberedByTvdb($row) : $pending !== [];
        if ($waiting) {
            $waits = $this->waitsFor($row, $lines, $target, $wanted[$target] ?? null, $times[$target] ?? null, $managedBy);
            if ($waits !== null) {
                return $waits;
            }
        }
        $service = self::numberedByTvdb($row) ? $this->service(ExternalIdScheme::Tvdb) : $tmdb;
        $column = $service === $tmdb ? 'episode_order' : 'tvdb_order';
        $used = array_find_key($lines, static fn(EpisodeOrderLine $line): bool => $line->inUse && $line->service === $service);
        $kind = EpisodeOrder::tryFrom(RowCast::string($row[$column] ?? null));
        if ($used === null && $kind === null) {
            return null;
        }
        $name = $used !== null ? $lines[$used]->name() : self::providerLabel($service) . ' ' . (RowCast::string($row[$column . '_name'] ?? null) ?: $kind?->label());

        return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by ' . $name . ($source !== '' ? ' (' . $source . ')' : '') . self::rowless($used) . '.', $used);
    }

    /**
     * Whether the episodes of one provider wait to be fetched in the order a person set or took
     * back: the order the chain resolves is a person's, or the provider's row was fetched in one,
     * and the row is not stored in the order the chain resolves now.
     *
     * @param array<string, mixed> $row
     */
    private function pending(array $row, string $service, ?ResolvedEpisodeOrder $wanted): bool
    {
        $column = $service === $this->service(ExternalIdScheme::Tmdb) ? 'episode_order' : 'tvdb_order';
        $personal = $wanted?->source === EpisodeOrderSource::User || RowCast::string($row[$column . '_source'] ?? null) === EpisodeOrderSource::User->value;

        return $wanted !== null && $personal && RowCast::nullableString($row[$column . '_request'] ?? null) !== $wanted->requestKey();
    }

    /**
     * Whether Tabularr numbers the series by TheTVDB's order once each provider's episodes are
     * stored in the order the chain resolves now, by the rule {@see MetadataProviderNumberingRow}
     * holds over the stored sources, here over the sources the chain resolves: TheTVDB holds the
     * series' episodes, and TMDB holds none, or a person chose TheTVDB's order and not TMDB's, or
     * Sonarr's order decides, on TheTVDB or on TMDB in the same kind, and neither a person nor a
     * media server chose TMDB's.
     *
     * @param list<EpisodeOrderLine> $lines
     * @param array<string, ResolvedEpisodeOrder> $wanted
     */
    private static function tvdbOnceFetched(array $lines, array $wanted, string $tmdb, string $tvdb): bool
    {
        $onTvdb = $wanted[$tvdb] ?? null;
        $onTmdb = $wanted[$tmdb] ?? null;
        if ($onTvdb === null || !array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->service === $tvdb)) {
            return false;
        }
        if ($onTmdb === null || !array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->service === $tmdb)) {
            return true;
        }
        $manager = EpisodeOrderSource::MediaManager;

        return ($onTvdb->source === EpisodeOrderSource::User && $onTmdb->source !== EpisodeOrderSource::User)
            || (($onTvdb->source === $manager || ($onTmdb->source === $manager && $onTvdb->order === $onTmdb->order))
                && !in_array($onTmdb->source, [EpisodeOrderSource::User, EpisodeOrderSource::MediaServer], true));
    }

    /**
     * Tabularr's icon while it waits for a fetch a person queued, on the order of the provider it
     * numbers the series by once that fetch has finished, as {@see tabularrUser()} says, or null
     * where the chain resolves no order of that provider.
     *
     * @param array<string, mixed> $row
     * @param list<EpisodeOrderLine> $lines
     * @param array{chosenAt: string, changedAt: string}|null $times When a person last set the provider's order and when its rows last changed.
     */
    private function waitsFor(array $row, array $lines, string $service, ?ResolvedEpisodeOrder $wanted, ?array $times, string $managedBy): ?EpisodeOrderUser
    {
        if ($wanted === null) {
            return null;
        }
        $column = $service === $this->service(ExternalIdScheme::Tmdb) ? 'episode_order' : 'tvdb_order';
        $stored = RowCast::nullableString($row[$column . '_request'] ?? null);
        $line = self::lineOf($lines, $service, $wanted);
        $name = $line !== null ? $lines[$line]->name() : self::providerLabel($service) . ' ' . ($wanted->name !== '' ? $wanted->name : $wanted->order->label());
        $failure = RowCast::string($row['fetch_failure'] ?? null);
        if ($stored === null && $failure !== '' && ($times['chosenAt'] ?? '') <= ($times['changedAt'] ?? '')) {
            return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr could not fetch the episodes of this series in ' . $name . self::rowless($line) . ': ' . rtrim($failure, '.') . '.', $line, EpisodeOrderUser::FAILED);
        }
        $server = RowCast::nullableString($row['server_service'] ?? null);
        $wantedSource = $wanted->source->tag(
            EpisodeOrderSource::requestNamesTheOrder($wanted->requestKey(), false),
            $managedBy,
            $server !== null ? ConnectionTypes::find($server)->label ?? '' : '',
        );

        return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr fetches the episodes of this series in ' . $name . ' (' . $wantedSource . ')' . self::rowless($line) . ', and numbers the series by that order once the fetch has finished.', $line, EpisodeOrderUser::WAITING);
    }

    /**
     * The row of a provider's order the chain resolved: the episode group it names by its id, the
     * alternate order of its name, or the first order of its kind.
     *
     * @param list<EpisodeOrderLine> $lines
     */
    private static function lineOf(array $lines, string $service, ResolvedEpisodeOrder $order): ?int
    {
        return array_find_key($lines, static function (EpisodeOrderLine $line) use ($service, $order): bool {
            [$kind, $groupId] = [...explode(':', $line->value, 2), ''];

            return $line->service === $service && match (true) {
                $order->providerOrderId !== '' => $groupId === $order->providerOrderId,
                $order->order === EpisodeOrder::Alternate => $kind === $order->order->value && strcasecmp(trim($line->label), trim($order->name)) === 0,
                default => $kind === $order->order->value && $groupId === '',
            };
        });
    }

    /** The words that end a tooltip of an order the season table has no row for. */
    private static function rowless(?int $line): string
    {
        return $line === null ? ', which this table has no row for' : '';
    }

    /**
     * A server whose show orders Tabularr reads and sets, which Plex is: it shows the series in the
     * order the show is set to or else in its library's, each named by the id Plex gives a
     * provider's order. A library whose order Tabularr
     * has not read yet leaves the order unknown, which the line under the table says.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string} $server
     * @param list<EpisodeOrderLine> $lines
     */
    private function plexUser(array $server, string $name, string $logo, array $lines): EpisodeOrderUser
    {
        $library = ShowOrder::LIBRARY_ORDERS[$server['library']] ?? $server['library'];
        $shown = $server['own'] !== '' ? $server['own'] : $library;
        $index = $shown === '' ? null : $this->plexLineOf($lines, $shown);
        $order = match (true) {
            $index !== null         => $lines[$index]->name(),
            $server['own'] !== ''   => $server['ownName'] !== '' ? $server['ownName'] : $server['own'],
            default                 => ShowOrder::libraryOrderName($server['library'], $server['list']) ?: $library,
        };
        $moved = $this->plexMove($server, $name, $logo, $lines, $shown, $index, $order !== '' ? $order : 'its library\'s default order');
        if ($moved !== null) {
            return $moved;
        }
        if ($shown === '') {
            return new EpisodeOrderUser($logo, $name, $name . ' shows this series in its library\'s default order, which Tabularr has not read yet.', null, orderUnread: true);
        }
        $why = $server['own'] !== '' ? ', the order the series is set to' : ', its library\'s default, because the series sets no order of its own';

        return new EpisodeOrderUser($logo, $name, $name . ' shows this series in ' . $order . $why . self::rowless($index) . '.', $index);
    }

    /**
     * A Plex server's icon with what an Episode Matching card's panels read of the server: the rows
     * of the orders it lists for the series, null for one the table has no row for, whether it has
     * listed them yet, and whether its library reads NFO files.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string} $server
     * @param list<EpisodeOrderLine> $lines
     */
    private function asPlex(EpisodeOrderUser $user, array $server, array $lines): EpisodeOrderUser
    {
        $listed = Json::decodeArrayOrEmpty($server['list']);
        $rows = [];
        foreach ($listed as $one) {
            $id = is_array($one) && is_string($one['id'] ?? null) ? $one['id'] : '';
            if ($id !== '') {
                $rows[] = $this->plexLineOf($lines, $id);
            }
        }

        return $user->asServer(EpisodeOrderUser::SHOW_ORDER, $server['connectionId'], ConnectionTypes::find($server['service'])->label ?? $server['service'], $rows, $listed !== [], $server['readsNfo'] ?? false, connectionKey: $server['key'] ?? '');
    }

    /**
     * The icon of a Plex server that Set Episode Order in Media Servers is moving to another order: a spinner
     * on the order it is being set to while the run waits in the queue or runs, and the failure's
     * mark there when the run failed and Plex does not show that order. A run that asks for the
     * library's order, the TMDB order with the most files at their own number, TheTVDB's, or the order from before names no order Tabularr
     * knows before it reads Plex, so its spinner stands on the order Plex shows now. Null when no
     * run moves the server.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string, remoteId?: string, run?: array{status: string, wish: string, error: string}} $server
     * @param list<EpisodeOrderLine> $lines
     * @param string $shown The id of the order Plex shows now, '' where it is not known.
     * @param int|null $index The row of that order.
     * @param string $order That order's name.
     */
    private function plexMove(array $server, string $name, string $logo, array $lines, string $shown, ?int $index, string $order): ?EpisodeOrderUser
    {
        $run = $server['run'] ?? null;
        $wish = $run === null ? null : OrderWish::of($run['wish']);
        if ($run === null || $wish === null) {
            return null;
        }
        $target = match ($wish->kind) {
            OrderWishKind::Order   => $wish->orderId,
            OrderWishKind::Library => ShowOrder::LIBRARY_ORDERS[$server['library']] ?? $server['library'],
            default                => '',
        };
        $line = $target === '' ? $index : $this->plexLineOf($lines, $target);
        $to = match (true) {
            $target === ''  => 'another order',
            $line !== null  => $lines[$line]->name(),
            default         => ShowOrder::libraryOrderName($target, $server['list']) ?: $target,
        };
        if (JobLifecycle::isUnfinishedStatus($run['status'])) {
            return new EpisodeOrderUser($logo, $name, $name . ' is being set to show this series in ' . $to . self::rowless($line) . ', and shows it in ' . $order . ' until the change has finished.', $line, EpisodeOrderUser::WAITING);
        }
        if ($run['status'] === JobLifecycle::Failed->value && $target !== '' && $target !== $shown) {
            $error = $run['error'] !== '' ? ': ' . rtrim($run['error'], '.') : '';

            return new EpisodeOrderUser($logo, $name, $name . ' could not be set to show this series in ' . $to . self::rowless($line) . ', so it still shows it in ' . $order . $error . '.', $line, EpisodeOrderUser::FAILED);
        }

        return null;
    }

    /**
     * The row of the order Plex names by this id, which a provider's order has as its Plex id.
     *
     * @param list<EpisodeOrderLine> $lines
     */
    private function plexLineOf(array $lines, string $orderId): ?int
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);

        return array_find_key($lines, static function (EpisodeOrderLine $line) use ($orderId, $tmdb): bool {
            [$kind, $groupId] = [...explode(':', $line->value, 2), ''];
            $order = EpisodeOrder::tryFrom($kind);

            return $order !== null && ServerShow::orderIdOf($line->service === $tmdb ? ExternalIdScheme::Tmdb : ExternalIdScheme::Tvdb, $order, $groupId) === $orderId;
        });
    }

    /**
     * The rows of the season table a Jellyfin or Emby server can be set to, each with the order Set
     * Episode Order opens with for it, and whether the server listed its orders yet, which a sync
     * stores. A row's order is one the server lists when the server's order names it: TMDB's aired
     * order and each of TheTVDB's season types by the keys {@see ShowOrder::listJson()} writes. A
     * server that reads the series' episodes from one provider shows only that provider's orders, so
     * the other provider's rows are left out. An entry with a `tmdbGroup`, Jellyfin's DVD and
     * Absolute, shows TMDB's group of that kind, so a TMDB DVD or Absolute group is one while TMDB
     * has no other group of its kind for the series. Which group Jellyfin takes among several is not
     * known, and TMDB's other types are stored as Alternate, so no other group is one.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string} $server
     * @param list<EpisodeOrderLine> $lines
     * @return array{list<int>, array<int, string>, bool}
     */
    private function displayLists(array $server, array $lines): array
    {
        $listed = Json::decodeArrayOrEmpty($server['list']);
        $from = $server['readsFrom'] ?? '';
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $rows = [];
        $wishes = [];
        foreach ($lines as $index => $line) {
            if ($from !== '' && $from !== $line->provider) {
                continue;
            }
            [$kind, $group] = [...explode(':', $line->value, 2), ''];
            $scheme = $line->service === $tmdb ? 'tmdb' : 'tvdb';
            [$field, $key] = match (true) {
                $scheme === 'tmdb' && $group === '' => [$scheme, $kind === EpisodeOrder::Aired->value ? EpisodeOrder::Aired->value : ''],
                $scheme === 'tmdb'                  => ['tmdbGroup', self::onlyGroupOfItsKind($lines, $tmdb, $kind) ? $kind : ''],
                default                             => [$scheme, $group !== '' ? $group : $kind],
            };
            $order = $key === '' ? null : array_find($listed, static fn(mixed $one): bool => is_array($one) && ($one[$field] ?? null) === $key && is_string($one['id'] ?? null));
            if (is_array($order)) {
                $rows[] = $index;
                $wishes[$index] = OrderWish::forOrder(RowCast::string($order['id'] ?? null))->toString();
            }
        }

        return [$rows, $wishes, $listed !== []];
    }

    /**
     * Whether TMDB has one group of this kind for the series, DVD or Absolute, the kinds an entry's
     * `tmdbGroup` names.
     *
     * @param list<EpisodeOrderLine> $lines
     */
    private static function onlyGroupOfItsKind(array $lines, string $tmdb, string $kind): bool
    {
        return in_array($kind, [EpisodeOrder::Dvd->value, EpisodeOrder::Absolute->value], true)
            && count(array_filter($lines, static fn(EpisodeOrderLine $line): bool => $line->service === $tmdb && str_starts_with($line->value, $kind . ':') && $line->value !== $kind . ':')) === 1;
    }

    /**
     * The icon of a Jellyfin or Emby server that Set Episode Order is moving to another order: a
     * spinner on the row of the order it is being set to while the run waits or runs, and the
     * failure's mark there when the run failed. A run that asks for an order no row of the server
     * stands for, such as the order from before, has no row, so the icon stays where it is. Null
     * when no run moves the server.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string, remoteId?: string, run?: array{status: string, wish: string, error: string}} $server
     * @param list<EpisodeOrderLine> $lines
     * @param array<int, string> $wishes The order the server's panel opens Set Episode Order with, by the line of the card's order.
     */
    private static function displayMove(array $server, string $name, string $logo, array $lines, array $wishes): ?EpisodeOrderUser
    {
        $run = $server['run'] ?? null;
        $line = $run === null ? false : array_search($run['wish'], $wishes, true);
        if ($run === null || !is_int($line)) {
            return null;
        }
        $to = $lines[$line]->name();
        if (JobLifecycle::isUnfinishedStatus($run['status'])) {
            return new EpisodeOrderUser($logo, $name, $name . ' is being set to show this series in ' . $to . ', and shows it in its order of now until the change has finished.', $line, EpisodeOrderUser::WAITING);
        }
        if ($run['status'] === JobLifecycle::Failed->value && $server['own'] !== (OrderWish::of($run['wish'])->orderId ?? '')) {
            $error = $run['error'] !== '' ? ': ' . rtrim($run['error'], '.') : '';

            return new EpisodeOrderUser($logo, $name, $name . ' could not be set to show this series in ' . $to . $error . '.', $line, EpisodeOrderUser::FAILED);
        }

        return null;
    }

    /**
     * A Jellyfin or Emby server, which shows the series in the display order the series sets, or in
     * the aired order when it sets none. A display order that a row's Set Episode Order would set,
     * such as Jellyfin's DVD on TMDB's one DVD group, puts its icon on that row, so the icon stands
     * where the Set was offered. Any other display order names only a kind of order, so its icon
     * stands on the row of that kind from the provider the server reads the series' episodes from,
     * which the IDs on its episodes say, or on the first row of that kind, TMDB's before TheTVDB's,
     * when they say neither. An alternate display order, such as Story Arc, has no row.
     *
     * @param array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo?: bool, readsFrom?: string, key?: string} $server
     * @param list<EpisodeOrderLine> $lines
     * @param array<int, string> $wishes The order the server's panel opens Set Episode Order with, by the line of the card's order.
     */
    private static function displayOrderUser(array $server, string $name, string $logo, array $lines, array $wishes): EpisodeOrderUser
    {
        $set = EpisodeOrder::tryFrom($server['kind']);
        $kind = $set ?? EpisodeOrder::Aired;
        $from = $server['readsFrom'] ?? '';
        $kinds = array_filter($lines, static fn(EpisodeOrderLine $line): bool => $line->value === $kind->value . ':');
        $wished = $set === null || $server['own'] === '' ? false : array_search(OrderWish::forOrder($server['own'])->toString(), $wishes, true);
        $index = match (true) {
            is_int($wished)                   => $wished,
            $kind === EpisodeOrder::Alternate => null,
            default                           => array_find_key($kinds, static fn(EpisodeOrderLine $line): bool => $from === '' || $line->provider === $from),
        };
        $order = $set === null ? 'the aired order' : 'its ' . ($server['ownName'] !== '' ? $server['ownName'] : $kind->label()) . ' order';
        $why = $set === null ? ', its default, because the series sets no display order of its own' : ', the display order the series sets';
        $reads = $from === '' ? '' : ', and ' . $name . ' reads its episodes from ' . $from;

        return new EpisodeOrderUser($logo, $name, $name . ' shows this series in ' . $order . $why . $reads . self::rowless($index) . '.', $index, readsFrom: $from);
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
     * The orders of a series: TMDB's, the best first, then TVDB's, the best first. The order a
     * provider's title row holds is a line with the row's own counts, first among that provider's
     * lines, where no stored order is it, as for a provider with no stored order, and for the Aired
     * order of a series whose files fit it, which is not stored a second time because its episodes
     * are stored already. Each line marks as in use the order the provider's title row holds, and
     * none is Closest yet, which {@see withClosest()} marks.
     *
     * @param array<string, mixed> $row
     * @param list<StoredEpisodeOrder> $orders TMDB's and TVDB's, each provider's best fit first.
     * @param array<string, array<int, int>> $listed The episodes each provider's stored list holds by season.
     * @return list<EpisodeOrderLine>
     */
    private function lines(array $row, array $orders, array $listed): array
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $tvdb = $this->service(ExternalIdScheme::Tvdb);
        $offered = $this->offers($row);
        $listedIds = self::listedIds($row);
        $inUse = [RowCast::string($row['episode_order'] ?? null), RowCast::string($row['episode_order_name'] ?? null)];
        $request = RowCast::string($row['episode_order_request'] ?? null);
        $inUseId = str_starts_with($request, 'id:') && RowCast::int($row['episode_order_fell_back'] ?? null) === 0 ? substr($request, 3) : '';
        $lines = [];
        foreach ($orders as $order) {
            if ($order->service !== $tmdb) {
                continue;
            }
            $used = $inUseId !== ''
                ? $order->orderId === $inUseId
                : $order->order->value === $inUse[0] && ($inUse[1] === '' || strcasecmp($order->label(), $inUse[1]) === 0)
                    && !array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->inUse);
            $lines[] = new EpisodeOrderLine($tmdb, self::providerLabel($tmdb), $order->label(), $order->value(), $order->seasons, $order->score, $used, $this->offeredText($offered, $order->order, $order->orderId));
        }
        $order = EpisodeOrder::tryFrom($inUse[0]) ?? EpisodeOrder::Aired;
        if (!self::holdsRowOrder($lines, $order) && RowCast::nullableInt($row['episodes_at_number'] ?? null) !== null) {
            array_unshift($lines, new EpisodeOrderLine($tmdb, self::providerLabel($tmdb), $inUse[1] !== '' ? $inUse[1] : $order->label(), $order->value . ':', $listed[$tmdb] ?? [], self::storedScore($row, 'episodes_'), true, $this->offeredText($offered, $order, '')));
        }
        $tvdbOrder = EpisodeOrder::tryFrom(RowCast::string($row['tvdb_order'] ?? null)) ?? EpisodeOrder::Aired;
        $tvdbName = RowCast::string($row['tvdb_order_name'] ?? null);
        $tvdbLines = [];
        foreach ($orders as $order) {
            if ($tvdb === '' || $order->service !== $tvdb) {
                continue;
            }
            $used = $order->order === $tvdbOrder && ($tvdbName === '' || strcasecmp($order->label(), $tvdbName) === 0)
                && !array_any($tvdbLines, static fn(EpisodeOrderLine $line): bool => $line->inUse);
            $tvdbLines[] = new EpisodeOrderLine($tvdb, self::providerLabel($tvdb), $order->label(), $order->value(), $order->seasons, $order->score, $used, self::tvdbOfferedText($listedIds, $order->order));
        }
        if (!self::holdsRowOrder($tvdbLines, $tvdbOrder) && RowCast::nullableInt($row['tvdb_at_number'] ?? null) !== null) {
            array_unshift($tvdbLines, new EpisodeOrderLine($tvdb, self::providerLabel($tvdb), $tvdbName !== '' ? $tvdbName : $tvdbOrder->label(), $tvdbOrder->value . ':', $listed[$tvdb] ?? [], self::storedScore($row, 'tvdb_'), true, self::tvdbOfferedText($listedIds, $tvdbOrder)));
        }

        return [...$lines, ...$tvdbLines];
    }

    /**
     * Whether a provider's stored lines hold the order its title row holds: one marked in use, or
     * one of that order with no group.
     *
     * @param list<EpisodeOrderLine> $lines
     */
    private static function holdsRowOrder(array $lines, EpisodeOrder $order): bool
    {
        return array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->inUse || $line->value === $order->value . ':');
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
            specials: RowCast::int($row[$prefix . 'at_special'] ?? null),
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

    /**
     * The ids of every order the series' media server lists, TVDB's included, or null when none
     * lists any.
     *
     * @param array<string, mixed> $row
     * @return array<string, true>|null
     */
    private static function listedIds(array $row): ?array
    {
        $json = RowCast::nullableString($row['remote_episode_orders_json'] ?? null);
        if ($json === null) {
            return null;
        }
        $ids = [];
        foreach (Json::decodeArrayOrEmpty($json) as $order) {
            if (is_array($order) && is_string($order['id'] ?? null) && $order['id'] !== '') {
                $ids[$order['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * Whether Plex lists one of TVDB's orders for the series, which decides alone whether Tabularr can
     * set it there: Offered where the list names Plex's id of it, Not offered where the list names
     * others, and '' where Tabularr holds no list. A show Plex has not refreshed names TVDB's aired
     * order by its library's id, `aired`.
     *
     * @param array<string, true>|null $ids
     */
    private static function tvdbOfferedText(?array $ids, EpisodeOrder $order): string
    {
        $id = ServerShow::orderIdOf(ExternalIdScheme::Tvdb, $order);
        $aliases = array_keys(ShowOrder::LIBRARY_ORDERS, $id, true);

        return match (true) {
            $ids === null || $ids === [] || $id === ''                                   => '',
            isset($ids[$id]) || array_any($aliases, static fn(string $alias): bool => isset($ids[$alias])) => EpisodeOrderLine::OFFERED,
            default                                                                       => EpisodeOrderLine::NOT_OFFERED,
        };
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
     * A file named for another episode than the one Sonarr has it under, which no person decided yet,
     * offers first the two episodes it can be, the one its name gives and Sonarr's, and its file to play.
     *
     * Each further copy of an episode's file has a row of its own right under the episode's row, with
     * its own file name and the episode's match, because the match is the episode's and not one file's.
     * A copy named for another episode is under Named Otherwise until a person answers for the episode.
     *
     * @param list<FileEpisode> $files
     * @param array<int, EpisodeMatch> $matches
     * @param array<int, array{fileId: int, extension: string, fileName: string}> $playable The file of each entry to play.
     * @param array<int, list<EpisodeCopy>> $copies The copies of each entry's files, {@see EpisodeFiles::$copies}.
     * @return array{0: list<EpisodeCompareRow>, 1: list<array{value: string, label: string}>, 2: list<array{value: string, label: string}>}
     */
    private function compareRows(array $files, array $matches, EpisodeOrderMembers $members, array $playable = [], array $copies = []): array
    {
        $places = $members->places();
        $byId = [];
        $byName = [];
        foreach ($members->members as $member) {
            if ($member['id'] !== '') {
                $byId[$member['id']] ??= $member;
                $name = EpisodeName::read($member['name']);
                if (!$name->generic && $name->key !== '') {
                    $byName[$name->key] ??= $member['id'];
                }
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
            // Sonarr's name and date are of the episode at the file's number where the file's own name names another, so the file goes by the title its name holds, as a file Sonarr has no record of does.
            $sonarrDiffers = $match !== null && EpisodeProof::SonarrDiffers->in($match->proofs);
            $titleInName = EpisodeMatchRun::titleText($file->fileName);
            $named = $sonarrDiffers && $state === EpisodeMatchState::Review;
            $sonarrs = EpisodeName::read($file->name);
            // A file Sonarr manages is on the episode Sonarr has it on, so a file name that gives another title is out of date.
            $outOfDate = $file->managed && $titleInName !== '' && EpisodeTitleAgreement::differs($titleInName, [$file->name]);
            $sonarrId = $named && !$sonarrs->generic ? $byName[$sonarrs->key] ?? null : null;
            $rows[] = new EpisodeCompareRow(
                $file->entryId,
                self::numberOf($file),
                match (true) {
                    ($sonarrDiffers || $file->name === '') && $titleInName !== '' => $titleInName,
                    $file->name !== '' && !$sonarrDiffers                         => $file->name,
                    default                                                       => $file->fileName,
                },
                $sonarrDiffers ? '' : $file->date ?? '',
                implode(', ', array_map(static fn(array $member): string => self::place($members, $member), $shown)),
                implode(' / ', array_map(static fn(array $member): string => $member['name'], $shown)),
                (string) ($shown[0]['date'] ?? ''),
                $state,
                $match === null ? [] : EpisodeProof::labelsOf($match->proofs),
                $file->seasonNumber < 1 ? null : EpisodeOrderScore::fit($file, $match, $members, $places),
                $named ? self::namedChoices($match, $members, $byId, $sonarrId) : self::choices($match, $members, $byId),
                match (true) {
                    $state !== EpisodeMatchState::Person => 'auto',
                    $match === null || $match->providerIds === [] => 'none',
                    default => $match->providerIds[0],
                },
                $state === EpisodeMatchState::Person ? array_map(static fn(string $id): array => self::choice($id, $members, $byId), array_slice($match->providerIds ?? [], 1)) : [],
                $named,
                $named ? $playable[$file->entryId] ?? null : null,
                $file->managed,
                $named || $outOfDate,
            );
            $episode = $rows[array_key_last($rows)];
            // A copy of an episode a person answered leaves Named Otherwise, as an answered file does.
            foreach ($copies[$file->entryId] ?? [] as $copy) {
                $rows[] = $episode->asCopy($copy->fileName, $copy->namesOther && $state !== EpisodeMatchState::Person);
            }
        }

        return [$rows, $free, $held];
    }

    /**
     * What the first list of a file named for another episode than Sonarr's offers: Automatic, No
     * Episode, the episode the file's name gives, and the episode Sonarr has it under, each of the
     * two under its heading, so a person who watched the file chooses between them first.
     *
     * @param array<string, array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null}> $byId
     * @return list<array{value: string, label: string, group?: string}>
     */
    private static function namedChoices(?EpisodeMatch $match, EpisodeOrderMembers $members, array $byId, ?string $sonarrId): array
    {
        $choices = [['value' => 'auto', 'label' => 'Automatic'], ['value' => 'none', 'label' => 'No Episode']];
        foreach ($match->providerIds ?? [] as $id) {
            if (isset($byId[$id])) {
                $choices[] = [...self::choice($id, $members, $byId), 'group' => "By the File's Name"];
            }
        }
        if ($sonarrId !== null && !in_array($sonarrId, $match->providerIds ?? [], true)) {
            $choices[] = [...self::choice($sonarrId, $members, $byId), 'group' => "By Sonarr's Episode"];
        }

        return $choices;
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
        return EpisodeCode::episode($file->seasonNumber ?? 0, $file->number);
    }

    /** @param array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null} $member */
    private static function place(EpisodeOrderMembers $members, array $member): string
    {
        return $members->absolute && $member['absolute'] !== null ? EpisodeCode::absolute($member['absolute']) : EpisodeCode::episode($member['season'], $member['number']);
    }

    /** The provider type of an id scheme, or ''. */
    /**
     * The provider types of TMDB and TheTVDB that are known here.
     *
     * @return list<string>
     */
    private function providers(): array
    {
        return array_values(array_filter([$this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb)], static fn(string $service): bool => $service !== ''));
    }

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
