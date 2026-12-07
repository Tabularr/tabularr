<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * An episode order a person set in Tabularr for a series on one provider, with when they set it,
 * which Set in Tabularr of Episode Matching lists.
 */
final readonly class PersonOrderChoice
{
    /** The state of an order whose episodes Tabularr fetches in it after the person set it. */
    public const string FETCHING = 'fetching';

    /** The state of an order whose fetch failed after the person set it, which {@see $failure} says why. */
    public const string FAILED = 'failed';

    /**
     * @param string $service The provider type, such as `themoviedb`.
     * @param string $groupId The provider's id of an alternate order, '' for its own orders.
     * @param string $name The name the provider gives an alternate order, '' for its own orders.
     * @param string $chosenAt When the person set it, as the database writes a time.
     * @param string|null $storedRequest The order the series' episodes are stored in, as the
     *        provider's row names its request, or null where none are stored.
     * @param string $failure Why the provider's last fetch failed, '' where it did not.
     * @param string $changedAt When the provider's row last changed, as the database writes a time.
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
        public ?string $storedRequest = null,
        public string $failure = '',
        public string $changedAt = '',
    ) {}

    /**
     * Whether the series' episodes wait to be fetched in the order, {@see FETCHING}, whether the
     * fetch failed after the person set it, {@see FAILED}, or '' once they are stored in it. A
     * fetch that fails clears the stored order, so a failure the row changed with after the order
     * was set is this order's.
     */
    public function fetchState(): string
    {
        $request = new ResolvedEpisodeOrder($this->order, EpisodeOrderSource::User, $this->name, $this->groupId)->requestKey();

        return match (true) {
            $this->storedRequest === $request => '',
            $this->storedRequest === null && $this->failure !== '' && $this->chosenAt <= $this->changedAt => self::FAILED,
            default => self::FETCHING,
        };
    }

    /** The order's name without its provider's, such as Aired or Seasons. */
    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->order->label();
    }
}
