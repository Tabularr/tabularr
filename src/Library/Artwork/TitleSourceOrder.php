<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Core\Utils\ResultHandler;
use App\Library\Merge\ChosenSourceOrders;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\MediaServer\MediaServerService;

/**
 * The order a title's artwork and provider text are looked for in: `metadata.source_precedence`,
 * with the first source a person chose for the title ahead of it.
 */
class TitleSourceOrder
{
    public function __construct(
        private readonly MetadataSourcePrecedence $precedence,
        private readonly MetadataChoiceResolver $choices,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The order of a title, or the install's for 0, which names none.
     *
     * @return list<string>
     */
    public function of(int $mediaTitleId): array
    {
        return $mediaTitleId < 1 ? $this->precedence->resolveValues() : $this->ofTitles([$mediaTitleId])[$mediaTitleId];
    }

    /**
     * The order of each title, read in one look at the choices a person made.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, list<string>>
     */
    public function ofTitles(array $mediaTitleIds): array
    {
        $order = $this->precedence->resolveValues();
        $ids = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $chosen = $this->choices->forTitles($ids)->log($this->resultHandler, __METHOD__);
        $orders = [];
        foreach ($ids as $id) {
            $orders[$id] = $chosen->isSuccess() ? ChosenSourceOrders::firstOf($chosen->getValue()->for($id), $order) : $order;
        }

        return $orders;
    }

    /**
     * The sources the artwork walk asks, in a title's order. A media server the order does not rank
     * is asked after the others in catalog order, as {@see MediaServerService::orderFromPrecedence()}
     * places the merge's winning row.
     *
     * @param list<string> $order
     * @return list<string>
     */
    public static function walk(array $order): array
    {
        foreach (MediaServerService::cases() as $service) {
            if (!in_array($service->value, $order, true)) {
                $order[] = $service->value;
            }
        }

        return $order;
    }
}
