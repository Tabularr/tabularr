<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\Web\Presenters\EpisodeOrderPanel;

/** The orders the providers offer of one series, and those a person chose, by provider type. */
final readonly class EpisodeOrderState
{
    /**
     * @param array<string, list<MetadataProviderEpisodeOrder>> $offered
     * @param array<string, ResolvedEpisodeOrder> $chosen
     */
    public function __construct(
        public array $offered,
        public array $chosen,
    ) {}

    /**
     * What a field's value names: one provider's order, or the first of the sources that offers the order.
     * Null for the default, and for an order no provider offers of the series.
     *
     * @param list<string> $sources The series' sources, highest first.
     */
    public function pick(string $value, array $sources): ?EpisodeOrderPick
    {
        [$service, $named] = [...explode('|', $value, 2), ''];
        if ($named !== '') {
            $order = EpisodeOrderPanel::orderFor($named, $this->offered[$service] ?? []);

            return $order instanceof MetadataProviderEpisodeOrder ? new EpisodeOrderPick($service, $order) : null;
        }
        $wanted = EpisodeOrder::tryFrom($value);
        $resolved = $wanted === null ? null : new ResolvedEpisodeOrder($wanted, EpisodeOrderSource::User);
        if ($resolved === null) {
            return null;
        }
        foreach ($sources as $source) {
            $order = MetadataProviderEpisodeOrder::select($this->offered[$source] ?? [], $resolved);
            if ($order !== null) {
                return new EpisodeOrderPick($source, $order);
            }
        }

        return null;
    }

    /**
     * The chosen order the dialog shows, the first source's that has one. A series may have one for each
     * provider, which its Order tab chooses.
     *
     * @param list<string> $sources The series' sources, highest first.
     */
    public function shown(array $sources): ?EpisodeOrderPick
    {
        foreach ($sources as $source) {
            $chosen = $this->chosen[$source] ?? null;
            $order = $chosen === null ? null : MetadataProviderEpisodeOrder::select($this->offered[$source] ?? [], $chosen);
            if ($order !== null) {
                return new EpisodeOrderPick($source, $order);
            }
        }

        return null;
    }

    /** The field's value of a pick. */
    public static function valueOf(?EpisodeOrderPick $pick): string
    {
        return $pick === null ? '' : $pick->service . '|' . EpisodeOrderPanel::valueOf($pick->order);
    }

    /** Whether a person chose the picked order and no other provider's. */
    public function has(EpisodeOrderPick $pick): bool
    {
        $chosen = $this->chosen[$pick->service] ?? null;

        return count($this->chosen) === 1 && $chosen !== null
            && MetadataProviderEpisodeOrder::select([$pick->order], $chosen) !== null;
    }
}
