<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * Fetches every order a provider offers for a series, so the files can be scored in each.
 *
 * TMDB and TVDB are asked, each in its own pass, because a person can number a series by an order
 * of either. Every series holds every order its providers offer: a pass that fetches a series asks
 * for each order it does not hold, so a new series gets them all from the scan that finds it, and a
 * series that holds them costs no request. A series the provider's change feed lists is asked for
 * each again, so an airing show's orders follow its new episodes and an ended show's are fetched
 * once. Aired is left out of a series whose files fit it, because its episodes are the provider's
 * episodes the pass stores already. A person asks for the one series they open, and Fetch Other
 * Orders for every series of the library. One call asks for every order of a slice, so they run at
 * the client's concurrency. An order that answers is kept whatever the others do, and one that
 * fails waits, longer after each failure, as a fetch the app owes does. It has its own wait,
 * because a scan that finds a title starts an owed fetch's count again.
 *
 * @phpstan-type OrderFetchPlan array{titleId: int, title: MetadataProviderTitle, stored: list<StoredEpisodeOrder>, offered: list<MetadataProviderEpisodeOrder>, requests: list<array{id: string, order: MetadataProviderEpisodeOrder, seasons: list<int>, locale: MetadataProviderLocale, placesOnly: bool}>}
 */
class EpisodeOrderLists
{
    public function __construct(
        private readonly EpisodeOrderRepository $repository,
        private readonly EpisodeOrderUpkeep $upkeep,
        private readonly EpisodeMapBuilder $map,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether the provider's orders are scored. */
    public function serves(string $service): bool
    {
        return self::servesScheme($this->titles->forType($service)?->idScheme());
    }

    /** Whether the orders of a provider of this id scheme are fetched and scored, which TMDB's and TVDB's are. */
    public static function servesScheme(?ExternalIdScheme $scheme): bool
    {
        return $scheme === ExternalIdScheme::Tmdb || $scheme === ExternalIdScheme::Tvdb;
    }

    /**
     * The series among these that do not fit the Aired order and whose other orders were never
     * asked for, or failed and have waited, and those a media server shows in an order of the
     * provider that is not held yet. A pass fetches one even when its stored answer is current.
     *
     * @param list<int> $titleIds
     * @return array<int, true>
     */
    public function due(MetadataProviderSyncContext $context, array $titleIds): array
    {
        $scheme = $this->titles->forType($context->connection->type)?->idScheme();
        if ($scheme === null || !self::servesScheme($scheme)) {
            return [];
        }
        $due = $this->repository->due($titleIds, $context->connectionId)->log($this->resultHandler, __METHOD__);
        $shown = $this->repository->shownUnheld($titleIds, $context->connectionId, $scheme)->log($this->resultHandler, __METHOD__);

        return ($due->isSuccess() ? array_fill_keys($due->getValue(), true) : []) + ($shown->isSuccess() ? array_fill_keys(array_keys($shown->getValue()), true) : []);
    }

    /**
     * Every series of the connection with an order whose wait after a failure is over, for a pass
     * to add to its titles.
     *
     * @return list<int>
     */
    public function retriesDue(MetadataProviderSyncContext $context): array
    {
        if (!$this->serves($context->connection->type)) {
            return [];
        }
        $due = $this->repository->retriesDue($context->connectionId)->log($this->resultHandler, __METHOD__);

        return $due->isSuccess() ? $due->getValue() : [];
    }

    /**
     * Fetches the orders of the series a pass fetched. A series whose files do not fit the Aired
     * order is asked for every order that is due, and any other for each order it does not hold but
     * Aired, which costs no request once it holds them. A series the provider's change
     * feed lists asks for each again, through `$asks`. Their maps are built first, because a new list
     * of episodes says nothing of the files until then.
     *
     * @param list<array{titleId: int, title: MetadataProviderTitle}> $jobs
     * @param array<int, EpisodeOrderAsk> $asks What to ask for of a series, keyed by title: every due
     *                                         order of one that does not fit where none is given, and
     *                                         the missing orders of any other.
     * @return list<int> The series the pass ended before.
     */
    public function fetchForPass(MetadataProviderSyncContext $context, MetadataProviderEpisodes $service, array $jobs, array $asks = []): array
    {
        if (!$this->serves($context->connection->type) || $jobs === []) {
            return [];
        }
        $titleIds = array_map(static fn(array $job): int => $job['titleId'], $jobs);
        $built = $this->map->rebuild($titleIds)->log($this->resultHandler, __METHOD__);
        $due = $built->isFailure() ? $built : $this->repository->notFittingAired($titleIds, $context->connectionId)->log($this->resultHandler, __METHOD__);
        if ($due->isFailure()) {
            return [];
        }
        $wanted = array_fill_keys($due->getValue(), true);
        // A series that fits asks only while its orders were never fetched or expired, or a media
        // server shows it in an order it does not hold, so an order that answers with no episodes
        // is not asked for again by each pass.
        $fitting = array_values(array_diff($titleIds, array_keys($wanted)));
        $listed = $this->repository->listsFetched($fitting, $context->connectionId)->log($this->resultHandler, __METHOD__);
        $settled = $listed->isSuccess() ? array_fill_keys($listed->getValue(), true) : array_fill_keys($fitting, true);
        $scheme = $this->titles->forType($context->connection->type)?->idScheme();
        $shown = $scheme === null || $settled === [] ? null : $this->repository->shownUnheld(array_keys($settled), $context->connectionId, $scheme)->log($this->resultHandler, __METHOD__);
        foreach ($shown !== null && $shown->isSuccess() ? array_keys($shown->getValue()) : [] as $titleId) {
            unset($settled[$titleId]);
        }
        $waiting = [];
        $chosen = [];
        foreach ($jobs as $job) {
            if ($context->pass->isOver()) {
                $waiting[] = $job['titleId'];
                continue;
            }
            $notFitting = isset($wanted[$job['titleId']]);
            $ask = $asks[$job['titleId']] ?? ($notFitting ? EpisodeOrderAsk::Due : EpisodeOrderAsk::Missing);
            if (!$notFitting && $ask !== EpisodeOrderAsk::Every && isset($settled[$job['titleId']])) {
                continue;
            }
            $chosen[] = ['titleId' => $job['titleId'], 'title' => $job['title'], 'locale' => $context->localeFor($job['titleId']), 'ask' => $ask, 'withoutAired' => !$notFitting, 'always' => $notFitting];
        }
        $done = $this->fetchMany($context->connection, $context->connectionId, $service, $context->pass, $chosen, $context->recheck);
        $context->stats->requests += $done['requests'];

        return [...$waiting, ...$done['waiting']];
    }

    /**
     * Fetches the orders of several series, every request of them in one call, so they run at the
     * client's concurrency rather than one series at a time, keeps what answered, and scores the
     * series. A job that is not `always` and has nothing to ask for costs nothing and is not kept.
     *
     * @param list<array{titleId: int, title: MetadataProviderTitle, locale: MetadataProviderLocale, ask: EpisodeOrderAsk, withoutAired: bool, always: bool}> $jobs
     * @return array{fetched: list<int>, waiting: list<int>, requests: int} The series kept, those the
     *         provider or the pass ended before every order was asked, and the requests sent.
     */
    public function fetchMany(Connection $connection, int $connectionId, MetadataProviderEpisodes $service, MetadataProviderPass $pass, array $jobs, bool $recheck = false): array
    {
        $plans = [];
        $requests = [];
        foreach ($jobs as $job) {
            $plan = $this->plan($connectionId, $job['locale'], $job['titleId'], $job['title'], $job['ask'], $job['withoutAired'])->log($this->resultHandler, __METHOD__);
            if ($plan->isFailure() || (!$job['always'] && $plan->getValue()['requests'] === [])) {
                continue;
            }
            $plans[] = ['plan' => $plan->getValue(), 'from' => count($requests)];
            $requests = [...$requests, ...$plan->getValue()['requests']];
        }
        $answered = $requests === [] ? [] : $service->episodes($connection, $requests, $pass);
        $fetched = [];
        $waiting = [];
        foreach ($plans as ['plan' => $plan, 'from' => $from]) {
            $mine = [];
            foreach (array_keys($plan['requests']) as $index) {
                if (isset($answered[$from + $index])) {
                    $mine[$index] = $answered[$from + $index];
                }
            }
            $asked = $this->settle($connection, $connectionId, $plan, $mine, $recheck)->log($this->resultHandler, __METHOD__);
            if ($asked->isFailure()) {
                continue;
            }
            $fetched[] = $plan['titleId'];
            if (!$asked->getValue()->complete) {
                $waiting[] = $plan['titleId'];
            }
        }
        if ($fetched !== []) {
            $this->upkeep->score($fetched)->log($this->resultHandler, __METHOD__);
        }

        return ['fetched' => $fetched, 'waiting' => $waiting, 'requests' => count($requests)];
    }

    /**
     * Fetches one series' orders and keeps what answered. An order that fails keeps what is stored
     * of it and waits before it is asked again, and one the pass ended before keeps it too.
     *
     * @param bool $withoutAired Whether the provider's Aired order is left out, for a series whose
     *                           files fit it, because its episodes are the provider's episodes
     *                           Tabularr holds already.
     * @return Result<EpisodeOrderAnswers>
     */
    public function fetch(
        Connection $connection,
        int $connectionId,
        MetadataProviderEpisodes $service,
        MetadataProviderLocale $locale,
        MetadataProviderPass $pass,
        int $titleId,
        MetadataProviderTitle $title,
        EpisodeOrderAsk $ask,
        bool $recheck = false,
        bool $withoutAired = false,
    ): Result {
        $plan = $this->plan($connectionId, $locale, $titleId, $title, $ask, $withoutAired);
        if ($plan->isFailure()) {
            return $plan;
        }
        $requests = $plan->getValue()['requests'];

        return $this->settle($connection, $connectionId, $plan->getValue(), $requests === [] ? [] : $service->episodes($connection, $requests, $pass), $recheck);
    }

    /**
     * What one series' fetch asks for: each order the record offers that the ask covers, with what
     * is stored of the series.
     *
     * @return Result<OrderFetchPlan>
     */
    private function plan(int $connectionId, MetadataProviderLocale $locale, int $titleId, MetadataProviderTitle $title, EpisodeOrderAsk $ask, bool $withoutAired): Result
    {
        $stored = $this->repository->storedFor($titleId, $connectionId);
        if ($stored->isFailure()) {
            return Result::databaseFailure($stored->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $held = [];
        foreach ($stored->getValue() as $order) {
            $held[$order->value()] = $order;
        }
        $offered = array_slice($title->episodeOrders, 0, SettingsRegistry::EPISODE_ORDERS_PER_TITLE);
        $requests = [];
        foreach ($offered as $order) {
            if (!($withoutAired && $order->order === EpisodeOrder::Aired && $order->id === '') && self::asks($ask, $held[$order->order->value . ':' . $order->id] ?? null)) {
                $requests[] = ['id' => $title->providerId, 'order' => $order, 'seasons' => $title->seasonNumbers, 'locale' => $locale, 'placesOnly' => true];
            }
        }

        return Result::successWithArray(['titleId' => $titleId, 'title' => $title, 'stored' => $stored->getValue(), 'offered' => $offered, 'requests' => $requests]);
    }

    /**
     * Keeps what the provider answered for one series' planned requests.
     *
     * @param OrderFetchPlan $plan
     * @param array<int, Result<MetadataProviderEpisodeList>> $answered Keyed as the plan's requests.
     * @return Result<EpisodeOrderAnswers>
     */
    private function settle(Connection $connection, int $connectionId, array $plan, array $answered, bool $recheck): Result
    {
        $lists = [];
        $gone = [];
        $failed = [];
        $complete = true;
        foreach ($plan['requests'] as $index => $request) {
            $answer = $answered[$index] ?? null;
            $reason = $answer?->isFailure() === true ? $answer->getFailureReason() : null;
            // A recheck the provider throttles or drops keeps the stored order as it was, failure count included.
            if ($answer === null || ($reason instanceof MetadataProviderFailure && ($recheck ? $reason->leavesARecheckedTitleAsItWas() : $reason->saysNothingOfTheTitle()))) {
                $complete = false;
            } elseif ($reason === MetadataProviderFailure::NotFound) {
                $gone[] = $request['order'];
            } elseif ($answer->isFailure()) {
                $answer->log($this->resultHandler, __METHOD__);
                $failed[] = ['order' => $request['order'], 'reason' => ReaderMessage::of($answer)];
            } elseif ($answer->getValue() instanceof MetadataProviderEpisodeList && $answer->getValue()->episodes !== []) {
                $lists[] = $answer->getValue();
            }
        }
        // A record that leaves its orders out says nothing of those it named before.
        $known = $plan['title']->episodeOrdersWhole ? $plan['offered'] : [...$plan['offered'], ...array_map(
            static fn(StoredEpisodeOrder $order): MetadataProviderEpisodeOrder => new MetadataProviderEpisodeOrder($order->order, $order->name, $order->orderId),
            $plan['stored'],
        )];
        $answers = new EpisodeOrderAnswers($known, $lists, $gone, $failed, $complete, count($plan['requests']));
        $kept = $this->repository->keep($plan['titleId'], $connectionId, $connection->type, $answers, $recheck);

        return $kept->isFailure()
            ? Result::databaseFailure($kept->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::successWithObject($answers, 'Episode orders fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private static function asks(EpisodeOrderAsk $ask, ?StoredEpisodeOrder $held): bool
    {
        return match ($ask) {
            EpisodeOrderAsk::Every   => true,
            EpisodeOrderAsk::Due     => $held === null || !$held->waits(DbClock::now()),
            EpisodeOrderAsk::Missing => $held === null || ($held->failure !== '' && !$held->waits(DbClock::now())),
        };
    }
}
