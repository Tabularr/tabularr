<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;

/**
 * Finds the episodes of the order a series is renamed to, among what the passes of the provider
 * Tabularr numbers the series by stored, TMDB or TVDB, which {@see MetadataProviderNumberingRow}
 * names.
 *
 * It sends no request. An order that was not fetched, or that the provider does not offer, is
 * none, and no other order takes its place.
 */
class EpisodeRenameOrders
{
    /** The choice that takes each series' own order. */
    public const string EACH_SERIES = 'series';

    public function __construct(
        private readonly EpisodeRenameRepository $repository,
        private readonly EpisodeOrderRepository $orders,
        private readonly EpisodeOrderChain $chain,
        private readonly EpisodeMapRepository $map,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {}

    /** TMDB's connection type, or '' where none is installed. */
    public function service(): string
    {
        return $this->serviceOfScheme(ExternalIdScheme::Tmdb);
    }

    /**
     * The connection type of the provider Tabularr numbers a series by, TMDB's or TVDB's, as
     * {@see MetadataProviderNumberingRow} decides it, or TMDB's where TVDB is not installed.
     *
     * @return Result<string>
     */
    public function serviceOf(int $titleId): Result
    {
        $tmdb = $this->service();
        $tvdb = $this->serviceOfScheme(ExternalIdScheme::Tvdb);

        return $tvdb === ''
            ? Result::successWithString($tmdb, 'Only TMDB numbers series.', LogLevel::Debug)
            : $this->repository->numberedBy($titleId, $tmdb, $tvdb);
    }

    /**
     * The order with its name and the provider it is of, or why there is none.
     *
     * @return Result<array{label: string, members: EpisodeOrderMembers|null, reason: string, service: string}>
     */
    public function of(int $titleId, string $choice): Result
    {
        $ofSeries = $this->serviceOf($titleId);
        if ($ofSeries->isFailure()) {
            return $ofSeries;
        }
        $service = $ofSeries->getValue();
        $provider = ConnectionTypes::find($service)->label ?? 'TMDB';
        $list = $this->repository->providerList($titleId, $service);
        if ($list->isFailure()) {
            return $list;
        }
        if ($service === '' || $list->getValue() === []) {
            return self::none($provider . ' has no episodes of this series', $service);
        }
        $wanted = $this->wanted($titleId, $service, $choice);
        if ($wanted->isFailure()) {
            return $wanted;
        }
        $order = $wanted->getValue();
        $stored = $this->orders->ordersOf([$titleId], $service, members: true);
        if ($stored->isFailure()) {
            return $stored;
        }
        $found = array_find($stored->getValue(), static fn(StoredEpisodeOrder $candidate): bool => self::isIt($candidate, $order));
        if ($found !== null) {
            return self::found($provider . ' ' . $found->label(), $found->members(), $service);
        }
        $own = $list->getValue();
        if (($own['request'] ?? '') !== $order->requestKey() || ($own['fellBack'] ?? false)) {
            return self::none(sprintf('%s\'s %s order was not fetched for this series', $provider, $order->name !== '' ? $order->name : $order->order->label()), $service);
        }
        $episodes = $this->map->episodes($titleId, $own['connectionId'] ?? 0);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $name = $own['name'] ?? '';

        return self::found(
            $provider . ' ' . ($order->order === EpisodeOrder::Alternate && $name !== '' ? $name : $order->order->label()),
            EpisodeOrderMembers::of($order->order, $episodes->getValue()),
            $service,
        );
    }

    /** The connection type of the installed provider whose ids follow `$scheme`, or ''. */
    private function serviceOfScheme(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }

    /** @return Result<ResolvedEpisodeOrder> */
    private function wanted(int $titleId, string $service, string $choice): Result
    {
        $named = EpisodeOrder::tryFrom($choice);
        if ($named !== null) {
            return Result::successWithObject(new ResolvedEpisodeOrder($named, EpisodeOrderSource::User), 'Order named.', LogLevel::Debug);
        }
        $resolved = $this->chain->resolve($service, [$titleId]);

        return $resolved->isFailure() ? $resolved : Result::successWithObject(
            $resolved->getValue()[$titleId] ?? new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default),
            'Order resolved.',
            LogLevel::Debug,
        );
    }

    private static function isIt(StoredEpisodeOrder $candidate, ResolvedEpisodeOrder $wanted): bool
    {
        return match (true) {
            $wanted->providerOrderId !== '' => $candidate->orderId === $wanted->providerOrderId,
            $wanted->order === EpisodeOrder::Alternate => $candidate->order === EpisodeOrder::Alternate && strcasecmp($candidate->name, $wanted->name) === 0,
            // TMDB's own Aired and Absolute stand before a group of that kind.
            $wanted->order === EpisodeOrder::Dvd => $candidate->order === EpisodeOrder::Dvd,
            default => $candidate->order === $wanted->order && $candidate->orderId === '',
        };
    }

    /** @return Result<array{label: string, members: EpisodeOrderMembers|null, reason: string, service: string}> */
    private static function found(string $label, EpisodeOrderMembers $members, string $service): Result
    {
        return Result::successWithArray(['label' => $label, 'members' => $members, 'reason' => '', 'service' => $service], 'Order found.', LogLevel::Debug);
    }

    /** @return Result<array{label: string, members: EpisodeOrderMembers|null, reason: string, service: string}> */
    private static function none(string $reason, string $service): Result
    {
        return Result::successWithArray(['label' => '', 'members' => null, 'reason' => $reason, 'service' => $service], 'No such order.', LogLevel::Debug);
    }
}
