<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\DurationFormatter;
use App\Library\MetadataChoices\MetadataChoiceSet;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\Web\Repositories\MetadataChoiceProviderRow;

/**
 * The metadata provider fetches a title's choices make due, and about how many requests they are. A
 * title is due where a provider holds an answer asked in another language or country, or episodes in
 * another order.
 */
final readonly class MetadataChoiceRequests
{
    /** The seasons one TMDB request answers. */
    private const int TMDB_SEASONS = 20;

    /** The episodes one TheTVDB request answers. */
    private const int TVDB_EPISODES = 500;

    /** The requests a second a provider answers, for the time a large save takes. */
    private const int PER_SECOND = 20;

    public function __construct(
        private ProviderAvailability $availability,
        private MetadataProviderTitlesRegistry $titles,
    ) {}

    /**
     * The titles each usable provider has to be asked for again, and the requests that takes.
     *
     * @param array<int, list<MetadataChoiceProviderRow>> $rows Keyed by title id.
     * @param array<int, list<string>> $moved The providers whose episode order moves, keyed by title id.
     * @return array<string, array{titles: list<int>, requests: int}> Keyed by provider type, in catalog order.
     */
    public function due(array $rows, MetadataChoiceSet $choices, array $moved = []): array
    {
        $due = [];
        foreach ($this->services() as $service) {
            $titles = [];
            $requests = 0;
            foreach ($rows as $titleId => $held) {
                $row = array_find($held, static fn(MetadataChoiceProviderRow $row): bool => $row->service === $service);
                $chosen = $choices->for($titleId);
                if ($row === null || (!in_array($service, $moved[$titleId] ?? [], true)
                    && $row->row->askedIn(new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry)))) {
                    continue;
                }
                $titles[] = $titleId;
                $requests += $this->requestsOf($service, $row);
            }
            if ($titles !== []) {
                $due[$service] = ['titles' => $titles, 'requests' => $requests];
            }
        }

        return $due;
    }

    /**
     * The metadata provider types with a usable connection, in catalog order.
     *
     * @return list<string>
     */
    public function services(): array
    {
        return array_values(array_filter(
            ConnectionRole::MetadataProvider->types(),
            fn(string $type): bool => $this->titles->forType($type) !== null && $this->availability->usableConnections($type) !== [],
        ));
    }

    /** About how long the requests take. */
    public static function duration(int $requests): string
    {
        $minutes = intdiv($requests, self::PER_SECOND * 60);

        return match (true) {
            $minutes < 1 => 'less than a minute',
            $minutes === 1 => 'about a minute',
            default => 'about ' . DurationFormatter::words($minutes * 60),
        };
    }

    /**
     * The title's own request, and those of its episodes, at TMDB of each order of a series whose files
     * do not fit Aired, and at TheTVDB of each season's summary.
     */
    private function requestsOf(string $service, MetadataChoiceProviderRow $row): int
    {
        if ($row->row->episodesFetchedAt === null) {
            return 1;
        }

        return 1 + ($this->titles->forType($service)?->idScheme() === ExternalIdScheme::Tmdb
            ? max(1, (int) ceil($row->seasons / self::TMDB_SEASONS)) + min($row->orders, SettingsRegistry::EPISODE_ORDERS_PER_TITLE)
            : max(1, (int) ceil($row->episodes / self::TVDB_EPISODES)) + $row->seasons);
    }
}
