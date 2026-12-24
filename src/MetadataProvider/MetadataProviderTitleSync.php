<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\ChangeCountListener;
use App\Core\Progress\LineChange;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\Details\MetadataProviderDetailRows;
use App\MetadataProvider\EpisodeMap\EpisodeIdConversions;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderAsk;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderLists;
use App\MetadataProvider\Models\ChangeFeedAsks;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeWrite;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderMatchOutcome;
use App\MetadataProvider\Models\MetadataProviderPassOutcome;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * One metadata provider connection's pass over a set of titles: resolve each title's provider
 * id, fetch the titles whose fetch is due, and write the answers. See
 * docs/METADATA_PROVIDERS.md.
 *
 * A fetch is due when the title has no row, its last fetch failed, or its id moved, and for a
 * series when its episodes were never fetched or were fetched in another order than
 * {@see EpisodeOrderChain} now resolves. An answer asked in another language or country than the
 * title's locale is due too. Each fetched record is checked against the title by
 * {@see MetadataProviderAnchorCheck}, which may fetch the title's other anchors. A title whose
 * every anchor is gone or refused is searched in the same chunk, and its stored row goes once the
 * matcher answers, unless {@see MetadataProviderMatching} says matching is off, when no pass
 * searches and such a title stays owed. A forced pass fetches every title it resolves. Every pass also works the owed
 * list, and one distinct provider id is fetched once per locale however many titles hold it. A series' seasons and episodes are fetched with its title, in its resolved order, or in
 * Aired with a record when the provider does not offer that order, and {@see EpisodeIdConversions}
 * asks about the files its episodes leave unmatched.
 * A title with no credit from another source also takes the provider's credits, through
 * {@see MetadataProviderCredits}.
 *
 * The pass writes satellite rows and never merges. The scan that runs it merges once, after
 * every source has written. A pass that got an answer or ended early records how it ended and
 * its 429 count in {@see MetadataProviderPassRepository}, which
 * {@see Health\MetadataProviderPassHealthCheck} reads.
 *
 * @phpstan-type Due array{kind: MediaKind, id: string, locale: MetadataProviderLocale, titles: list<array{sources: MetadataProviderTitleSources, anchor: MetadataProviderAnchor, externalId: ?string}>}
 */
