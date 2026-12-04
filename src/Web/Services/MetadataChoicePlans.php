<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MetadataSource;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Web\Repositories\MetadataChoiceTitle;

/**
 * What a change of metadata choices comes to for each title, which the preview says and the save stores.
 *
 * An episode order puts the provider that has it first, where the person left the first source alone. An
 * order any provider may have is the one of the first source that is saved with it.
 */
final readonly class MetadataChoicePlans
{
    public function __construct(
        private MetadataChoiceOrders $orders,
        private MetadataChoiceResolver $resolver,
    ) {}

    /**
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     */
    public function of(array $titles, array $current, MetadataChoicePatch $patch, array $orders): MetadataChoicePlan
    {
        $after = [];
        $changed = [];
        $picks = [];
        $moved = [];
        $asked = [];
        $thens = array_map(static fn(MetadataChoiceTitle $title): MetadataChoices => $patch->applied($current[$title->id] ?? new MetadataChoices(), $title->kind), $titles);
        $ranked = $this->resolver->of($thens, MetadataChoiceTitle::paths($titles));
        $resolved = $this->resolver->of($current + array_fill_keys(array_keys($titles), new MetadataChoices()), MetadataChoiceTitle::paths($titles));
        foreach ($titles as $id => $title) {
            $now = $current[$id] ?? new MetadataChoices();
            $then = $thens[$id];
            $state = $orders[$id] ?? null;
            if ($state !== null && $patch->sets(MetadataChoicePart::EpisodeOrder)) {
                $sources = $this->orders->sources($resolved->for($id));
                $pick = $state->pick($patch->episodeOrder ?? '', $this->orders->sources($ranked->for($id)));
                // One title posts every field, so the value that is shown is none a person set.
                $same = count($titles) === 1 && EpisodeOrderState::valueOf($state->shown($sources)) === ($patch->episodeOrder ?? '');
                if (!$same && $patch->episodeOrder === null && $state->chosen !== []) {
                    $moved[$id] = array_keys($state->chosen);
                } elseif (!$same && $pick !== null && !$state->has($pick)) {
                    $picks[$id] = $pick;
                    $moved[$id] = array_values(array_unique([...array_keys($state->chosen), $pick->service]));
                }
                $then = $patch->withOrderOf($then, isset($picks[$id]) ? MetadataSource::tryFrom($picks[$id]->service) : null);
            }
            $after[$id] = $then;
            if (isset($moved[$id]) || $then->providerLanguage !== $now->providerLanguage || $then->certificationCountry !== $now->certificationCountry) {
                $asked[] = $id;
            }
            if (isset($moved[$id]) || $then != $now) { // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators
                $changed[$id] = true;
            }
        }

        return new MetadataChoicePlan($after, $changed, $picks, $moved, $asked);
    }
}
