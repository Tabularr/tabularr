<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Config\SettingsRegistry;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Bounded notification that title-tag display, styles or filtered membership may have
 * changed.
 */
final readonly class TitleTagsChangedEvent implements MercureEvent
{
    /** @param list<int> $mediaTitleIds */
    private function __construct(
        private array $mediaTitleIds,
        private bool $catalogChanged,
    ) {}

    /** @param list<int> $mediaTitleIds */
    public static function forTitles(array $mediaTitleIds): self
    {
        $ids = array_values(array_unique(array_filter(
            $mediaTitleIds,
            static fn(int $id): bool => $id > 0,
        )));

        // Truncating the list while keeping catalog_changed=false would tell listeners that
        // only the surviving titles changed, stranding any open view for a title past the
        // cap. Over the cap, the bounded signal is the catalog-wide event.
        if (count($ids) > SettingsRegistry::TITLE_TAG_EVENT_MAX_TITLE_IDS) {
            return self::forCatalog();
        }

        return new self($ids, false);
    }

    public static function forCatalog(): self
    {
        return new self([], true);
    }

    public function eventType(): string
    {
        return MercureEvents::TITLE_TAGS_CHANGED;
    }

    /**
     * @return array{
     *     version: int,
     *     event_type: string,
     *     media_title_ids: list<int>,
     *     catalog_changed: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'version'         => 1,
            'event_type'      => MercureEvents::TITLE_TAGS_CHANGED,
            'media_title_ids' => $this->mediaTitleIds,
            'catalog_changed' => $this->catalogChanged,
        ];
    }
}