class MetadataProviderTitleSync
{
    public function __construct(
        private readonly MetadataProviderTitlesRegistry $titlesRegistry,
        private readonly MetadataProviderEpisodesRegistry $episodesRegistry,
        private readonly EpisodeOrderChain $episodeOrders,
        private readonly MetadataProviderEpisodeRepository $episodes,
        private readonly MetadataProviderAnchors $anchors,
        private readonly MetadataProviderAnchorCheck $anchorCheck,
        private readonly MetadataProviderMatchStep $matchStep,
        private readonly MetadataProviderMatching $matching,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly NfoIdSources $nfoIds,
        private readonly NfoUnheldIds $unheldIds,
        private readonly MetadataProviderTitleRepository $rows,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly MetadataProviderOwedFetchRepository $owed,
        private readonly MetadataProviderConversionAbsenceRepository $conversionAbsences,
        private readonly MetadataProviderPassRepository $passes,
        private readonly TitleNameRepository $titleNames,
        private readonly MetadataProviderCredits $credits,
        private readonly EpisodeIdConversions $episodeIds,
        private readonly MetadataSourcePrecedence $precedence,
        private readonly ConnectionRepository $connectionRepository,
        private readonly EpisodeOrderLists $episodeLists,
        private readonly ConnectionHealthLedger $healthLedger,
        private readonly LanguageUtils $languages,
        private readonly MetadataChoiceResolver $metadataChoices,
        private readonly ArtworkCacheStore $artworkCache,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MetadataProviderDetailRows $detailRows,
        /**
         * The open run's watch, which a scan holds, so the scan's closing line names a provider
         * this pass left out or that did not answer. Optional for the tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {}

    /**
     * Works the given titles and the owed list.
     *
     * @param list<int> $titleIds The pass's scope: a scan's changed titles, or every title in scope.
     * @param bool $forceFetch Whether every title of the scope is fetched, not only the due ones.
     * @param bool $coversEveryTitle Whether the scope is the whole library, so a forced pass that
     *        finishes also proves the change feed covered through its start.
     * @param bool $search Whether titles no source names are searched for by name, which every
     *        pass but the refresh does.
     * @param list<int> $foundTitleIds The titles the scan found or changed. Each one is owed
     *        before the pass asks the provider, and settled once the pass answers for it, so a
     *        pass that ends early or dies leaves the rest for the next scan that covers them.
     * @param list<int>|null $insideFence The titles inside the fence of a scan over selected
     *        paths, or null for a pass that is not fenced. The owed list keeps only these, see
     *        {@see MetadataProviderSyncContext::$insideFence}.
     * @param bool $recheck Whether the pass writes only what differs from the stored answer, see
     *        {@see MetadataProviderSyncContext::$recheck}.
     * @return Result<MetadataProviderSyncStats>
     */
    public function syncTitles(Connection $connection, array $titleIds, bool $forceFetch, bool $coversEveryTitle, WorkProgressListener $progress, bool $search = false, array $foundTitleIds = [], ?array $insideFence = null, bool $recheck = false): Result
    {
        $context = $this->openRounds($connection, $foundTitleIds, $coversEveryTitle, $insideFence, $recheck, !$forceFetch);
        if (!$context instanceof MetadataProviderSyncContext) {
            return $context;
        }
        $context->reanchorSince = null;
        $titles = $this->titlesRegistry->forType($connection->type);
        if ($titles !== null) {
            // While Match Titles by Name is off, no pass searches, so a title no source names stays owed.
            $context->searches = $search && $this->matching->isOn();
            $force = array_fill_keys($titleIds, $forceFetch);
            $this->addOwed($context, $force);
            $this->work($context, $titles, $force, $progress);
        }

        return $this->closeRounds($context, $forceFetch);
    }

    /**
     * Opens a pass that a scan's provider lane works in rounds as the scan's sources answer, and
     * owes every title the scan found. See docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
     *
     * @param list<int> $foundTitleIds
     * @param list<int>|null $insideFence See {@see syncTitles()}.
     * @param bool $recheck See {@see syncTitles()}.
     * @param bool $boundsOwed Whether the pass takes only a share of the owed list, which a pass that
     *        does not fetch every title does, see {@see MetadataProviderSyncContext::$boundsOwed}.
     * @return MetadataProviderSyncContext|Result<MetadataProviderSyncStats> The pass, or the result that says why it does not run.
     */
    public function openRounds(Connection $connection, array $foundTitleIds, bool $coversEveryTitle, ?array $insideFence = null, bool $recheck = false, bool $boundsOwed = false): MetadataProviderSyncContext|Result
    {
        $titles = $this->titlesRegistry->forType($connection->type);
        $context = $this->open($connection, $titles, $foundTitleIds);
        if (!$context instanceof MetadataProviderSyncContext) {
            return $context;
        }
        $context->coversEveryTitle = $coversEveryTitle;
        $context->boundsOwed = $boundsOwed;
        $context->recheck = $recheck;
        // A pass that takes the whole owed list asks about each title of its scope again, as Get Latest does.
        $context->placeKey = $recheck || !$boundsOwed ? MetadataProviderTitleRepository::placeKey($recheck, $coversEveryTitle) : null;
        if ($context->placeKey !== null) {
            $stoppedAfter = $this->rows->stoppedAfter($context->connectionId, $context->placeKey)->log($this->resultHandler, __METHOD__);
            $context->startsAfter = $stoppedAfter->isSuccess() ? $stoppedAfter->getValue() : null;
        }
        $context->insideFence = $insideFence === null ? null : array_fill_keys($insideFence, true);
        $context->reanchorSince = $context->startedAt;
        $this->owed->owe([$context->connectionId], $foundTitleIds)->log($this->resultHandler, __METHOD__);

        return $context;
    }

    /**
     * Opens again a pass that a scan's provider lane saved with
     * {@see MetadataProviderSyncContext::toSaved()} when it ended its process to wait, so the
     * lane that starts again carries on with the same counts, conversions, and fetched titles.
     *
     * It reads the connection's row, the person's choices, and the order of the sources again,
     * as {@see openRounds()} does. It owes nothing and asks the connection monitor nothing,
     * because the pass was opened once already and a lane that never ended asks neither again.
     *
     * @param array<array-key, mixed> $saved
     * @return MetadataProviderSyncContext|Result<MetadataProviderSyncStats> The pass, or the failure that kept it closed.
     */
    public function resumeRounds(Connection $connection, array $saved): MetadataProviderSyncContext|Result
    {
        $connectionId = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($connectionId->isFailure() || $connectionId->getValue() < 1) {
            return Result::databaseFailure('The connection ' . LogText::name($connection->name) . ' has no row to write against.')->withCategory(LogCategory::forClass(self::class));
        }
        $choices = $this->metadataChoices->forEveryTitle()->log($this->resultHandler, __METHOD__);
        if ($choices->isFailure()) {
            return Result::databaseFailure($choices->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $install = $choices->getValue()->install;

        return MetadataProviderSyncContext::fromSaved(
            $saved,
            $connection,
            $connectionId->getValue(),
            new MetadataProviderLocale($install->providerLanguage, $install->certificationCountry),
            $this->sourceOrder(),
            $choices->getValue(),
        );
    }

    /**
     * One round of a lane's pass over the given titles, and the owed list when asked.
     *
     * Until the scan's sources have all answered, a round fetches a title a person, its folder's
     * token, or its NFO file anchors, and a title only a source anchors once every source covering
     * it has answered. It searches nothing then. The titles it leaves are returned.
     *
     * @param array<int, bool> $force Title id to whether its fetch is forced.
     * @return list<int> The titles the round left for a later one.
     */
    public function workRound(MetadataProviderSyncContext $context, array $force, bool $sourcesAnswered, bool $withOwed, WorkProgressListener $progress): array
    {
        $titles = $this->titlesRegistry->forType($context->connection->type);
        if ($titles === null || $context->pass->isOver()) {
            return [];
        }
        $context->searches = $sourcesAnswered && $this->matching->isOn();
        $context->holdUnready = !$sourcesAnswered;
        $context->left = [];
        if ($withOwed) {
            $this->addOwed($context, $force);
        }
        $this->work($context, $titles, $force, $progress);
        $left = array_keys($context->left);
        sort($left);

        return $left;
    }

    /**
     * Owes each connection's fetch of titles the scan found after its lane started, so a lane
     * that stops before it reaches them leaves them for the next scan that covers them.
     *
     * @param list<int> $titleIds
     */
    public function oweFound(MetadataProviderSyncContext $context, array $titleIds): void
    {
        $this->owed->owe([$context->connectionId], $titleIds)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Ends a pass opened with {@see openRounds()}, and records how it ended.
     *
     * @return Result<MetadataProviderSyncStats>
     */
    public function closeRounds(MetadataProviderSyncContext $context, bool $forceFetch): Result
    {
        // A pass its scan stopped fetched only part of the library, which proves nothing about the
        // feed. A recheck leaves the mark as it is, as it leaves every fetch time it did not correct.
        if ($forceFetch && !$context->recheck && $context->coversEveryTitle && $context->stats->endedBy === null && !$context->pass->isStopped()) {
            $this->markFeedCovered($context, $context->startedAt, forgetsAsks: true);
        }
        if ($context->placeKey !== null) {
            // A pass over every title that ran to its end leaves nothing to go on with. One over some titles
            // that ran to its end leaves the place it began from, which only says what the next one asks first.
            $this->keepPlace($context, match (true) {
                $context->pass->isOver()   => $context->reached ?? $context->startsAfter,
                $context->coversEveryTitle => null,
                default                    => $context->startsAfter,
            });
        }
        // A title of the owed list that a bounded pass worked and left owed, as one no source names
        // is left while no pass searches, goes to the back of the list, so the next scan's share
        // reaches the titles behind it rather than taking the same titles again.
        $workedOwed = array_values(array_filter(array_keys($context->owedTaken), $context->stats->worked(...)));
        if ($context->boundsOwed && $workedOwed !== []) {
            $this->owed->requeue($context->connectionId, $workedOwed)->log($this->resultHandler, __METHOD__);
        }

        return $this->finish($context);
    }

    /**
     * A digest of what each title's anchor resolves from: its sources, its NFO file's ids, a
     * person's match, and a person's decision that the provider does not hold the title. A lane works a title again when its digest changed since a round worked it.
     *
     * @param list<int> $titleIds
     * @return array<int, string> Keyed by title id. A title the reads failed for is missing.
     */
    public function anchorDigests(MetadataProviderSyncContext $context, array $titleIds): array
    {
        $digests = [];
        foreach (array_chunk($titleIds, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK) as $chunk) {
            $sources = $this->sourceIds->sourcesFor($chunk, $context->sourceOrder)->log($this->resultHandler, __METHOD__);
            if ($sources->isFailure()) {
                continue;
            }
            $sources = $this->nfoIds->withFileIds($sources->getValue())->log($this->resultHandler, __METHOD__);
            $confirmed = $this->choices->confirmedIds($context->connection->type, $chunk)->log($this->resultHandler, __METHOD__);
            $declined = $this->choices->notOnProvider($context->connection->type, $chunk)->log($this->resultHandler, __METHOD__);
            if ($sources->isFailure() || $confirmed->isFailure() || $declined->isFailure()) {
                continue;
            }
            foreach ($chunk as $titleId) {
                $digests[$titleId] = hash('xxh128', serialize([$sources->getValue()[$titleId] ?? null, $confirmed->getValue()[$titleId] ?? null, $declined->getValue()[$titleId] ?? null]));
            }
        }

        return $digests;
    }

    /**
     * Refetches the titles the provider changed since the feed was last read, and the owed list.
     *
     * The feed is read from the day every held title is covered through, its oldest fetch or the
     * feed's mark. Coverage older than the registry's window refetches every title fetched before
     * the window. The days the provider cannot list in full for one kind cost only the titles of
     * that kind fetched before the last of them ended: where the provider asks titles of that kind,
     * each is asked once over each window of such days that ended after its fetch, and the ones that
     * changed, and the ones whose answer failed, are refetched, and where it asks none, as TMDB asks
     * no movie because a movie's fetch costs what an ask does, every one of them is refetched once.
     * The titles found so far are fetched before each ask, see {@see unlistedDaysTitles()}.
     * A day whose read failed, because no answer came or the provider answered an
     * error, stays unread, so the feed is covered only through its start and the next refresh
     * reads it again. Each refresh also
     * refetches every title past the age limit, the day's slice of those nearest it, and every title
     * asked in another language or country than it now would be. A title whose NFO file names an id the
     * provider answered it holds nothing under that long ago is asked again too. Last, it asks the
     * episode links of the series whose links were never asked, see
     * {@see EpisodeIdConversions::askMissing()}.
     *
     * @return Result<MetadataProviderSyncStats>
     */
    public function refreshChanged(Connection $connection, WorkProgressListener $progress): Result
    {
        $titles = $this->titlesRegistry->forType($connection->type);
        $context = $this->open($connection, $titles, []);
        if (!$context instanceof MetadataProviderSyncContext || $titles === null) {
            return $context instanceof MetadataProviderSyncContext ? $this->finish($context) : $context;
        }

        $coveredAt = $this->feedCoveredAt($context);
        if ($coveredAt instanceof Result) {
            return $coveredAt;
        }
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $windowStart = $today->modify('-' . SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS . ' days');
        $from = $today;
        $staleBefore = null;
        if ($coveredAt !== null && $coveredAt < $windowStart->getTimestamp()) {
            $from = $windowStart;
            $staleBefore = $windowStart->format('Y-m-d H:i:s');
        } elseif ($coveredAt !== null) {
            $from = (new \DateTimeImmutable('@' . $coveredAt))->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        }

        $force = [];
        $firstUnread = null;
        // The feed reaches no further back than its window, so the titles fetched before it are fetched
        // again. They come before any ask, so the days count as read once the last series was asked.
        $beforeWindow = $staleBefore === null ? Result::successWithArray([]) : $this->rows->titleIdsFetchedBefore($context->connectionId, $staleBefore)->log($this->resultHandler, __METHOD__);
        $stale = $beforeWindow->isSuccess() ? array_fill_keys($beforeWindow->getValue(), true) : [];
        // The days each kind could not be listed in full, by kind, each with what the provider said of it.
        $unlisted = [];
        for ($day = $from; $day <= $today; $day = $day->modify('+1 day')) {
            // A day's list is read in requests that call no listener until the day is read.
            LineChange::before($progress);
            $progress->note('reading the list of changes for ' . DateFormatter::storedDay($day->format('Y-m-d')));
            $context->stats->feedDays++;
            foreach ([MediaKind::Movie, MediaKind::Series] as $kind) {
                $changed = $this->changedTitles($context, $titles, $kind, $day->format('Y-m-d'));
                if ($changed instanceof Result && $changed->getFailureReason() === MetadataProviderFailure::FeedDayUnlisted) {
                    // A title fetched today does not hold what changes later today, so a day that has not
                    // ended would fetch every title again at each refresh. The next refresh starts at this
                    // day, so the first one after it ends reads it.
                    if ($day < $today) {
                        $unlisted[$kind->value][] = ['day' => $day->format('Y-m-d'), 'detail' => $changed->getMessage()];
                    } else {
                        $this->leaveUntilTheDayEnds($context, $kind, $day->format('Y-m-d'), $changed->getMessage());
                    }
                    continue;
                }
                if ($changed instanceof Result) {
                    $firstUnread ??= $day;
                    continue;
                }
                foreach ($changed as $titleId) {
                    $force[$titleId] = true;
                    $context->feedChanged[$titleId] = true;
                }
            }
            if ($context->pass->isOver()) {
                break;
            }
        }
        // A kind whose titles are fetched with no ask comes first, so they are fetched before the asks.
        uksort($unlisted, static fn(string $a, string $b): int => ($titles->titleChangeWindowDays(MediaKind::from($a)) !== null) <=> ($titles->titleChangeWindowDays(MediaKind::from($b)) !== null));
        $kindsAsked = count(array_filter(array_keys($unlisted), static fn(string $kind): bool => $titles->titleChangeWindowDays(MediaKind::from($kind)) !== null));
        foreach ($unlisted as $kind => $days) {
            if ($context->pass->isOver()) {
                break;
            }
            $readThrough = min($firstUnread ?? $today, $today)->modify('-1 day');
            $found = $this->unlistedDaysTitles(
                $context,
                $titles,
                MediaKind::from($kind),
                $days,
                $force + $stale,
                $progress,
                $from->format('Y-m-d'),
                $readThrough < $from || $beforeWindow->isFailure() ? null : $readThrough->format('Y-m-d'),
                $kindsAsked === 1,
            );
            if ($found === null) {
                $first = new \DateTimeImmutable($days[0]['day'], new \DateTimeZone('UTC'));
                $firstUnread = $firstUnread === null ? $first : min($firstUnread, $first);
                continue;
            }
            foreach ($found as $titleId) {
                $force[$titleId] = true;
                $context->feedChanged[$titleId] = true;
            }
        }
        $context->stats->feedTitles = count($force);
        $force += $stale;

        // A title is fetched again before its data reaches the age TMDB's terms allow it to be kept.
        $limitDay = $today->modify('-' . SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS . ' days');
        $staleBefore = max($staleBefore ?? '', $limitDay->format('Y-m-d H:i:s'));
        if (!$context->pass->isOver()) {
            $aged = $this->rows->titleIdsFetchedBefore($context->connectionId, $staleBefore)->log($this->resultHandler, __METHOD__);
            foreach ($aged->isSuccess() ? $aged->getValue() : [] as $titleId) {
                $force[$titleId] = true;
                $stale[$titleId] = true;
            }
            foreach ($this->agedSlice($context, $staleBefore, $limitDay) as $titleId) {
                $force[$titleId] = true;
                $context->stats->agedTitles++;
            }
            foreach ($this->factSlice($context, $today) as $titleId) {
                if (!isset($force[$titleId])) {
                    $force[$titleId] = true;
                    $context->stats->factTitles++;
                }
            }
            $otherwise = $this->rows->titleIdsAskedOtherwise($context->connectionId, $context->localeFor(...))->log($this->resultHandler, __METHOD__);
            foreach ($otherwise->isSuccess() ? $otherwise->getValue() : [] as $titleId) {
                $force[$titleId] = true;
                $context->stats->askedOtherwise++;
            }
            $unheld = $this->unheldIds->titlesAnsweredBefore($context->connectionId, $titles->idScheme(), $staleBefore)->log($this->resultHandler, __METHOD__);
            foreach ($unheld->isSuccess() ? $unheld->getValue() : [] as $titleId) {
                $force[$titleId] ??= false;
            }
        }
        $context->stats->staleTitles = count($stale);
        $this->addOwed($context, $force);

        LineChange::before($progress);
        $progress->note('fetching the titles that changed and the titles due to be fetched again');
        // A title fetched between two asks holds its change already.
        $due = array_diff_key($force, $context->fetchedTitles);
        $this->work($context, $titles, $due, $progress, count($force) - count($due));
        if (!$context->pass->isOver()) {
            $this->markFeedCovered($context, $firstUnread === null ? $context->startedAt : $firstUnread->format('Y-m-d H:i:s'), forgetsAsks: $firstUnread === null);
            // A series that came before the conversions were asked gets them over the first refreshes, not at its next refetch.
            $progress->note('asking the episode links of series that have none');
            $this->episodeIds->askMissing($context);
        }

        return $this->finish($context);
    }

    /**
     * The context of a pass, or the success that says why the provider is skipped, or a failure.
     * A provider the connection monitor holds unavailable owes every title the scan found.
     *
     * @param list<int> $foundTitleIds
     * @return MetadataProviderSyncContext|Result<MetadataProviderSyncStats>
     */
    private function open(Connection $connection, ?MetadataProviderTitles $titles, array $foundTitleIds): MetadataProviderSyncContext|Result
    {
        $stats = new MetadataProviderSyncStats();
        if ($titles === null) {
            $stats->skipped = 'no title service serves ' . $connection->type . '.';

            return Result::successWithObject($stats, $stats->skipped, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $connectionId = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($connectionId->isFailure() || $connectionId->getValue() < 1) {
            return Result::databaseFailure('The connection ' . LogText::name($connection->name) . ' has no row to write against.')->withCategory(LogCategory::forClass(self::class));
        }

        $outages = $this->healthLedger->outages([$connection])->log($this->resultHandler, __METHOD__);
        if ($outages->isSuccess() && isset($outages->getValue()[$connection->id])) {
            $this->owed->owe([$connectionId->getValue()], $foundTitleIds)->log($this->resultHandler, __METHOD__);
            $stats->skipped = 'the connection monitor holds ' . $connection->name . ' unavailable.';
            $this->runWatch?->notRead()?->leftOut($connection, $outages->getValue()[$connection->id]);

            return Result::successWithObject($stats, $stats->skipped, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $choices = $this->metadataChoices->forEveryTitle()->log($this->resultHandler, __METHOD__);
        if ($choices->isFailure()) {
            return Result::databaseFailure($choices->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return new MetadataProviderSyncContext(
            $connection,
            $connectionId->getValue(),
            new MetadataProviderLocale($choices->getValue()->install->providerLanguage, $choices->getValue()->install->certificationCountry),
            $this->sourceOrder(),
            DbClock::now(),
            $choices->getValue(),
        );
    }

    /**
     * Keeps on the connection the title this pass was answered for last, so the next one of its kind
     * goes on after it, or no title once a pass reached them all. It is kept after each chunk that another
     * follows too, because a run that a person stops, or that a restart ends, may never reach its own end. A place that is
     * stored already writes nothing.
     */
    private function keepPlace(MetadataProviderSyncContext $context, ?int $titleId): void
    {
        if ($context->placeKey !== null) {
            $this->connectionRepository->mergeProperties($context->connectionId, [$context->placeKey => $titleId])->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The chunks a pass works its titles in. One that keeps a place works them in the order of their IDs
     * from the title after {@see MetadataProviderSyncContext::$startsAfter} on and round to the first,
     * and no chunk holds titles of both ends, so the titles of each chunk are asked in that order.
     *
     * @param array<int, bool> $force
     * @return list<array<int, bool>>
     */
    private static function chunks(MetadataProviderSyncContext $context, array $force): array
    {
        if ($context->placeKey === null) {
            return array_chunk($force, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true);
        }
        ksort($force);
        $isAhead = static fn(int $titleId): bool => $titleId > ($context->startsAfter ?? 0);
        $ahead = array_filter($force, $isAhead, ARRAY_FILTER_USE_KEY);

        return [
            ...array_chunk($ahead, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true),
            ...array_chunk(array_diff_key($force, $ahead), SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true),
        ];
    }

    /**
     * Works titles in chunks, stopping when the pass ends.
     *
     * @param array<int, bool> $force Title id to whether its fetch is forced.
     * @param int $worked The titles the pass worked before these, which its counts include.
     */
    private function work(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $force, WorkProgressListener $progress, int $worked = 0): void
    {
        $this->readConversionAbsences($context);
        $total = $worked + count($force);
        $done = $worked;
        $chunks = self::chunks($context, $force);
        foreach ($chunks as $index => $chunk) {
            if ($context->pass->isOver()) {
                break;
            }
            $this->workChunk($context, $titles, $chunk);
            if ($context->reached !== null && isset($chunks[$index + 1])) {
                $this->keepPlace($context, $context->reached);
            }
            $done += count($chunk);
            $progress->advance($done, $total);
            if ($progress instanceof ChangeCountListener) {
                $progress->countChanged($context->stats->changed(), $done);
            }
        }
        // A title an earlier chunk anchored to a record a stronger anchor now holds is worked once
        // more, so it is not left on another title's record until the next scan.
        $reworked = [];
        while ($context->rework !== [] && !$context->pass->isOver()) {
            $again = array_diff_key($context->rework, $reworked);
            $context->rework = [];
            $reworked += $again;
            foreach (array_chunk(array_fill_keys(array_keys($again), false), SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true) as $chunk) {
                if ($context->pass->isOver()) {
                    break;
                }
                $this->workChunk($context, $titles, $chunk);
            }
        }
        if ($context->pass->isOver()) {
            $context->stats->endedBy = $context->pass->endedBy();
        }
    }

    /**
     * @param array<int, bool> $force
     * @return bool False when the database did not give or take what the titles need, so nothing says they were worked.
     */
    private function workChunk(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $force): bool
    {
        $titleIds = array_keys($force);
        $sources = $this->sourceIds->sourcesFor($titleIds, $context->sourceOrder)->log($this->resultHandler, __METHOD__);
        if ($sources->isFailure()) {
            return false;
        }
        $sources = $this->nfoIds->withFileIds($sources->getValue())->log($this->resultHandler, __METHOD__);
        $stored = $this->rows->rowsFor($context->connectionId, $titleIds)->log($this->resultHandler, __METHOD__);
        $confirmed = $this->choices->confirmedIds($context->connection->type, $titleIds)->log($this->resultHandler, __METHOD__);
        $declined = $this->choices->notOnProvider($context->connection->type, $titleIds)->log($this->resultHandler, __METHOD__);
        if ($sources->isFailure() || $stored->isFailure() || $confirmed->isFailure() || $declined->isFailure()) {
            return false;
        }
        $storedRows = $stored->getValue();
        $settled = array_values(array_diff($titleIds, array_keys($sources->getValue())));
        $episodeService = $this->episodesRegistry->forType($context->connection->type);
        $orders = $episodeService === null ? [] : $this->resolveOrders($context, $sources->getValue());
        if ($orders === null) {
            return false;
        }

        /** @var array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}> $anchored */
        $anchored = [];
        $unanchored = [];
        $searched = [];
        $sourceAnchored = [];
        $failed = [];
        // The titles whose failure passes, which stay owed whether or not the scan found them.
        $passing = [];
        $answered = $context->pass->answeredRequests();
        // Until every source has answered, a title whose covering sources have not converts no id.
        $ready = $context->holdUnready ? array_flip($this->matchStep->sourcesAnswered($context, $sources->getValue())) : [];
        // A person's decision that the provider does not hold the title holds against every id a
        // source names, so the title is fetched for none of them and loses a row fetched before.
        $declinedIds = [];
        foreach ($sources->getValue() as $titleId => $titleSources) {
            $context->stats->noteTitle($titleId);
            if (MetadataProviderMatchStep::declined($declined->getValue(), $titleSources)) {
                $context->stats->notOnProvider++;
                $context->stats->withoutId++;
                $settled[] = $titleId;
                if (isset($storedRows[$titleId])) {
                    $declinedIds[] = $titleId;
                }
                continue;
            }
            $resolved = $this->anchors->resolve(
                $titles,
                $context->connection,
                $titleSources,
                $confirmed->getValue()[$titleId] ?? null,
                $storedRows[$titleId] ?? null,
                $context->conversions,
                $context->pass,
                $context->locale->language,
                !$context->holdUnready || isset($ready[$titleId]),
            );
            if ($resolved['failure'] !== null) {
                // A conversion asked after the pass ended sent nothing, and the title stays as it was.
                if ($resolved['failure'] !== MetadataProviderFailure::PassEnded) {
                    $this->noteFailure($context, $titleSources, $resolved['scheme'] ?? $titles->idScheme(), $resolved['externalId'] ?? '', $resolved['failure'], $resolved['detail'] ?? '', false);
                    $passing[] = $titleId;
                    if ($resolved['failure'] === MetadataProviderFailure::BadAnswer) {
                        $failed[] = $titleId;
                    }
                }
                continue;
            }
            $anchor = $resolved['anchor'];
            if ($anchor === null) {
                $unanchored[$titleId] = $titleSources;
                continue;
            }
            if ($anchor->matchKind === MetadataProviderMatchKind::Search) {
                $searched[$titleId] = ['sources' => $titleSources, 'anchor' => $anchor];
            } else {
                $sourceAnchored[] = $titleId;
            }
            $anchored[$titleId] = ['anchor' => $anchor, 'externalId' => $resolved['externalId']];
        }
        // The conversions resolving sent.
        $context->stats->requests += $context->pass->answeredRequests() - $answered;
        $this->matchStep->forgetAnchored($context, $sourceAnchored);
        $this->recordConversionAbsences($context);

        $outcome = $context->searches && !$context->pass->isOver()
            ? $this->matchStep->match($context, $titles, $unanchored, $searched)
            : new MetadataProviderMatchOutcome();
        $waiting = [];
        $cleared = [];
        foreach ($unanchored as $titleId => $titleSources) {
            if (isset($outcome->anchors[$titleId])) {
                $anchored[$titleId] = ['anchor' => $outcome->anchors[$titleId], 'externalId' => null];
                continue;
            }
            if ($context->holdUnready) {
                $context->left[$titleId] = true;
                continue;
            }
            $context->stats->withoutId++;
            if (isset($outcome->answered[$titleId])) {
                $settled[] = $titleId;
                if (self::standsOnNothing($context, $titleSources, $storedRows[$titleId] ?? null)) {
                    $cleared[] = $titleId;
                }
            } elseif ($context->searches) {
                $waiting[] = $titleId;
            }
        }
        $dropped = [];
        foreach ($searched as $titleId => $held) {
            if (isset($outcome->anchors[$titleId])) {
                $anchored[$titleId] = ['anchor' => $outcome->anchors[$titleId], 'externalId' => null];
            } elseif (isset($outcome->dropped[$titleId])) {
                unset($anchored[$titleId]);
                $context->stats->withoutId++;
                $settled[] = $titleId;
                $dropped[] = $titleId;
            }
        }
        $this->dropRows($context, [...$dropped, ...$declinedIds]);
        $this->owed->owe([$context->connectionId], $waiting)->log($this->resultHandler, __METHOD__);
        if ($context->holdUnready) {
            $anchored = self::holdUnready($context, $anchored, $ready);
        }

        $ordersDue = $episodeService === null ? [] : $this->episodeLists->due($context, array_keys($anchored));
        $ordersAsk = [];
        /** @var array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}> $reanchors */
        $reanchors = [];
        /** @var array<int, ResolvedEpisodeOrder> $sourced */
        $sourced = [];
        /** @var array<string, Due> $due */
        $due = [];
        if ($context->placeKey !== null) {
            // The titles are asked in the order of their IDs, so the last one answered says how far the pass came.
            ksort($anchored);
        }
        foreach ($anchored as $titleId => $resolved) {
            $titleSources = $sources->getValue()[$titleId];
            $anchor = $resolved['anchor'];
            $row = $storedRows[$titleId] ?? null;
            $order = $orders[$titleId] ?? null;
            // Episodes held in the order the chain resolves need no request when only the step that resolves it changed, as when a person chooses that order.
            if ($order !== null && $row !== null && $row->episodesHeldIn($order) && $row->recordsAnotherSource($order)) {
                $sourced[$titleId] = $order;
            }
            $current = $row !== null && $row->isFetched() && $row->anchoredAs($anchor, $resolved['externalId'])
                && $row->matchSource === $anchor->source && $row->idConflict === $anchor->idConflict
                && $row->askedIn($context->localeFor($titleId))
                && ($order === null || $row->episodesHeldIn($order));
            if ($current && !$force[$titleId] && !isset($ordersDue[$titleId])) {
                $context->stats->unchanged++;
                $settled[] = $titleId;
                continue;
            }
            if (!$force[$titleId] && !isset($ordersDue[$titleId]) && self::holdsSameRecord($context, $titleId, $row, $anchor, $order)) {
                $reanchors[$titleId] = ['anchor' => $anchor, 'externalId' => $resolved['externalId']];
                $settled[] = $titleId;
                continue;
            }
            // A series the change feed lists asks for each of its orders again, as a recheck does,
            // and any other asks only for those it lacks, so a refresh and Scan & Update ask for no
            // order again.
            if ($force[$titleId] || $current) {
                $ordersAsk[$titleId] = isset($context->feedChanged[$titleId]) || $context->recheck ? EpisodeOrderAsk::Every : EpisodeOrderAsk::Missing;
            }
            self::addDue($context, $due, $titleSources, $anchor, $resolved['externalId']);
        }

        $this->reanchor($context, $reanchors);
        $this->recordOrderSources($context, $sourced);
        $wanting = $due === [] ? [] : $this->titlesWanting($force);
        $checked = $due === [] ? [] : $this->fetchDue($context, $titles, $due, $wanting);

        // A title whose every anchor is gone or refused is searched now, so its first scan answers
        // it. A pass that cannot search leaves it owed, so the next scan that covers it searches it.
        // A search match the anchor check refused reads not found below, and is not searched again.
        $searchable = array_diff_key(array_filter($checked, self::fellThrough(...)), $context->refusedSearches);
        $stillOwed = [];
        if (!$context->searches || $context->pass->isOver()) {
            $stillOwed = array_keys($searchable);
            if ($context->holdUnready) {
                $context->left += array_fill_keys($stillOwed, true);
            }
        } elseif ($searchable !== []) {
            $again = $this->matchStep->match($context, $titles, array_map(static fn(array $held): MetadataProviderTitleSources => $held['sources'], $searchable), []);
            $dueAgain = [];
            foreach ($searchable as $titleId => $held) {
                if (isset($again->anchors[$titleId])) {
                    unset($checked[$titleId]);
                    self::addDue($context, $dueAgain, $held['sources'], $again->anchors[$titleId], null);
                } elseif (isset($again->answered[$titleId])) {
                    unset($checked[$titleId]);
                    $context->stats->withoutId++;
                    $settled[] = $titleId;
                    if (isset($storedRows[$titleId])) {
                        $cleared[] = $titleId;
                    }
                } else {
                    $stillOwed[] = $titleId;
                }
            }
            if ($dueAgain !== []) {
                $wanting = $wanting === [] ? $this->titlesWanting($force) : $wanting;
                $checked = $this->fetchDue($context, $titles, $dueAgain, $wanting) + $checked;
            }
        }

        // A search match whose fetched record the anchor check refused reads not found.
        $refusedSearches = array_keys(array_intersect_key($context->refusedSearches, $checked));
        $context->refusedSearches = [];
        if ($refusedSearches !== []) {
            $this->matchStep->markNotFound($context, $refusedSearches);
            foreach ($refusedSearches as $titleId) {
                unset($checked[$titleId]);
                $settled[] = $titleId;
            }
            $cleared = [...$cleared, ...$refusedSearches];
        }
        $this->dropRows($context, $cleared);
        $reowed = $this->displace($context);

        $writes = [];
        $names = [];
        /** @var list<array{titleId: int, title: MetadataProviderTitle, order: ResolvedEpisodeOrder}> $episodeJobs */
        $episodeJobs = [];
        $reached = 0;
        if ($checked !== []) {
            foreach ($checked as $titleId => $held) {
                if (isset($context->fetchedTitles[$titleId])) {
                    $context->stats->refetched++;
                }
                $context->fetchedTitles[$titleId] = true;
                $answer = $held['answer'];
                $title = $answer->isSuccess() ? $answer->getValue() : null;
                $reason = $answer->getFailureReason();
                $reason = $title !== null ? null : ($reason instanceof MetadataProviderFailure ? $reason : MetadataProviderFailure::BadAnswer);
                // A recheck the provider throttles or drops leaves a title that holds an answer as it was.
                $keeps = $context->recheck && $reason?->leavesARecheckedTitleAsItWas() === true
                    && ($storedRows[$titleId] ?? null)?->isFetched() === true;
                $writes = $keeps ? $writes : [...$writes, new MetadataProviderTitleWrite(
                    $titleId,
                    $context->connectionId,
                    $context->connection->type,
                    $held['anchor'],
                    $held['externalId'],
                    $title,
                    $context->localeFor($titleId),
                    $context->connection->hasUsableApiKey(),
                    $title === null ? null : $this->languages->nameFromProviderCode($title->originalLanguageCode),
                    $answer->isFailure() ? $answer->getMessage() : null,
                    $context->recheck,
                )];
                if ($reason !== null) {
                    $settles = !$reason->passes() && !in_array($titleId, $stillOwed, true);
                    $reached = $reason->leavesARecheckedTitleAsItWas() ? $reached : max($reached, $titleId);
                    if ($settles) {
                        $settled[] = $titleId;
                    } elseif ($reason->passes()) {
                        $passing[] = $titleId;
                    }
                    if ($reason === MetadataProviderFailure::BadAnswer) {
                        $failed[] = $titleId;
                    }
                    $this->noteFailure($context, $held['sources'], $titles->idScheme(), $held['anchor']->providerId, $reason, $answer->getMessage(), $settles);
                    continue;
                }
                $context->stats->fetched++;
                $reached = max($reached, $titleId);
                $settled[] = $titleId;
                $names[$titleId] = $title;
                if (isset($orders[$titleId])) {
                    $episodeJobs[] = ['titleId' => $titleId, 'title' => $title, 'order' => $orders[$titleId]];
                }
            }
        }
        $this->owed->owe([$context->connectionId], $stillOwed)->log($this->resultHandler, __METHOD__);
        $context->reached = $reached > 0 ? $reached : $context->reached;

        $saved = $this->rows->saveMany($writes)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            // Answers that cannot be written are lost, so the pass asks for no more of them. Its
            // titles stay owed, and the next scan asks once the database takes writes again.
            $context->pass->stop();

            return false;
        }
        $context->stats->noteWritten(array_map(static fn(MetadataProviderTitleWrite $write): int => $write->mediaTitleId, $writes));
        $context->stats->noteChanged($saved->getValue());
        $context->stats->noteFailedWrites(array_values(array_map(
            static fn(MetadataProviderTitleWrite $write): int => $write->mediaTitleId,
            array_filter($writes, static fn(MetadataProviderTitleWrite $write): bool => $write->title === null),
        )));
        $this->forgetMovedImages($writes, $storedRows);
        $detailed = $this->detailRows->keepsDetailed($context->connection);
        foreach ($names as $titleId => $title) {
            $this->titleNames->replaceNames($titleId, $context->connectionId, $this->detailRows->names($title, $detailed, self::namesOf($title)))->log($this->resultHandler, __METHOD__);
            $credits = $this->detailRows->credits($title, $detailed);
            if ($credits !== null && isset($wanting[$titleId])) {
                $this->credits->write($titleId, $context->connectionId, $credits, DbClock::now())->log($this->resultHandler, __METHOD__);
            }
            $this->detailRows->write($titleId, $context->connectionId, $title, $detailed)->log($this->resultHandler, __METHOD__);
        }
        // Each slice's lists are saved before the next slice is fetched, so the lane holds one
        // slice's answers rather than the whole chunk's. A series the provider gave no list, or
        // whose slice could not be saved, stays owed as a title that failed does, so the next scan
        // that covers it asks for its episodes again rather than leave it without them.
        if ($episodeService !== null) {
            $unsaved = false;
            foreach (self::episodeSlices($episodeJobs) as $slice) {
                $sliceIds = array_map(static fn(array $job): int => $job['titleId'], $slice);
                if ($unsaved) {
                    $reowed = [...$reowed, ...$sliceIds];
                    continue;
                }
                $fetched = $this->fetchEpisodes($context, $episodeService, $slice);
                $episodesSaved = $this->episodes->saveMany($fetched['writes'])->log($this->resultHandler, __METHOD__);
                if ($episodesSaved->isFailure()) {
                    // The slices still to come would be fetched and lost too, so the pass stops
                    // and their series stay owed with this slice's.
                    $context->pass->stop();
                    $unsaved = true;
                    $reowed = [...$reowed, ...$sliceIds];
                    continue;
                }
                $reowed = [...$reowed, ...$fetched['unanswered']];
                $failed = [...$failed, ...$fetched['badAnswers']];
                $context->stats->noteChanged($episodesSaved->getValue());
                $this->episodeIds->ask($context, $sliceIds);
                $reowed = [...$reowed, ...$this->episodeLists->fetchForPass($context, $episodeService, $slice, $ordersAsk)];
            }
        }
        $this->owed->settle($context->connectionId, array_values(array_diff($settled, $reowed)))->log($this->resultHandler, __METHOD__);
        $this->owed->keepOwed($context->connectionId, $passing)->log($this->resultHandler, __METHOD__);
        $this->countFailures($context, $failed);

        return true;
    }

    /**
     * Counts a title the pass could not look up, and names it in the task log with its folder,
     * the id that was asked, the reason, and whether a later scan asks for it again.
     */
    private function noteFailure(MetadataProviderSyncContext $context, MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, string $askedId, MetadataProviderFailure $reason, string $answer, bool $settled): void
    {
        $context->stats->noteFailure($sources->titlePath, $reason);
        $name = $context->connection->name;
        $next = match (true) {
            $settled                                     => NameMark::fromStars('A plain scan does not ask for it again, but *Scan & Update* does.'),
            $reason === MetadataProviderFailure::BadAnswer => sprintf('It stays owed, so a later scan asks for it again after a wait, until %s has failed it %d times.', $name, SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT),
            default                                      => 'It stays owed, so the next scan that covers its folder asks for it again.',
        };
        // The adapter's own words add the status or the error, which a not found answer does not need.
        $said = $answer === '' || $reason === MetadataProviderFailure::NotFound ? '' : ' (' . rtrim($answer, '.') . ')';
        $this->logger->verbose(sprintf(
            '%s could not look up the title in the folder "%s" under the %s ID %s, because %s%s. %s',
            LogText::name($name),
            LogText::path($sources->titlePath),
            LogText::name($scheme->label()),
            $askedId,
            $reason->reason($name),
            $said,
            $next,
        ), LogCategory::forClass(self::class));
    }

    /**
     * The anchored titles a round fetches now. A title a person, its folder's token, or its NFO file
     * anchors goes, and so does one whose every covering source has answered. A title an earlier
     * search anchored waits for the round that searches, where the match step decides it again.
     * The rest wait in `left` for a later round.
     *
     * @param array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}> $anchored
     * @param array<int, int> $ready The titles whose every covering source has answered, as keys.
     * @return array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}>
     */
    private static function holdUnready(MetadataProviderSyncContext $context, array $anchored, array $ready): array
    {
        foreach ($anchored as $titleId => $resolved) {
            $anchor = $resolved['anchor'];
            if ($anchor->matchKind === MetadataProviderMatchKind::Search
                || ($anchor->matchKind !== MetadataProviderMatchKind::User
                    && $anchor->matchKind !== MetadataProviderMatchKind::FolderId
                    && $anchor->source !== MetadataProviderAnchor::NFO_SOURCE
                    && !isset($ready[$titleId]))) {
                unset($anchored[$titleId]);
                $context->left[$titleId] = true;
            }
        }

        return $anchored;
    }

    /**
     * Whether a title this pass fetched takes a new anchor that names the record it holds, asked
     * as it would be now, so the anchor moves without a request.
     */
    private static function holdsSameRecord(MetadataProviderSyncContext $context, int $titleId, ?MetadataProviderTitleRow $row, MetadataProviderAnchor $anchor, ?ResolvedEpisodeOrder $order): bool
    {
        return $context->reanchorSince !== null
            && $row !== null
            && $row->isFetched()
            && $row->fetchedAt !== null
            && $row->fetchedAt >= $context->reanchorSince
            && $row->providerId === $anchor->providerId
            && $anchor->matchKind !== MetadataProviderMatchKind::Search
            && $row->askedIn($context->localeFor($titleId))
            && ($order === null || $row->episodesHeldIn($order));
    }

    /**
     * Records the step of the chain that now resolves each title's order on the row whose episodes
     * hold it, and owes the merge of those it changed. The numbering of a series reads that step,
     * so a person's choice of the order the episodes hold already takes effect without a request.
     *
     * @param array<int, ResolvedEpisodeOrder> $orders by title id
     */
    private function recordOrderSources(MetadataProviderSyncContext $context, array $orders): void
    {
        if ($orders === []) {
            return;
        }
        $recorded = $this->rows->recordOrderSources($context->connectionId, $orders)->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return;
        }
        $context->stats->noteWritten($recorded->getValue());
        $context->stats->noteChanged($recorded->getValue());
    }

    /**
     * Writes each title's new anchor onto the record it holds, and owes the merge of those whose
     * anchor changed.
     *
     * @param array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}> $reanchors
     */
    private function reanchor(MetadataProviderSyncContext $context, array $reanchors): void
    {
        if ($reanchors === []) {
            return;
        }
        $moved = $this->rows->reanchor($context->connectionId, $reanchors)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return;
        }
        $context->stats->reanchored += count($moved->getValue());
        $context->stats->noteWritten($moved->getValue());
        $context->stats->noteChanged($moved->getValue());
    }

    /**
     * Deletes the cached provider images of each title whose answer names other ones than it did, such
     * as in another language, so the next request fetches those.
     *
     * @param list<MetadataProviderTitleWrite> $writes
     * @param array<int, MetadataProviderTitleRow> $stored The titles' rows before the write.
     */
    private function forgetMovedImages(array $writes, array $stored): void
    {
        $moved = [];
        foreach ($writes as $write) {
            $before = $stored[$write->mediaTitleId] ?? null;
            if ($write->title !== null && $before !== null && $before->isFetched()
                && $before->images !== [$write->title->posterPath, $write->title->backdropPath, $write->title->bannerPath]) {
                $moved[] = MetadataProviderImageKeys::TITLE_PREFIX . $write->mediaTitleId . '_';
            }
        }
        if ($moved !== []) {
            $this->artworkCache->deleteKeysUnder($moved);
        }
    }

    /**
     * Fetches each due record and checks it against the titles it was fetched for. A title whose
     * answer says nothing of it, because the pass had ended or the provider refused the key, is left
     * out, so no failure is written for it and it keeps the answer it holds.
     *
     * @param array<string, Due> $due
     * @param array<int, true> $wanting The titles whose fetch asks for credits.
     * @return array<int, array{sources: MetadataProviderTitleSources, anchor: MetadataProviderAnchor, externalId: ?string, answer: Result<MetadataProviderTitle>}>
     */
    private function fetchDue(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $due, array $wanting): array
    {
        $requests = array_values(array_map(static fn(array $entry): array => [
            'kind'    => $entry['kind'],
            'id'      => $entry['id'],
            'locale'  => $entry['locale'],
            'credits' => array_any($entry['titles'], static fn(array $held): bool => isset($wanting[$held['sources']->mediaTitleId])),
        ], $due));
        $context->stats->requests += count($requests);
        $answers = $titles->titles($context->connection, $requests, $context->pass);
        $results = [];
        $answeredKeys = [];
        $unasked = [];
        foreach (array_values($due) as $index => $entry) {
            $answer = $answers[$index] ?? null;
            if ($answer === null) {
                continue;
            }
            MetadataProviderFailure::quietForOneTitle($answer)->log($this->resultHandler, __METHOD__);
            if ($answer->isSuccess()) {
                $answeredKeys[] = MetadataProviderAnchors::conversionKey($entry['kind'], $titles->idScheme(), $entry['id']);
            }
            // An answer that says nothing of the title leaves it as it was. A title whose request the
            // provider refused for the key stays owed, as one whose fetch failed in a way that passes does.
            $reason = $answer->isFailure() ? $answer->getFailureReason() : null;
            if ($reason instanceof MetadataProviderFailure && $reason->saysNothingOfTheTitle()) {
                if ($reason === MetadataProviderFailure::KeyRefused) {
                    array_push($unasked, ...array_map(static fn(array $held): int => $held['sources']->mediaTitleId, $entry['titles']));
                }
                continue;
            }
            foreach ($entry['titles'] as $held) {
                $results[$held['sources']->mediaTitleId] = $held + ['answer' => $answer];
            }
        }
        if ($unasked !== []) {
            $this->owed->keepOwed($context->connectionId, $unasked)->log($this->resultHandler, __METHOD__);
        }
        $this->forgetMisses($context, $titles, $answeredKeys);
        $checked = $this->anchorCheck->settle($context, $titles, $results, $wanting);
        $this->recordConversionAbsences($context);

        return $checked;
    }

    /**
     * Drops the recorded answer that the connection holds nothing under an id it now answers for. Each
     * title whose NFO file names the id owes a merge first, because the id fills it again.
     *
     * @param list<string> $keys
     */
    private function forgetMisses(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $keys): void
    {
        $missed = $keys === [] ? null : $this->conversionAbsences->missesAmong($context->connectionId, $keys, '')->log($this->resultHandler, __METHOD__);
        $answered = $missed !== null && $missed->isSuccess() ? array_keys($missed->getValue()) : [];
        if ($answered === [] || $this->unheldIds->answered($titles->idScheme(), $answered)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return;
        }
        $this->conversionAbsences->forget($context->connectionId, $answered)->log($this->resultHandler, __METHOD__);
        foreach ($answered as $key) {
            unset($context->conversions[$key], $context->conversionAbsences[$key]);
        }
    }

    /**
     * Adds one title's anchor to the fetches due, one entry per distinct record and locale.
     *
     * @param array<string, Due> $due
     */
    private static function addDue(MetadataProviderSyncContext $context, array &$due, MetadataProviderTitleSources $sources, MetadataProviderAnchor $anchor, ?string $externalId): void
    {
        $locale = $context->localeFor($sources->mediaTitleId);
        $key = $sources->kind->value . ':' . $anchor->providerId . ':' . $locale->key();
        $due[$key] ??= ['kind' => $sources->kind, 'id' => $anchor->providerId, 'locale' => $locale, 'titles' => []];
        $due[$key]['titles'][] = ['sources' => $sources, 'anchor' => $anchor, 'externalId' => $externalId];
    }

    /**
     * Adds the titles the connection owes to the pass, and the series with an episode order whose
     * wait after a failure is over. A title owed with credits is fetched
     * even when its stored answer is current, because it lost the cast that kept that answer
     * from asking for them. A scan's pass that does not fetch every title takes at most
     * {@see SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS} owed titles beyond its own
     * scope, oldest first, so a scan that finds new files ends in minutes when a provider turned on
     * for a large library owes it every title, and the rest stay owed for the next scans or for Get
     * Latest.
     *
     * @param array<int, bool> $force
     */
    private function addOwed(MetadataProviderSyncContext $context, array &$force): void
    {
        $owed = $this->owed->owed($context->connectionId)->log($this->resultHandler, __METHOD__);
        $inside = $context->insideFence;
        foreach ($owed->isSuccess() ? $owed->getValue() : [] as $titleId => $credits) {
            if ($inside !== null && !isset($inside[$titleId])) {
                continue;
            }
            if ($context->boundsOwed && !isset($force[$titleId]) && !isset($context->owedTaken[$titleId])) {
                if (count($context->owedTaken) >= SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS) {
                    continue;
                }
                $context->owedTaken[$titleId] = true;
            }
            $force[$titleId] = ($force[$titleId] ?? false) || $credits;
        }
        foreach ($this->episodeLists->retriesDue($context) as $titleId) {
            if ($inside === null || isset($inside[$titleId])) {
                $force[$titleId] ??= false;
            }
        }
    }

    /**
     * The titles among the given ones whose fetch asks for credits.
     *
     * @param array<int, bool> $force
     * @return array<int, true>
     */
    private function titlesWanting(array $force): array
    {
        $wanting = $this->credits->titlesWanting(array_keys($force))->log($this->resultHandler, __METHOD__);

        return $wanting->isSuccess() ? $wanting->getValue() : [];
    }

    /**
     * Whether a checked title found no record on any anchor a source names, or on the record an
     * earlier search matched it to, so the matcher may search for it. A person's match is never
     * searched again here, because only the person changes it.
     *
     * @param array{sources: MetadataProviderTitleSources, anchor: MetadataProviderAnchor, externalId: ?string, answer: Result<MetadataProviderTitle>} $held
     */
    private static function fellThrough(array $held): bool
    {
        return $held['answer']->getFailureReason() === MetadataProviderFailure::NotFound
            && $held['anchor']->matchKind !== MetadataProviderMatchKind::User;
    }

    /**
     * Whether a title the matcher answered for keeps a stored row that stands on nothing: a
     * failed fetch, a record the pass refused as another work, or one on an NFO file's id that the
     * file no longer gives. That row goes.
     */
    private static function standsOnNothing(MetadataProviderSyncContext $context, MetadataProviderTitleSources $sources, ?MetadataProviderTitleRow $row): bool
    {
        if ($row === null || in_array($row->matchKind, [MetadataProviderMatchKind::User, MetadataProviderMatchKind::Search], true)) {
            return false;
        }

        return $row->failedAt !== null || $row->matchSource === MetadataProviderAnchor::NFO_SOURCE || MetadataProviderAnchors::refusedRow($row, $sources->kind, $context->conversions);
    }

    /**
     * Refuses each other title's stored record that a stronger anchor now holds. A search match
     * reads not found and its row goes. Any other anchor is recorded as refused for the title,
     * which is owed and worked again before the pass ends.
     *
     * @return list<int> The titles it owed, which this chunk does not settle.
     */
    private function displace(MetadataProviderSyncContext $context): array
    {
        if ($context->displaced === []) {
            return [];
        }
        $searches = [];
        $others = [];
        foreach ($context->displaced as $titleId => ['row' => $row, 'kind' => $kind]) {
            if ($row->matchKind === MetadataProviderMatchKind::Search) {
                $searches[] = $titleId;
                continue;
            }
            if ($row->matchScheme !== null) {
                $context->conversions[MetadataProviderAnchors::refusalKey($kind, $row->matchScheme, MetadataProviderAnchors::anchorId($row), $titleId)] = '';
                $others[] = $titleId;
            }
        }
        $context->displaced = [];
        $this->recordConversionAbsences($context);
        if ($searches !== []) {
            $this->matchStep->markNotFound($context, $searches);
            $this->dropRows($context, $searches);
        }
        if ($others !== []) {
            $this->owed->owe([$context->connectionId], $others)->log($this->resultHandler, __METHOD__);
            $context->rework += array_fill_keys($others, true);
        }

        return $others;
    }

    /**
     * Deletes what the connection wrote for each title whose row stands on nothing: an earlier
     * `search` match the matcher no longer picks or the anchor check refused, a failed fetch,
     * or a record refused as another work. The title's fields come from the other sources
     * again, as a person's decision that the provider does not hold the title does.
     *
     * @param list<int> $titleIds
     */
    private function dropRows(MetadataProviderSyncContext $context, array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            $deleted = $this->rows->deleteTitle($titleId, $context->connectionId)->log($this->resultHandler, __METHOD__);
            $this->credits->forget($titleId, $context->connectionId)->log($this->resultHandler, __METHOD__);
            if ($deleted->isSuccess()) {
                $context->stats->noteWritten([$titleId]);
                $context->stats->noteChanged([$titleId]);
            }
        }
    }

    /**
     * Counts a failure the provider answered for each owed title, so a fetch that fails the same
     * way every time waits longer each time and is settled at the limit rather than asked on
     * every plain scan. An outage, a refused key or a rate limit is no answer and counts nothing,
     * and neither does a server error of a run that ends the pass. `$passEnds` counts the failures
     * the pass still holds, when it has run to its end.
     *
     * @param list<int> $titleIds
     */
    private function countFailures(MetadataProviderSyncContext $context, array $titleIds, bool $passEnds = false): void
    {
        // A failure in an open run of server errors waits, because a run that ends the pass is the
        // provider failing and counts against no title.
        $titleIds = $context->pass->failuresToCount($titleIds, $passEnds);
        if ($titleIds === []) {
            return;
        }
        $settled = $this->owed->fail($context->connectionId, $titleIds)->log($this->resultHandler, __METHOD__);
        if ($settled->isSuccess() && $settled->getValue() > 0) {
            $this->logger->info(self::settledLine($context->connection->name, $settled->getValue()), LogCategory::forClass(self::class));
        }
    }

    /**
     * The resolved episode order of each series among the chunk's titles, or null when the
     * chain could not be read, which skips the chunk.
     *
     * @param array<int, MetadataProviderTitleSources> $sources
     * @return array<int, ResolvedEpisodeOrder>|null
     */
    private function resolveOrders(MetadataProviderSyncContext $context, array $sources): ?array
    {
        $series = [];
        foreach ($sources as $titleId => $titleSources) {
            if ($titleSources->kind === MediaKind::Series) {
                $series[] = $titleId;
            }
        }
        if ($series === []) {
            return [];
        }
        $resolved = $this->episodeOrders->resolve($context->connection->type, $series)->log($this->resultHandler, __METHOD__);

        return $resolved->isSuccess() ? $resolved->getValue() : null;
    }

    /**
     * Splits a chunk's episode jobs into slices of {@see SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE}
     * provider ids. Every job of one id goes in the same slice, because {@see fetchEpisodes()} asks
     * for an id once however many titles hold it, and only within one call.
     *
     * @param list<array{titleId: int, title: MetadataProviderTitle, order: ResolvedEpisodeOrder}> $jobs
     * @return list<list<array{titleId: int, title: MetadataProviderTitle, order: ResolvedEpisodeOrder}>>
     */
    private static function episodeSlices(array $jobs): array
    {
        $byId = [];
        foreach ($jobs as $job) {
            $byId[$job['title']->providerId][] = $job;
        }

        return array_map(
            static fn(array $groups): array => array_merge(...$groups),
            array_chunk(array_values($byId), SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE),
        );
    }

    /**
     * Fetches each fetched series' seasons and episodes in its resolved order, and returns the
     * writes. A series whose order the provider does not offer or no longer holds takes the
     * order's fallback, else Aired.
     *
     * A series is unanswered when its list got no answer, the pass ended before it, or the
     * provider failed it for any reason but having no such list, which asking again would answer
     * the same way. A bad answer is also counted, as a title's is, so it waits before it is asked
     * again.
     *
     * @param list<array{titleId: int, title: MetadataProviderTitle, order: ResolvedEpisodeOrder}> $jobs
     * @return array{writes: list<MetadataProviderEpisodeWrite>, unanswered: list<int>, badAnswers: list<int>}
     */
    private function fetchEpisodes(MetadataProviderSyncContext $context, MetadataProviderEpisodes $service, array $jobs): array
    {
        $aired = new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default);
        $writes = [];
        $unanswered = [];
        $badAnswers = [];
        $retry = [];
        foreach ([false, true] as $fallingBack) {
            /** @var array<string, array{id: string, order: MetadataProviderEpisodeOrder, seasons: list<int>, locale: MetadataProviderLocale}> $requests */
            $requests = [];
            /** @var array<string, list<array{job: array{titleId: int, title: MetadataProviderTitle, order: ResolvedEpisodeOrder}, fellBack: bool}>> $holders */
            $holders = [];
            foreach ($fallingBack ? $retry : $jobs as $job) {
                $offered = $job['title']->episodeOrders;
                $selected = $fallingBack ? null : MetadataProviderEpisodeOrder::select($offered, $job['order']);
                $fellBack = $selected === null;
                for ($rest = $job['order']->fallback; $selected === null && $rest !== null; $rest = $rest->fallback) {
                    $selected = MetadataProviderEpisodeOrder::select($offered, $rest);
                }
                $selected ??= MetadataProviderEpisodeOrder::select($offered, $aired) ?? new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, EpisodeOrder::Aired->label());
                $locale = $context->localeFor($job['titleId']);
                $key = $job['title']->providerId . '|' . $selected->order->value . '|' . $selected->id . '|' . $locale->language;
                $requests[$key] ??= ['id' => $job['title']->providerId, 'order' => $selected, 'seasons' => $job['title']->seasonNumbers, 'locale' => $locale];
                $holders[$key][] = ['job' => $job, 'fellBack' => $fellBack];
            }
            if ($requests === []) {
                break;
            }
            $keys = array_keys($requests);
            $answered = $context->pass->answeredRequests();
            $answers = $service->episodes($context->connection, array_values($requests), $context->pass);
            // A list is several requests when it has many seasons, pages, or season plots.
            $context->stats->requests += max(count($keys), $context->pass->answeredRequests() - $answered);
            $retry = [];
            foreach ($keys as $index => $key) {
                $answer = $answers[$index] ?? null;
                if ($answer === null || ($answer->isFailure() && $answer->getFailureReason() instanceof MetadataProviderFailure && $answer->getFailureReason()->saysNothingOfTheTitle())) {
                    foreach ($holders[$key] as $held) {
                        $unanswered[] = $held['job']['titleId'];
                    }
                    continue;
                }
                $answer->log($this->resultHandler, __METHOD__);
                $notOffered = $answer->isFailure() && $answer->getFailureReason() === MetadataProviderFailure::NotFound
                    && !$fallingBack && $requests[$key]['order']->id !== '';
                foreach ($holders[$key] as $held) {
                    if ($notOffered) {
                        $retry[] = $held['job'];
                        continue;
                    }
                    $list = $answer->isSuccess() ? $answer->getValue() : null;
                    $fellBack = $held['fellBack'] || $fallingBack;
                    // A recheck the provider throttles or drops writes no failure over the stored list.
                    $reason = $answer->getFailureReason();
                    $keeps = $list === null && $context->recheck && $reason instanceof MetadataProviderFailure && $reason->leavesARecheckedTitleAsItWas();
                    $writes = $keeps ? $writes : [...$writes, new MetadataProviderEpisodeWrite(
                        $held['job']['titleId'],
                        $context->connectionId,
                        $context->connection->type,
                        $held['job']['order'],
                        $held['job']['title']->episodeOrders,
                        $list,
                        $requests[$key]['locale']->language,
                        $context->connection->hasUsableApiKey(),
                        $fellBack,
                        $answer->isFailure() ? $answer->getMessage() : null,
                        $context->recheck,
                    )];
                    if ($list === null) {
                        $context->stats->episodeFailed++;
                        if ($answer->getFailureReason() !== MetadataProviderFailure::NotFound) {
                            $unanswered[] = $held['job']['titleId'];
                        }
                        if ($answer->getFailureReason() === MetadataProviderFailure::BadAnswer) {
                            $badAnswers[] = $held['job']['titleId'];
                        }
                        continue;
                    }
                    $context->stats->episodeTitles++;
                    if ($fellBack) {
                        $context->stats->episodeFellBack++;
                    }
                }
            }
        }

        return ['writes' => $writes, 'unanswered' => $unanswered, 'badAnswers' => $badAnswers];
    }

    /**
     * The movie and series titles one kind's changed ids name and that were last fetched before
     * the day ended, or the failure that kept the day from being read whole, whose reason is
     * `FeedDayUnlisted` when the provider cannot list it in full. A title fetched after the day
     * ended, as by a refresh that stopped partway, holds the day's change already.
     *
     * @return list<int>|Result<never>
     */
    private function changedTitles(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, MediaKind $kind, string $day): array|Result
    {
        $answered = $context->pass->answeredRequests();
        $changed = $titles->changedIds($context->connection, $kind, $day, $context->pass)->log($this->resultHandler, __METHOD__);
        $context->stats->requests += $context->pass->answeredRequests() - $answered;
        if ($changed->isFailure()) {
            return $changed->getFailureReason() instanceof MetadataProviderFailure
                ? Result::invalidArgumentFailure($changed->getMessage(), LogLevel::Debug, $changed->getFailureReason())
                : Result::invalidArgumentFailure($changed->getMessage(), LogLevel::Debug, MetadataProviderFailure::Unreachable);
        }
        // A title fetched after the day ended holds its change already.
        $dayEnd = (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        $titles = $this->rows->titleIdsWithProviderIds($context->connectionId, $kind, $changed->getValue(), $dayEnd)->log($this->resultHandler, __METHOD__);

        return $titles->isSuccess() ? $titles->getValue() : [];
    }

    /**
     * The titles of one kind that may have changed on the days the provider cannot list in full,
     * among the titles of that kind fetched before the last of those days ended and not fetched
     * already. A title whose answer failed counts as one that changed, its episode orders included,
     * because the days count as read afterwards and no later refresh asks about them.
     *
     * Where {@see MetadataProviderTitles::titleChangeWindowDays()} names no window for the kind,
     * every such title is fetched again once, however many such days there are. Otherwise each
     * title is asked of its own change list over the such days that ended after its fetch, in windows of up to that many days: a window starts at the first such day left
     * and ends at the last such day it reaches, so a gap of weeks costs a title one request a window
     * rather than one a day. A title found changed, or whose answer failed, is asked no more. Null
     * when the titles could not be read, so the days stay unread.
     *
     * The titles each chunk of asks found are fetched before the next chunk is asked, and the titles
     * of `$force` before the first, because a pass that ends while it asks, at a rate limit, a Stop,
     * or a time limit, keeps only what it wrote. The titles are asked in the order of their IDs, and
     * the last one asked is kept on the connection as {@see ChangeFeedAsks}, so the next refresh asks
     * the titles after it first, over every day, and then the others about the days that came since.
     * Once the last title was asked, the days asked count as read, even when the pass ends later.
     *
     * @param list<array{day: string, detail: string}> $days The days of the kind, oldest first, with what the provider said of each.
     * @param array<int, bool> $force The titles the refresh fetches already, which are not asked.
     * @param string $firstDay The first day the refresh reads. Asks kept through an earlier day say nothing of its days.
     * @param string|null $readThrough The last ended day before the first one whose list could not be read, or null for none.
     *        A title asked about a later day still waits for the day that was not read.
     * @param bool $marksDays Whether the titles of no other kind are asked, so the days count as read with this one.
     * @return list<int>|null
     */
    private function unlistedDaysTitles(
        MetadataProviderSyncContext $context,
        MetadataProviderTitles $titles,
        MediaKind $kind,
        array $days,
        array $force,
        WorkProgressListener $progress,
        string $firstDay,
        ?string $readThrough,
        bool $marksDays,
    ): ?array {
        $dayNames = array_column($days, 'day');
        $lastEnd = self::dayEnd($dayNames[count($dayNames) - 1]);
        $held = $this->rows->providerIdsFetchedBefore($context->connectionId, $kind, $lastEnd)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return null;
        }
        $held = array_diff_key($held->getValue(), $force);
        $window = $titles->titleChangeWindowDays($kind);
        $series = $kind === MediaKind::Series;
        $one = count($dayNames) === 1;
        $dayText = $one
            ? DateFormatter::storedDay($dayNames[0])
            : DateFormatter::storedDay($dayNames[0]) . ' to ' . DateFormatter::storedDay($dayNames[count($dayNames) - 1]);
        $tooMany = sprintf(
            '%s listed too many %s changes on %s to read them all',
            $context->connection->name,
            $kind->value,
            $one ? $dayText : count($dayNames) . ' days from ' . $dayText,
        );
        $ended = $one ? 'that day ended' : 'the last of those days ended';
        $details = implode(' ', array_column($days, 'detail'));
        $counted = static fn(int $count): string => $series ? CountFormatter::withNoun($count, 'series', 'series') : CountFormatter::withNoun($count, 'movie', 'movies');
        if ($window === null) {
            $this->logger->warning(
                sprintf('%s, so Tabularr fetches again the %s it fetched before %s. %s', $tooMany, $counted(count($held)), $ended, $details),
                LogCategory::forClass(self::class),
            );
            $context->stats->unlistedDayTitles += count($held);

            return array_keys($held);
        }

        $asked = $this->rows->changeFeedAsks($context->connectionId, $kind)->log($this->resultHandler, __METHOD__);
        $asked = $asked->isSuccess() ? $asked->getValue() : null;
        $asked = $asked !== null && $asked->through >= $firstDay ? $asked : null;
        // The titles that answered an earlier refresh that they changed are fetched with the others found before the asks.
        $changed = array_values(array_filter($asked->changed ?? [], static fn(int $titleId): bool => isset($held[$titleId])));
        $context->feedChanged += array_fill_keys($changed, true);
        $force += array_fill_keys($changed, true);
        $held = array_diff_key($held, $force);
        // Each title's windows, oldest first, over the days that ended after its fetch and that it was not asked about.
        ksort($held);
        $windows = [];
        foreach ($held as $titleId => $title) {
            $windows[$titleId] = self::askWindows(array_values(array_filter(
                $dayNames,
                static fn(string $day): bool => self::dayEnd($day) > $title['fetchedAt'] && $asked?->cover($titleId, $day) !== true,
            )), $window);
        }
        $windows = array_filter($windows, static fn(array $asks): bool => $asks !== []);
        $total = count($windows);
        $this->logger->warning(sprintf(
            '%s, so Tabularr asks the %s whether each changed %s. %s',
            $tooMany,
            $asked === null ? $counted(count($held)) . ' it fetched before ' . $ended : $counted($total) . ' it has not asked yet',
            $one ? 'that day' : 'in those days',
            $details,
        ), LogCategory::forClass(self::class));

        $this->readConversionAbsences($context);
        $keeps = $this->fetchBeforeAsking($context, $titles, $force, $progress);

        // The line leads with what the run does and its count, because the Task Dashboard's row
        // shows two lines of it, and the warning above gives the reason in the run's log.
        $note = 'Checking each ' . ($series ? 'series' : 'movie') . ' for ' . $dayText;
        // The line says why before the first answer, because a chunk of titles takes seconds to ask.
        LineChange::before($progress);
        self::checkLine($progress, $note, $dayText, 0, $total, $kind);
        $context->stats->unlistedDayChecks += $total;
        $done = 0;
        $check = static function (int $decided) use (&$done, $progress, $note, $dayText, $total, $kind): void {
            $done += $decided;
            self::checkLine($progress, $note, $dayText, $done, $total, $kind);
        };
        // The titles an earlier refresh did not reach come first, and with them its days are asked of
        // every title. The titles it reached follow, about the days that came since.
        $parts = $asked === null ? [[$windows, $readThrough, 0]] : [
            [array_filter($windows, static fn(int $titleId): bool => $titleId > $asked->lastTitleId, ARRAY_FILTER_USE_KEY), $asked->through, $asked->lastTitleId],
            [array_filter($windows, static fn(int $titleId): bool => $titleId <= $asked->lastTitleId, ARRAY_FILTER_USE_KEY), $readThrough, 0],
        ];
        foreach ($parts as [$partWindows, $through, $lastAsked]) {
            $keeps = $keeps && $through !== null && $readThrough !== null && $through <= $readThrough;
            $part = $this->askInOrder($context, $titles, $kind, $held, $partWindows, self::dayEnd($dayNames[count($dayNames) - 1]), $keeps ? $through : null, $lastAsked, $check);
            $changed = [...$changed, ...$part['changed']];
            $keeps = $keeps && $part['whole'] && $marksDays;
            if ($keeps && $through !== null) {
                $this->markFeedCovered($context, self::dayEnd($through), forgetsAsks: true);
            }
        }
        $context->stats->unlistedDayTitles += count($changed);

        return $changed;
    }

    /**
     * Asks titles whether they changed, a chunk at a time in the order given, each over all its
     * windows before the next chunk starts, and fetches the ones that did.
     *
     * @param array<int, array{providerId: string, fetchedAt: string}> $held
     * @param array<int, list<array{0: string, 1: string}>> $windows The windows of each title, by title ID in ascending order.
     * @param string $daysEnd The instant the last of the days ended.
     * @param string|null $keptThrough The day through which each title counts as asked once its windows were, or null to keep nothing.
     * @param int $lastAsked The last title asked before these, or 0 for none.
     * @param \Closure(int): void $check Takes the number of titles each ask decided.
     * @return array{changed: list<int>, whole: bool} The titles that changed or whose answer failed, and whether every title was asked and each of those fetched.
     */
    private function askInOrder(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, MediaKind $kind, array $held, array $windows, string $daysEnd, ?string $keptThrough, int $lastAsked, \Closure $check): array
    {
        $changed = [];
        $unfetched = [];
        foreach (array_chunk($windows, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true) as $chunk) {
            $open = $chunk;
            // Only a pass that ended leaves a title undecided after its last window, and then no round follows.
            for ($round = 0; $open !== [] && !$context->pass->isOver(); $round++) {
                // This round's ask of each title still undecided, grouped by its window.
                $asks = [];
                foreach ($open as $titleId => $titleWindows) {
                    $asks[implode('..', $titleWindows[$round])][$titleId] = $held[$titleId]['providerId'];
                }
                foreach ($asks as $span => $ids) {
                    if ($context->pass->isOver()) {
                        return ['changed' => $changed, 'whole' => false];
                    }
                    [$first, $last] = explode('..', $span);
                    $answered = $context->pass->answeredRequests();
                    $found = [];
                    $decided = 0;
                    foreach ($titles->changedBetween($context->connection, $kind, $ids, $first, $last, $context->pass) as $titleId => $answer) {
                        // A failure as the pass ends tells of the provider rather than the title, which is asked again.
                        if ($answer->isFailure() && ($answer->getFailureReason() === MetadataProviderFailure::PassEnded || $context->pass->isOver())) {
                            continue;
                        }
                        if ($answer->isFailure() || $answer->getValue() === true) {
                            $found[$titleId] = true;
                        } elseif (count($open[$titleId]) !== $round + 1) {
                            continue;
                        }
                        unset($open[$titleId]);
                        $decided++;
                    }
                    $context->stats->requests += $context->pass->answeredRequests() - $answered;
                    $changed = [...$changed, ...array_keys($found)];
                    $unfetched += $this->fetchFound($context, $titles, $found, $daysEnd);
                    // It is kept before the line is written, because a Stop ends the process there.
                    if ($keptThrough !== null) {
                        $lastAsked = self::lastBefore(array_keys($chunk), $open) ?? $lastAsked;
                        $this->keepAsks($context, $kind, $lastAsked, $keptThrough, array_keys($unfetched));
                    }
                    $check($decided);
                }
            }
            if ($context->pass->isOver()) {
                return ['changed' => $changed, 'whole' => false];
            }
        }

        return ['changed' => $changed, 'whole' => $unfetched === []];
    }

    /**
     * The last title before the first one still to be asked, or null when that is the first of them.
     *
     * @param list<int> $titleIds
     * @param array<int, mixed> $open The titles still to be asked, by title ID.
     */
    private static function lastBefore(array $titleIds, array $open): ?int
    {
        $last = null;
        foreach ($titleIds as $titleId) {
            if (isset($open[$titleId])) {
                break;
            }
            $last = $titleId;
        }

        return $last;
    }

    /**
     * Keeps on the connection how far the asks came, so the next refresh goes on after them.
     *
     * @param int $lastTitleId The last title asked, or 0 when none was asked whole, which keeps nothing.
     * @param list<int> $changed The titles that changed and still wait to be fetched.
     */
    private function keepAsks(MetadataProviderSyncContext $context, MediaKind $kind, int $lastTitleId, string $through, array $changed): void
    {
        if ($lastTitleId === 0) {
            return;
        }
        $this->connectionRepository->mergeProperties($context->connectionId, [
            MetadataProviderTitleRepository::CHANGE_FEED_ASKED => [$kind->value => ['last_title' => $lastTitleId, 'through' => $through, 'changed' => $changed]],
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Fetches the titles a refresh has found before it asks others whether they changed, so a pass
     * that ends while it asks keeps them. Its line counts them, because a day of movies the provider
     * cannot list can name every movie of the library.
     *
     * @param array<int, bool> $force
     * @return bool Whether every one of them was worked.
     */
    private function fetchBeforeAsking(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $force, WorkProgressListener $progress): bool
    {
        $due = array_diff_key($force, $context->fetchedTitles);
        if ($due === []) {
            return true;
        }
        $total = count($due);
        $done = 0;
        $worked = true;
        LineChange::before($progress);
        self::fetchLine($progress, $done, $total);
        foreach (array_chunk($due, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, true) as $chunk) {
            if ($context->pass->isOver()) {
                return false;
            }
            $worked = $this->workChunk($context, $titles, $chunk) && $worked;
            $done += count($chunk);
            self::fetchLine($progress, $done, $total);
        }

        return $worked && !$context->pass->isOver();
    }

    /**
     * Fetches the titles one chunk of asks found, unless the pass ended with it, and gives back the
     * ones that hold no answer since the days ended because the pass ended or the database failed, so
     * the next refresh asks about them again. Any other the provider could not answer for is owed.
     *
     * @param array<int, true> $found
     * @param string $daysEnd The instant the last of the days ended.
     * @return array<int, true>
     */
    private function fetchFound(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $found, string $daysEnd): array
    {
        if ($found === [] || $context->pass->isOver()) {
            return $found;
        }
        $context->feedChanged += $found;
        $worked = $this->workChunk($context, $titles, $found);
        if ($worked && !$context->pass->isOver()) {
            return [];
        }
        $rows = $this->rows->rowsFor($context->connectionId, array_keys($found))->log($this->resultHandler, __METHOD__);
        $rows = $rows->isSuccess() ? $rows->getValue() : [];

        return array_filter($found, static function (int $titleId) use ($rows, $daysEnd): bool {
            $fetchedAt = ($rows[$titleId] ?? null)?->fetchedAt;

            return $fetchedAt === null || min($fetchedAt, $rows[$titleId]->episodesFetchedAt ?? $fetchedAt) < $daysEnd;
        }, ARRAY_FILTER_USE_KEY);
    }

    /** The line of the titles fetched before others are asked, with its own count, as {@see checkLine()} has. */
    private static function fetchLine(WorkProgressListener $progress, int $done, int $total): void
    {
        $count = new ProgressCount('Fetching the titles that changed', $done, $total, CountFormatter::noun($total, 'title', 'titles'));
        $progress->note('Fetching ' . $count->figure() . ' that changed', 0.0, $count);
    }

    /**
     * Says in the run's log that the provider cannot list today's changes of one kind, whose titles
     * the first refresh after the day ended asks about or fetches. It is logged at Info, because
     * nothing is lost and a refresh each hour would otherwise add a row to the Events page each hour.
     */
    private function leaveUntilTheDayEnds(MetadataProviderSyncContext $context, MediaKind $kind, string $day, string $detail): void
    {
        $this->logger->info(sprintf(
            '%s listed too many %s changes on %s to read them all. The day has not ended, so the first refresh after it ends, at midnight UTC, finds the %s that changed. %s',
            LogText::name($context->connection->name),
            $kind->value,
            DateFormatter::storedDay($day),
            $kind === MediaKind::Series ? 'series' : 'movies',
            $detail,
        ), LogCategory::forClass(self::class));
    }

    /**
     * The windows a title is asked over, each its first and last day: a window starts at the first
     * day left and ends at the last day within `$windowDays` of it.
     *
     * @param list<string> $days The days the title is asked about, oldest first.
     * @return list<array{0: string, 1: string}>
     */
    private static function askWindows(array $days, int $windowDays): array
    {
        $windows = [];
        $first = null;
        $last = null;
        $reach = '';
        foreach ($days as $day) {
            if ($first !== null && $day <= $reach) {
                $last = $day;
                continue;
            }
            if ($first !== null && $last !== null) {
                $windows[] = [$first, $last];
            }
            $first = $last = $day;
            $reach = (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->modify('+' . ($windowDays - 1) . ' days')->format('Y-m-d');
        }
        if ($first !== null && $last !== null) {
            $windows[] = [$first, $last];
        }

        return $windows;
    }

    /** The instant a UTC day, `Y-m-d`, ends, as the database stores a fetch. */
    private static function dayEnd(string $day): string
    {
        return (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
    }

    /**
     * The line of a day's check with its own count of the titles asked, as a walk inside the step
     * counts, so the count leaves the line when the next line, which has none, replaces it. The
     * count comes right after the verb, as "Checking 0 of 43 movies for Dec 20, 2026", because the
     * Task Dashboard's row shows the first two lines of the step's line, whose name leads it.
     */
    private static function checkLine(WorkProgressListener $progress, string $note, string $dayText, int $done, int $total, MediaKind $kind): void
    {
        $unit = $kind === MediaKind::Series ? 'series' : CountFormatter::noun($total, 'movie', 'movies');
        $count = new ProgressCount($note, $done, $total, $unit);
        $progress->note('Checking ' . $count->figure() . ' for ' . $dayText, 0.0, $count);
    }

    /**
     * Reads the ids the connection answered it holds no title under within the refetch age, so
     * the pass sends no request for them.
     */
    private function readConversionAbsences(MetadataProviderSyncContext $context): void
    {
        $since = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS * 86400);
        $misses = $this->conversionAbsences->missesSince($context->connectionId, $since)->log($this->resultHandler, __METHOD__);
        foreach ($misses->isSuccess() ? $misses->getValue() : [] as $key) {
            $context->conversions[$key] ??= '';
            $context->conversionAbsences[$key] = true;
        }
    }

    /**
     * Records each conversion the pass asked that the connection answered with no title. A title whose
     * NFO file names such an id of the provider's own owes a merge first, because the id fills it no more.
     */
    private function recordConversionAbsences(MetadataProviderSyncContext $context): void
    {
        $new = [];
        foreach ($context->conversions as $key => $providerId) {
            if ($providerId === '' && !isset($context->conversionAbsences[$key])) {
                $new[] = $key;
                $context->conversionAbsences[$key] = true;
            }
        }
        $own = $this->titlesRegistry->forType($context->connection->type)?->idScheme();
        if ($new !== [] && $own !== null && $this->unheldIds->answered($own, $new)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->conversionAbsences->record($context->connectionId, $new)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The instant every title the connection holds is covered through, or null when it holds
     * none and the feed was never read. A title is covered through its oldest fetch, and through
     * the feed's mark when that is later, so a feed never read starts at the oldest fetch.
     *
     * @return int|Result<never>|null
     */
    private function feedCoveredAt(MetadataProviderSyncContext $context): int|Result|null
    {
        $mark = $this->rows->changeFeedCoveredThrough($context->connectionId)->log($this->resultHandler, __METHOD__);
        if ($mark->isFailure()) {
            return $mark;
        }
        $oldest = $this->rows->oldestFetchedAt($context->connectionId)->log($this->resultHandler, __METHOD__);
        if ($oldest->isFailure()) {
            return $oldest;
        }
        $instants = array_filter([DbClock::parse($mark->getValue()), DbClock::parse($oldest->getValue())], is_int(...));

        return $instants === [] ? null : max($instants);
    }

    /**
     * Today's slice of the titles nearest the age limit, oldest first, sized by
     * {@see MetadataProviderRefetchSpread}. It reads the titles fetched on or after `$notBefore`
     * and within `METADATA_PROVIDER_REFETCH_SPREAD_DAYS` of the limit, so the change feed has the
     * rest of a title's life to refetch it first.
     *
     * @return list<int>
     */
    private function agedSlice(MetadataProviderSyncContext $context, string $notBefore, \DateTimeImmutable $limitDay): array
    {
        $before = $limitDay->modify('+' . SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS . ' days')->format('Y-m-d H:i:s');
        $days = $this->rows->titlesPerFetchDay($context->connectionId, $notBefore, $before)->log($this->resultHandler, __METHOD__);
        $slice = $days->isSuccess() ? MetadataProviderRefetchSpread::sliceSize($days->getValue(), $limitDay) : 0;
        if ($slice === 0) {
            return [];
        }
        $oldest = $this->rows->oldestFetchedTitleIds($context->connectionId, $notBefore, $before, $slice)->log($this->resultHandler, __METHOD__);

        return $oldest->isSuccess() ? $oldest->getValue() : [];
    }

    /**
     * Today's slice of the titles marked due when Tabularr started keeping facts the provider
     * already answered, sized by {@see MetadataProviderRefetchSpread} so each is fetched by its due
     * day and the library fills a slice a day. See docs/METADATA_PROVIDERS.md "Facts kept for the
     * media table".
     *
     * @return list<int>
     */
    private function factSlice(MetadataProviderSyncContext $context, \DateTimeImmutable $today): array
    {
        $days = $this->rows->titlesPerRefetchDueDay($context->connectionId)->log($this->resultHandler, __METHOD__);
        $slice = $days->isSuccess() ? MetadataProviderRefetchSpread::sliceSize($days->getValue(), $today) : 0;
        if ($slice === 0) {
            return [];
        }
        $due = $this->rows->refetchDueTitleIds($context->connectionId, $slice)->log($this->resultHandler, __METHOD__);

        return $due->isSuccess() ? $due->getValue() : [];
    }

    /** @param bool $forgetsAsks Whether every title was asked about the days before the instant, so no refresh goes on with them. */
    private function markFeedCovered(MetadataProviderSyncContext $context, string $instant, bool $forgetsAsks): void
    {
        $asks = $forgetsAsks ? [MetadataProviderTitleRepository::CHANGE_FEED_ASKED => null] : [];
        $this->connectionRepository->mergeProperties($context->connectionId, ['change_feed_through' => $instant, ...$asks])->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<MetadataProviderSyncStats> */
    private function finish(MetadataProviderSyncContext $context): Result
    {
        $stats = $context->stats;
        $this->countFailures($context, [], passEnds: true);
        $this->recordPass($context);
        // One warning per pass names the titles it could not look up, so the Events page holds one row.
        $failures = $stats->failureWarning($context->connection->name);
        if ($stats->endedBy === null && $failures !== '') {
            $this->logger->warning($failures, LogCategory::forClass(self::class));
        }
        if ($stats->endedBy !== null) {
            // No other scan asks again about a title that holds an answer, so only the next recheck reaches what this one did not.
            $resumes = $context->recheck ? NameMark::fromStars('The next *Deep Scan & Update* checks the titles it did not reach.') : 'The next run resumes.';
            $stats->endMessage = match ($stats->endedBy) {
                MetadataProviderFailure::KeyRefused  => $context->connection->name . ' refused its key. Enter a key of your own on the connection.',
                MetadataProviderFailure::Unreachable => $context->connection->name . ' stopped answering. ' . $resumes,
                MetadataProviderFailure::RateLimited => $context->connection->name . ' kept answering 429 after every retry. ' . $resumes,
                default                              => $context->connection->name . ' ended the pass.',
            };
            $this->logger->warning(trim($stats->summary($context->connection->name) . ' ' . $failures), LogCategory::forClass(self::class));
        }

        return Result::successWithObject($stats, $stats->summary($context->connection->name), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records how the pass ended, unless it got no answer and ran to its end or its scan stopped
     * it, which tell nothing about the provider and so leave the last record standing.
     */
    private function recordPass(MetadataProviderSyncContext $context): void
    {
        $pass = $context->pass;
        // A provider that did not answer, or refused the key, is named once in the scan's closing line.
        $unanswered = $pass->unansweredFailure();
        if ($unanswered !== null) {
            $this->runWatch?->notRead()?->failed($context->connection, $unanswered);
        }
        if (($pass->answers() === 0 && !$pass->isOver()) || $pass->isStopped()) {
            return;
        }
        $this->passes->record(
            $context->connectionId,
            ConnectionHealthLedger::fingerprint($context->connection),
            DbClock::now(),
            MetadataProviderPassOutcome::fromEndedBy($pass->endedBy()),
            $pass->answers(),
            $pass->throttledAnswers(),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * The order sources are asked for ids: the media managers first, then the media servers in
     * the precedence order.
     *
     * @return list<string>
     */
    private function sourceOrder(): array
    {
        return self::sourceOrderOf($this->precedence);
    }

    /**
     * The order sources are asked for ids under a precedence: the media managers first, then
     * the media servers in its order.
     *
     * @return list<string>
     */
    public static function sourceOrderOf(MetadataSourcePrecedence $precedence): array
    {
        $order = [MetadataSource::SERVARR];
        foreach ($precedence->resolveValues() as $source) {
            if (MediaServerService::tryFrom($source) !== null) {
                $order[] = $source;
            }
        }

        return $order;
    }

    /** @return list<TitleName> */
    private static function namesOf(MetadataProviderTitle $title): array
    {
        $names = [new TitleName(TitleNameKind::Original, $title->originalTitle)];
        foreach ($title->alternateTitles as $alternate) {
            $names[] = new TitleName(TitleNameKind::Alternate, $alternate);
        }

        return TitleName::distinct($names, $title->title);
    }

    /** The line of the titles a provider failed too often, which are no longer owed a fetch. */
    private static function settledLine(string $connection, int $titles): string
    {
        return sprintf(
            NameMark::fromStars('%s answered %s with a failure %d times, so %s no longer owed. *Scan & Update* asks for %s again.'),
            LogText::name($connection),
            CountFormatter::withNoun($titles, 'title', 'titles'),
            SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT,
            CountFormatter::noun($titles, 'it is', 'they are'),
            CountFormatter::noun($titles, 'it', 'them'),
        );
    }
}
