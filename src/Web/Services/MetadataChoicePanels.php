<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MergeExplanation;
use App\Library\Merge\MetadataMergeService;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Web\Presenters\MetadataChoicesPanel;
use App\Web\Presenters\MetadataSourceName;

/**
 * What the detail panel says about a title's metadata choices. A title with none costs a read of its
 * row and, for a series, of its orders, and only one with a first source is explained.
 */
readonly class MetadataChoicePanels
{
    public function __construct(
        private TitleMetadataChoiceRepository $choices,
        private MetadataChoiceResolver $resolver,
        private MetadataChoiceFields $fields,
        private MetadataMergeService $merge,
        private MetadataChoiceOrders $orders,
        private ResultHandler $resultHandler,
    ) {}

    /** Null for a title with no choices and no first source of its library path, and for one whose choices cannot be read. */
    public function for(int $titleId, ?MediaKind $kind): ?MetadataChoicesPanel
    {
        if ($titleId < 1) {
            return null;
        }
        $read = $this->choices->forTitles([$titleId])->log($this->resultHandler, __METHOD__);
        $choices = $read->isSuccess() ? $read->getValue()[$titleId] ?? new MetadataChoices() : new MetadataChoices();
        $orders = $kind === MediaKind::Series ? $this->orders->states([$titleId])->log($this->resultHandler, __METHOD__) : null;
        $resolved = $this->resolver->forTitles([$titleId])->log($this->resultHandler, __METHOD__);
        $firstSource = $resolved->isSuccess() ? $resolved->getValue()->for($titleId)->firstSource : null;
        $order = $orders?->isSuccess() === true && $resolved->isSuccess()
            ? ($orders->getValue()[$titleId] ?? null)?->shown($this->orders->sources($resolved->getValue()->for($titleId))) : null;
        if ($choices->isEmpty() && $order === null && $firstSource === null) {
            return null;
        }
        $explained = null;
        if ($firstSource !== null) {
            $result = $this->merge->explain($titleId)->log($this->resultHandler, __METHOD__);
            $explained = $result->isSuccess() ? $result->getValue() : null;
        }
        $first = $explained instanceof MergeExplanation ? $explained->first : '';

        return new MetadataChoicesPanel(
            $titleId,
            $this->chosen($choices, $kind, $order),
            $first === '' ? '' : MetadataSourceName::of($first, $kind),
            $first,
            $explained?->firstHolds() ?? true,
            $firstSource?->isMetadataProvider() ?? false,
            $explained === null ? '' : MetadataSourceName::of($explained->next(), $kind),
            $explained === null ? '' : MetadataChoicesPanel::missingText($explained, $kind),
        );
    }

    /** What was chosen, in the order of the dialog. */
    private function chosen(MetadataChoices $choices, ?MediaKind $kind, ?EpisodeOrderPick $order): string
    {
        $said = [];
        foreach ([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder, MetadataChoicePart::Language, MetadataChoicePart::CertificationCountry, MetadataChoicePart::OriginalTitle] as $part) {
            if ($part === MetadataChoicePart::EpisodeOrder && $order !== null) {
                $said[] = $part->label() . ': ' . MetadataSourceName::of($order->service, null) . ' ' . $order->order->name;
            }
            $value = MetadataChoiceFields::value($part, $choices);
            if ($value !== '') {
                $said[] = $part->fieldLabel() . ': ' . $this->fields->valueName($part, $value, $kind);
            }
        }

        return implode(', ', $said);
    }
}
