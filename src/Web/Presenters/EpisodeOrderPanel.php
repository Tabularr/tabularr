<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeState;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;

/**
 * A series' episode order choice for one metadata provider: the orders the provider offers, the
 * one chosen, and what the stored episodes hold, which Set in Tabularr saves and says it saved.
 *
 * An option's value is `auto` for Automatic, or the order and the provider's id for it joined
 * by a colon, `aired:` for the provider's own aired numbering. {@see orderFor()} reads one back
 * against the offered orders alone, so a posted value names nothing the provider did not offer.
 */
final readonly class EpisodeOrderPanel
{
    public const string AUTOMATIC = 'auto';

    /**
     * @param list<array{group: string, options: list<array{value: string, label: string}>}> $groups
     * @param list<string> $status Sentences on what the stored episodes hold.
     * @param string|null $undo The first source before the order moved it, '' for the default, or null where it did not move.
     * @param string $held The order the stored episodes are in, '' for none stored.
     */
    public function __construct(
        public int $titleId,
        public string $service,
        public string $providerLabel,
        public array $groups,
        public string $selected,
        public array $status,
        public string $notice = '',
        public bool $noticeIsError = false,
        public ?string $undo = null,
        public string $held = '',
    ) {}

    /**
     * @param ResolvedEpisodeOrder $automatic What the chain resolves with no person's choice.
     * @param ResolvedEpisodeOrder|null $chosen A person's choice, or null for Automatic.
     */
    public static function build(
        int $titleId,
        string $service,
        string $providerLabel,
        MetadataProviderEpisodeState $state,
        ResolvedEpisodeOrder $automatic,
        ?ResolvedEpisodeOrder $chosen,
    ): self {
        $groups = [['group' => '', 'options' => [['value' => self::AUTOMATIC, 'label' => 'Automatic']]]];
        $byOrder = [];
        foreach ($state->offered as $order) {
            if ($order->id === '') {
                $groups[0]['options'][] = ['value' => self::valueOf($order), 'label' => $order->name];
                continue;
            }
            $byOrder[$order->order->label()][] = ['value' => self::valueOf($order), 'label' => $order->name];
        }
        foreach (EpisodeOrder::cases() as $case) {
            if (isset($byOrder[$case->label()])) {
                $groups[] = ['group' => $case->label(), 'options' => $byOrder[$case->label()]];
            }
        }

        $selected = self::AUTOMATIC;
        if ($chosen !== null) {
            foreach ($state->offered as $order) {
                if (MetadataProviderEpisodeOrder::select([$order], $chosen) !== null) {
                    $selected = self::valueOf($order);
                    break;
                }
            }
        }

        return new self($titleId, $service, $providerLabel, $groups, $selected, self::status($providerLabel, $state, $chosen ?? $automatic), held: self::heldOrder($state));
    }

    /** The same panel with a sentence on what the last change did, and the first source it moved. */
    public function withNotice(string $notice, bool $isError = false, ?string $undo = null): self
    {
        return new self($this->titleId, $this->service, $this->providerLabel, $this->groups, $this->selected, $this->status, $notice, $isError, $undo, $this->held);
    }

    /**
     * The offered order a posted value names, null for Automatic, or false for a value that
     * names nothing offered.
     *
     * @param list<MetadataProviderEpisodeOrder> $offered
     */
    public static function orderFor(string $value, array $offered): MetadataProviderEpisodeOrder|false|null
    {
        if ($value === self::AUTOMATIC) {
            return null;
        }
        foreach ($offered as $order) {
            if (self::valueOf($order) === $value) {
                return $order;
            }
        }

        return false;
    }

    public static function valueOf(MetadataProviderEpisodeOrder $order): string
    {
        return $order->order->value . ':' . $order->id;
    }

    private static function heldOrder(MetadataProviderEpisodeState $state): string
    {
        return $state->orderName !== '' ? $state->orderName : (EpisodeOrder::tryFrom($state->order)?->label() ?? $state->order);
    }

    /** @return list<string> */
    private static function status(string $provider, MetadataProviderEpisodeState $state, ResolvedEpisodeOrder $wanted): array
    {
        if ($state->order === '') {
            return $state->failure !== ''
                ? [$provider . ' could not fetch this series\' episodes: ' . rtrim($state->failure, '.') . '.']
                : [$provider . ' has not fetched this series\' episodes yet.'];
        }
        // An order fetched in place of one the provider lacks came from no stored source.
        $source = $state->fellBack ? null : EpisodeOrderSource::tryFrom($state->source);
        // TVDB names its order "Aired Order", which needs no second "order".
        $held = self::heldOrder($state);
        $lines = [sprintf(
            '%s\'s episodes are in the %s%s%s.',
            $provider,
            $held,
            preg_match('/\border$/i', $held) === 1 ? '' : ' order',
            $source === null ? '' : ' (' . $source->tag(EpisodeOrderSource::requestNamesTheOrder($state->request, $state->fellBack), MetadataSourceName::of(MetadataSource::SERVARR, MediaKind::Series)) . ')',
        )];
        if ($state->fellBack) {
            $lines[] = sprintf(
                '%s offers no %s order%s, so its %s order is used.',
                $provider,
                $wanted->order->label(),
                $wanted->name !== '' ? ' named ' . $wanted->name : '',
                EpisodeOrder::tryFrom($state->order)?->label() ?? $state->order,
            );
        }
        if ($state->atAnother + $state->withoutMatch + $state->toReview > 0) {
            $lines[] = EpisodeFitText::sentence($state->atNumber, $state->atAnother, $state->withoutMatch, $state->toReview);
        }
        if ($state->failure !== '') {
            $lines[] = 'The last fetch failed and kept these episodes: ' . rtrim($state->failure, '.') . '.';
        }

        return $lines;
    }
}
