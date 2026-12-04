<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MetadataSource;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Merge\ChosenSourceOrders;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\ResolvedMetadataChoices;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;

/**
 * The episode orders of the Metadata Choices dialog. A choice is one provider's, and the dialog shows one
 * field, so saving an order there takes back any other provider's.
 */
readonly class MetadataChoiceOrders
{
    public function __construct(
        private MetadataProviderEpisodeRepository $episodes,
        private MetadataProviderTitleChoiceRepository $choices,
        private EpisodeOrderChain $chain,
        private MetadataSourcePrecedence $precedence,
        private MetadataChoiceRequests $requests,
    ) {}

    /**
     * The state of each given series a usable provider holds.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, EpisodeOrderState>> Keyed by title id.
     */
    public function states(array $titleIds): Result
    {
        $offered = $this->episodes->offeredOrders($titleIds);
        if ($offered->isFailure()) {
            return $offered;
        }
        $services = $this->requests->services();
        $chosen = [];
        foreach ($services as $service) {
            $read = $this->choices->chosenOrders($service, array_keys($offered->getValue()));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $titleId => $order) {
                $chosen[$titleId][$service] = $order;
            }
        }
        $states = [];
        foreach ($offered->getValue() as $titleId => $orders) {
            $usable = array_filter(array_intersect_key($orders, array_flip($services)), static fn(array $list): bool => $list !== []);
            if ($usable !== []) {
                $states[$titleId] = new EpisodeOrderState($usable, $chosen[$titleId] ?? []);
            }
        }

        return Result::successWithArray($states, 'Episode orders read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sources of a title, highest first, as its choices rank them.
     *
     * @return list<string>
     */
    public function sources(ResolvedMetadataChoices $choices): array
    {
        return ChosenSourceOrders::firstOf($choices, MetadataSource::toValues($this->precedence->resolve()));
    }

    /**
     * The order a series follows with no choice, from the first provider that holds it.
     *
     * @param list<string> $sources
     * @return Result<ResolvedEpisodeOrder|null>
     */
    public function automatic(int $titleId, EpisodeOrderState $state, array $sources): Result
    {
        $service = array_find($sources, static fn(string $source): bool => isset($state->offered[$source]));
        if ($service === null) {
            return Result::successWithNullableObject(null, ResolvedEpisodeOrder::class, 'No provider.', LogLevel::Debug);
        }
        $resolved = $this->chain->resolve($service, [$titleId], withChoices: false);

        return $resolved->isFailure() ? $resolved : Result::successWithNullableObject($resolved->getValue()[$titleId] ?? null, ResolvedEpisodeOrder::class, 'Order resolved.', LogLevel::Debug);
    }

    /**
     * Saves one series' order, or takes every provider's back with null. It answers the providers whose
     * order moved.
     *
     * @return Result<list<string>>
     */
    public function save(int $titleId, EpisodeOrderState $state, ?EpisodeOrderPick $pick): Result
    {
        $moved = [];
        foreach (array_keys($state->chosen) as $service) {
            if ($pick === null || $pick->service !== $service) {
                $cleared = $this->choices->chooseOrder($titleId, $service, null);
                if ($cleared->isFailure()) {
                    return $cleared;
                }
                $moved[] = $service;
            }
        }
        if ($pick !== null) {
            $chosen = $this->choices->chooseOrder($titleId, $pick->service, $pick->order);
            if ($chosen->isFailure()) {
                return $chosen;
            }
            $moved[] = $pick->service;
        }

        return Result::successWithArray($moved, 'Episode order saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
