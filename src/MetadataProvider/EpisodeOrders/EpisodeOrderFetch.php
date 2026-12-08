<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * Fetches and scores every order TMDB and TVDB offer for one series, as Fetch Other Orders on
 * Metadata Matches and Look for New Orders in Set Episode Order in Media Servers ask a person to. A pass
 * fetches a provider's orders only for a series that does not fit that provider's Aired order, so
 * this is how a person asks for the orders of any other. Each provider is asked through its first
 * connection that is on, and a provider that holds no ID of the series is left out.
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
     * @return Result<list<string>> The names of the providers whose orders were fetched, such as
     *                              TMDB and TVDB, or a failure that says why nothing or not
     *                              everything was fetched.
     */
    public function fetch(int $titleId): Result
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
            if ($providerId === '' || !$this->availableFor($provider['scheme'])) {
                continue;
            }
            $asked = true;
            $done = $this->fetchFrom($provider['scheme'], $providerId, $titleId, $locale);
            if ($done->isFailure() && $done->isDatabaseFailure()) {
                return $done;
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
     * Fetches one provider's orders of the series and keeps what answered, scoring left to the
     * caller.
     *
     * @return Result<null>
     */
    private function fetchFrom(ExternalIdScheme $scheme, string $providerId, int $titleId, MetadataProviderLocale $locale): Result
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
