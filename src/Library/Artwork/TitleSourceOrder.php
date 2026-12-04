<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Core\Utils\ResultHandler;
use App\Library\Merge\ChosenSourceOrders;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;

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
        $order = $this->precedence->resolveValues();
        if ($mediaTitleId < 1) {
            return $order;
        }
        $chosen = $this->choices->forTitles([$mediaTitleId])->log($this->resultHandler, __METHOD__);

        return $chosen->isSuccess() ? ChosenSourceOrders::firstOf($chosen->getValue()->for($mediaTitleId), $order) : $order;
    }
}
