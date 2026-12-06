<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * An episode order a person set in Tabularr for a series on one provider, with when they set it,
 * which Set in Tabularr of Episode Matching lists.
 */
final readonly class PersonOrderChoice
{
    /**
     * @param string $service The provider type, such as `themoviedb`.
     * @param string $groupId The provider's id of an alternate order, '' for its own orders.
     * @param string $name The name the provider gives an alternate order, '' for its own orders.
     * @param string $chosenAt When the person set it, as the database writes a time.
     */
    public function __construct(
        public int $titleId,
        public string $service,
        public string $title,
        public string $titlePath,
        public ?int $year,
        public EpisodeOrder $order,
        public string $groupId,
        public string $name,
        public string $chosenAt,
    ) {}

    /** The order's name without its provider's, such as Aired or Seasons. */
    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->order->label();
    }
}
