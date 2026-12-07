<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\PageResolvedFields;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\Web\Models\MediaTableRow;
use App\Web\Presenters\MetadataSourceName;

/**
 * Fills the Title group's Episode Order column on a page of the Media page with the order Tabularr
 * uses for each series, which is the order {@see EpisodeOrderChain} resolves and the series' detail
 * panel shows, and a tooltip that says where that order comes from.
 *
 * Each metadata provider that serves episodes resolves its own order, because a person may choose
 * one per provider. When every such provider resolves the same order, the cell names it once, and
 * when they differ, the cell names each provider with its order, as in "TheTVDB: DVD; TMDB: Aired".
 * With no such provider the cell shows what the chain resolves without one. A row that is no series
 * holds no title id, so its cell stays empty, and a page whose read fails leaves its cells empty, as
 * the other lookups after the page do. One resolve per provider answers every series on the page.
 */
class TitleEpisodeOrderColumnResolver
{
    public function __construct(
        private readonly EpisodeOrderChain $chain,
        private readonly MetadataProviderEpisodesRegistry $episodeServices,
        private readonly ProviderAvailability $availability,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @return list<MediaTableRow>
     */
    public function resolve(array $rows, array $visibleColumnKeys): array
    {
        if ($rows === [] || !in_array(PageResolvedFields::EPISODE_ORDER, $visibleColumnKeys, true)) {
            return $rows;
        }
        $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()[PageResolvedFields::EPISODE_ORDER]['row_key'] ?? '');
        $titleIds = [];
        foreach ($rows as $row) {
            $id = (int) Cast::toString($row->extra[$rowKey] ?? '');
            if ($id > 0) {
                $titleIds[$id] = $id;
            }
        }
        $resolved = [];
        foreach ($this->services() ?: [''] as $service) {
            $read = $this->chain->resolve($service, array_values($titleIds))->log($this->resultHandler, __METHOD__);
            $resolved[$service] = $read->isSuccess() ? $read->getValue() : [];
        }
        foreach ($rows as $row) {
            $id = (int) Cast::toString($row->extra[$rowKey] ?? '');
            $orders = [];
            foreach ($resolved as $service => $byTitle) {
                if ($id > 0 && isset($byTitle[$id])) {
                    $orders[$service] = $byTitle[$id];
                }
            }
            $row->extra[$rowKey] = self::cell($orders);
            $row->extra[$rowKey . PageResolvedFields::WHY] = self::why($orders);
        }

        return $rows;
    }

    /**
     * The cell's text: the one order every provider resolves, or each provider's name with its order.
     *
     * @param array<string, ResolvedEpisodeOrder> $orders
     */
    public static function cell(array $orders): string
    {
        $names = array_map(self::nameOf(...), $orders);
        if (count(array_unique($names)) <= 1) {
            return (string) (array_values($names)[0] ?? '');
        }
        $parts = [];
        foreach ($names as $service => $name) {
            $parts[] = self::providerLabel($service) . ': ' . $name;
        }

        return implode('; ', $parts);
    }

    /**
     * One sentence for each provider, such as "TheTVDB fetches this series in the DVD order
     * (matches Sonarr).", or one sentence with no provider when none serves episodes. The words in
     * parentheses are the ones the tooltip of Tabularr's icon on Episode Matching uses.
     *
     * @param array<string, ResolvedEpisodeOrder> $orders
     */
    public static function why(array $orders): string
    {
        $lines = [];
        foreach ($orders as $service => $order) {
            $lines[] = $service === ''
                ? sprintf('Tabularr uses the %s order for this series (%s).', self::nameOf($order), self::sourceOf($order))
                : sprintf('%s fetches this series in the %s order (%s).', self::providerLabel($service), self::nameOf($order), self::sourceOf($order));
        }

        return implode("\n", $lines);
    }

    /**
     * Where the order comes from, in the words {@see EpisodeOrderSource::tag()} gives. Only a media
     * server names a provider's order by its id, and the media manager of a series is Sonarr's kind.
     */
    private static function sourceOf(ResolvedEpisodeOrder $order): string
    {
        return $order->source->tag($order->providerOrderId !== '', MetadataSourceName::of(MetadataSource::SERVARR, MediaKind::Series));
    }

    /** The order's own name, which an alternate order such as a TMDB episode group has, or else the kind of order. */
    private static function nameOf(ResolvedEpisodeOrder $order): string
    {
        return $order->name !== '' ? $order->name : $order->order->label();
    }

    private static function providerLabel(string $service): string
    {
        return ConnectionTypes::find($service)->label ?? $service;
    }

    /**
     * The metadata provider types that serve episodes and have a usable connection, which are the
     * providers whose episode order the series' detail panel offers.
     *
     * @return list<string>
     */
    private function services(): array
    {
        return array_values(array_filter(
            ConnectionRole::MetadataProvider->types(),
            fn(string $type): bool => $this->episodeServices->forType($type) !== null && $this->availability->usableConnections($type) !== [],
        ));
    }
}
