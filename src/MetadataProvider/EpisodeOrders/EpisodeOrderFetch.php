<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * Fetches and scores every order TMDB and TVDB offer for one series, as Fetch Other Orders on
 * Metadata Matches and Look for New Orders in Set Episode Order in Media Servers ask a person to, and
 * the orders not held yet of every series of the library, as the Fetch Other Orders task does. Each
 * provider is asked through its first connection that is on, and a provider that holds no ID of the
 * series is left out.
 */
readonly class EpisodeOrderFetch
{
    /** The providers asked, in the order they are asked, each with the column of the series row that holds its ID. */
    private const array PROVIDERS = [
        ['scheme' => ExternalIdScheme::Tmdb, 'column' => 'tmdb_provider_id'],
        ['scheme' => ExternalIdScheme::Tvdb, 'column' => 'tvdb_provider_id'],
    ];

    public function __construct(
        private EpisodeOrderRepository $orders,
        private EpisodeOrderLists $lists,
        private EpisodeOrderUpkeep $upkeep,
        private MetadataProviderTitlesRegistry $titles,
        private MetadataProviderEpisodesRegistry $episodes,
        private ProviderAvailability $availability,
        private ConnectionRepository $connectionRepository,
        private MetadataChoiceResolver $metadataChoices,
    ) {}

    /** Whether a TMDB or TVDB connection is turned on that can fetch the orders. */
    public function available(): bool
    {
        return array_any(self::PROVIDERS, fn(array $provider): bool => $this->availableFor($provider['scheme']));
    }

    /** Whether a connection of the provider of this id scheme is turned on that can fetch its orders. */
    public function availableFor(ExternalIdScheme $scheme): bool
    {
        $service = $this->service($scheme);

        return $service !== '' && $this->availability->usableConnections($service) !== [];
    }

    /**
     * Fetches and scores every order TMDB and TVDB offer for the series, each order a provider
     * answered kept and each it did not answer recorded with its reason. A provider that fails
     * leaves what the other answered kept.
     *
     * A run over many series passes `$notRead`, which collects each provider that did not answer
     * with the kind of failure, so the run's message names it once rather than once for each
     * series. A provider already in it is not asked again, and its failure is not among the
     * problems this returns.
     *
     * Set Episode Order in Media Servers passes `$only`, the provider a Jellyfin or Emby server reads
     * the series from, because it needs that provider's orders alone, and the other is not asked.
     *
     * @return Result<list<string>> The names of the providers whose orders were fetched, such as
     *                              TMDB and TVDB, which is empty when every provider was left
     *                              out, or a failure that says why nothing or not everything was
     *                              fetched.
     */
    public function fetch(int $titleId, ?ConnectionsNotRead $notRead = null, ?ExternalIdScheme $only = null): Result
    {
        $found = $this->orders->seriesRow($this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb), $titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $row = is_array($found->getValue()) ? $found->getValue() : [];
        // The names the orders hold are in the language the title's own episodes are asked in.
        $choices = $this->metadataChoices->forTitles([$titleId]);
        if ($choices->isFailure()) {
            return Result::databaseFailure($choices->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $chosen = $choices->getValue()->for($titleId);
        $locale = new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry);
        $fetched = [];
        $problems = [];
        $asked = false;
        foreach (self::PROVIDERS as $provider) {
            $providerId = RowCast::string($row[$provider['column']] ?? null);
            if ($providerId === '' || !$this->availableFor($provider['scheme']) || ($only !== null && $provider['scheme'] !== $only)) {
                continue;
            }
            $asked = true;
            $connection = $this->connectionFor($provider['scheme']);
            if ($connection !== null && $notRead?->has($connection->name) === true) {
                continue;
            }
            $done = $this->fetchFrom($provider['scheme'], $providerId, $titleId, $locale, $notRead);
            if ($done->isFailure() && $done->isDatabaseFailure()) {
                return $done;
            }
            if ($done->isFailure() && $connection !== null && $notRead?->has($connection->name) === true) {
                continue;
            }
            if ($done->isFailure()) {
                $problems[] = ReaderMessage::of($done);
            } else {
                $fetched[] = self::label($this->service($provider['scheme']));
            }
        }
        if (!$asked) {
            return Result::invalidArgumentFailure('Neither TMDB nor TVDB has orders of this series to fetch.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $scored = $this->upkeep->score([$titleId]);
        if ($scored->isFailure()) {
            return Result::databaseFailure($scored->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // Each order that failed has a line of its own with the reason.
        return $problems === []
            ? Result::successWithArray($fetched, 'Episode orders fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::dependencyFailure(implode(' ', $problems), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The series of the provider of this scheme whose orders were never fetched or expired, which
     * Fetch Other Orders over the library fetches, or 0 when no connection of it is on.
     */
    public function countMissing(ExternalIdScheme $scheme): int
    {
        $connectionId = $this->connectionIdFor($scheme);
        if ($connectionId === null) {
            return 0;
        }
        $count = $this->orders->countSeriesWithoutLists($connectionId);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * The series of the provider of this scheme that still wait for an answer from it, because their
     * orders were never kept or one of them failed and is asked for again, or 0 when no connection
     * of it is on.
     */
    public function countAwaiting(ExternalIdScheme $scheme): int
    {
        $connectionId = $this->connectionIdFor($scheme);
        if ($connectionId === null) {
            return 0;
        }
        $count = $this->orders->countSeriesAwaitingAnswers($connectionId);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * Fetches, for Fetch Other Orders over the library, the orders not held yet of the next page of
     * series whose orders were never fetched, after the title `$after`, from the provider of this
     * scheme. The page's records are read in one call and its orders in another, so they run at the
     * client's concurrency, and Aired is left out of a series whose files fit it, because its
     * episodes are the provider's episodes Tabularr holds. A series whose record did not answer is
     * left for a later run, and one whose record the provider says it does not hold has answered,
     * because it has no orders to fetch.
     *
     * @return Result<array{last: int, series: int, fetched: list<int>, requests: int, stopped: bool, failure: ConnectionFailure|null}> The
     *         last title of the page, 0 when none was left, how many series the page held and the
     *         titles whose orders were kept, the requests sent, whether the provider ended the run,
     *         and why the provider could not be read when it ended the run by not answering or by
     *         refusing the key, or answered none of the page's requests.
     */
    public function fetchMissingPage(ExternalIdScheme $scheme, int $after, int $limit): Result
    {
        $service = $this->service($scheme);
        $connection = $this->availability->usableConnections($service)[0] ?? null;
        $titles = $this->titles->forType($service);
        $episodes = $this->episodes->forType($service);
        $connectionId = $this->connectionIdFor($scheme);
        if ($connection === null || $titles === null || $episodes === null || $connectionId === null) {
            return Result::invalidArgumentFailure(self::label($service) . ' is not connected, so it has no orders to fetch.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $page = $this->orders->seriesWithoutLists($connectionId, $after, $limit);
        if ($page->isFailure()) {
            return $page;
        }
        $series = $page->getValue();
        if ($series === []) {
            return Result::successWithArray(['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null]);
        }
        $titleIds = array_keys($series);
        $choices = $this->metadataChoices->forTitles($titleIds);
        $fit = $this->orders->notFittingAired($titleIds, $connectionId);
        if ($choices->isFailure() || $fit->isFailure()) {
            return Result::databaseFailure($choices->isFailure() ? $choices->getMessage() : $fit->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $notFitting = array_fill_keys($fit->getValue(), true);
        $locales = [];
        $requests = [];
        foreach ($series as $titleId => $providerId) {
            $chosen = $choices->getValue()->for($titleId);
            $locales[$titleId] = new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry);
            $requests[] = ['kind' => MediaKind::Series, 'id' => $providerId, 'locale' => $locales[$titleId]];
        }
        $pass = new MetadataProviderPass();
        $answers = $titles->titles($connection, $requests, $pass);
        $jobs = [];
        foreach ($titleIds as $index => $titleId) {
            $answer = $answers[$index] ?? null;
            $title = $answer !== null && $answer->isSuccess() ? $answer->getValue() : null;
            $gone = $answer !== null && $answer->isFailure() && $answer->getFailureReason() === MetadataProviderFailure::NotFound ? $this->orders->markRecordGone($titleId, $connectionId) : null;
            if ($gone !== null && $gone->isFailure()) {
                return Result::databaseFailure($gone->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            if ($title instanceof MetadataProviderTitle) {
                $jobs[] = ['titleId' => $titleId, 'title' => $title, 'locale' => $locales[$titleId], 'ask' => EpisodeOrderAsk::Missing, 'withoutAired' => !isset($notFitting[$titleId]), 'always' => true];
            }
        }
        $done = $this->lists->fetchMany($connection, $connectionId, $episodes, $pass, $jobs);

        return Result::successWithArray([
            'last'     => max($titleIds),
            'series'   => count($titleIds),
            'fetched'  => array_values(array_diff($done['fetched'], $done['waiting'])),
            'requests' => count($requests) + $done['requests'],
            'stopped'  => $pass->isOver(),
            'failure'  => $pass->unansweredFailure(),
        ], 'Episode orders fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The connection of the provider of this id scheme that a fetch asks, or null for none. */
    public function connectionFor(ExternalIdScheme $scheme): ?Connection
    {
        $service = $this->service($scheme);

        return $service === '' ? null : ($this->availability->usableConnections($service)[0] ?? null);
    }

    /** The row id of the first connection of the provider of this scheme that is on, or null for none. */
    private function connectionIdFor(ExternalIdScheme $scheme): ?int
    {
        $connection = $this->availability->usableConnections($this->service($scheme))[0] ?? null;
        $id = $connection === null ? null : $this->connectionRepository->getIdByConfigKey($connection->id);

        return $id !== null && $id->isSuccess() ? $id->getValue() : null;
    }

    /**
     * Fetches one provider's orders of the series and keeps what answered, scoring left to the
     * caller. A provider that did not answer goes into `$notRead` with the kind of failure.
     *
     * @return Result<null>
     */
    private function fetchFrom(ExternalIdScheme $scheme, string $providerId, int $titleId, MetadataProviderLocale $locale, ?ConnectionsNotRead $notRead): Result
    {
        $service = $this->service($scheme);
        $label = self::label($service);
        $connection = $this->availability->usableConnections($service)[0] ?? null;
        $titles = $this->titles->forType($service);
        $episodes = $this->episodes->forType($service);
        if ($connection === null || $titles === null || $episodes === null) {
            return Result::invalidArgumentFailure($label . ' has no orders of this series to fetch.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $connectionId = $this->connectionRepository->getIdByConfigKey($connection->id);
        if ($connectionId->isFailure()) {
            return Result::databaseFailure($connectionId->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $pass = new MetadataProviderPass();
        $answer = $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => $providerId, 'locale' => $locale]], $pass)[0] ?? null;
        $failure = $pass->unansweredFailure() ?? ($answer?->isFailure() === true ? ConnectionFailure::of($answer) : null);
        if ($notRead !== null && $failure !== null && $answer?->isSuccess() !== true) {
            $notRead->failed($connection, $failure);
        }
        if ($answer?->isFailure() === true) {
            return Result::dependencyFailure(ReaderMessage::of($answer), LogLevel::Notice)->withCause($answer)->withCategory(LogCategory::forClass(self::class));
        }
        $title = $answer?->getValue();
        if (!$title instanceof MetadataProviderTitle) {
            return Result::dependencyFailure($label . ' did not answer.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $fetched = $this->lists->fetch($connection, $connectionId->getValue(), $episodes, $locale, $pass, $titleId, $title, EpisodeOrderAsk::Every);
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $failure = $pass->unansweredFailure();
        if ($notRead !== null && $failure !== null && !$fetched->getValue()->complete) {
            $notRead->failed($connection, $failure);
        }

        return $fetched->getValue()->complete
            ? Result::success('Episode orders fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::dependencyFailure($label . ' ended the fetch before every order was asked for. Those that answered are kept.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    private function service(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }

    private static function label(string $service): string
    {
        return ConnectionTypes::find($service)->label ?? $service;
    }
}
