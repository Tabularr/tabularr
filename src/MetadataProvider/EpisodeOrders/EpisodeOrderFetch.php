<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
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
 * Fetches and scores every TMDB order of one series, as Fetch Orders on Metadata Matches and Look
 * for New Orders in Set Episode Order in Plex ask a person to. A pass fetches them only for a series
 * that does not fit the Aired order, so this is how a person asks for the orders of any other.
 */
readonly class EpisodeOrderFetch
{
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

    /** Whether a TMDB connection is turned on that can fetch the orders. */
    public function available(): bool
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);

        return $tmdb !== '' && $this->availability->usableConnections($tmdb) !== [];
    }

    /**
     * Fetches and scores every TMDB order of the series, each order TMDB answered kept and each it
     * did not answer recorded with its reason.
     *
     * @return Result<string> An empty string, or a failure that says why nothing or not everything was fetched.
     */
    public function fetch(int $titleId): Result
    {
        $tmdb = $this->service(ExternalIdScheme::Tmdb);
        $found = $this->orders->seriesRow($tmdb, $this->service(ExternalIdScheme::Tvdb), $titleId);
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

    private function service(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }
}
