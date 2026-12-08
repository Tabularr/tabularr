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
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * Fetches every order a provider offers for a series, so the files can be scored in each.
 *
 * TMDB and TVDB are asked, each in its own pass, because a person can number a series by an order
 * of either. A pass asks for the series it fetched whose files do not fit the provider's Aired
 * order, and a person for the one they open, so a series that fits costs no request. An order that
 * answers is kept whatever the others do, and one that fails waits, longer after each failure, as a
 * fetch the app owes does. It has its own wait, because a scan that finds a title starts an owed
 * fetch's count again.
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
     * asked for, or failed and have waited. A pass fetches one even when its stored answer is
     * current.
     *
     * @param list<int> $titleIds
     * @return array<int, true>
     */
    public function due(MetadataProviderSyncContext $context, array $titleIds): array
    {
        if (!$this->serves($context->connection->type)) {
            return [];
        }
        $due = $this->repository->due($titleIds, $context->connectionId)->log($this->resultHandler, __METHOD__);

        return $due->isSuccess() ? array_fill_keys($due->getValue(), true) : [];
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
     * Fetches the orders of the series a pass fetched that do not fit the Aired order. Their maps
     * are built first, because a new list of episodes says nothing of the files until then.
     *
     * @param list<array{titleId: int, title: MetadataProviderTitle}> $jobs
     * @param array<int, EpisodeOrderAsk> $asks What to ask for of a series, keyed by title, every due order where none is given.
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
        $fetched = [];
        $waiting = [];
        foreach ($jobs as $job) {
            if (!isset($wanted[$job['titleId']])) {
                continue;
            }
            if ($context->pass->isOver()) {
                $waiting[] = $job['titleId'];
                continue;
            }
            $asked = $this->fetch($context->connection, $context->connectionId, $service, $context->localeFor($job['titleId']), $context->pass, $job['titleId'], $job['title'], $asks[$job['titleId']] ?? EpisodeOrderAsk::Due, $context->recheck)->log($this->resultHandler, __METHOD__);
            if ($asked->isFailure()) {
                continue;
            }
            $context->stats->requests += $asked->getValue()->requests;
            $fetched[] = $job['titleId'];
            if (!$asked->getValue()->complete) {
                $waiting[] = $job['titleId'];
            }
        }
        if ($fetched !== []) {
            $this->upkeep->score($fetched)->log($this->resultHandler, __METHOD__);
        }

        return $waiting;
    }

    /**
     * Fetches one series' orders and keeps what answered. An order that fails keeps what is stored
     * of it and waits before it is asked again, and one the pass ended before keeps it too.
     *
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
    ): Result {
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
            if (self::asks($ask, $held[$order->order->value . ':' . $order->id] ?? null)) {
                $requests[] = ['id' => $title->providerId, 'order' => $order, 'seasons' => $title->seasonNumbers, 'locale' => $locale, 'placesOnly' => true];
            }
        }
        $answered = $requests === [] ? [] : $service->episodes($connection, $requests, $pass);
        $lists = [];
        $gone = [];
        $failed = [];
        $complete = true;
        foreach ($requests as $index => $request) {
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
        $known = $title->episodeOrdersWhole ? $offered : [...$offered, ...array_map(
            static fn(StoredEpisodeOrder $order): MetadataProviderEpisodeOrder => new MetadataProviderEpisodeOrder($order->order, $order->name, $order->orderId),
            $stored->getValue(),
        )];
        $answers = new EpisodeOrderAnswers($known, $lists, $gone, $failed, $complete, count($requests));
        $kept = $this->repository->keep($titleId, $connectionId, $connection->type, $answers, $recheck);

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
