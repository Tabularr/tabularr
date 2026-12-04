<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Config\SettingsRegistry;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

final class TitleTagsChangedEventTest extends TestCase
{
    public function testTitlePayloadIsUniqueAndPositive(): void
    {
        $ids = array_merge([-1, 0, 5, 5], range(1, 150));
        $payload = TitleTagsChangedEvent::forTitles($ids)->toArray();

        self::assertSame(MercureEvents::TITLE_TAGS_CHANGED, $payload['event_type']);
        self::assertFalse($payload['catalog_changed']);
        self::assertCount(150, $payload['media_title_ids']);
        self::assertNotContains(0, $payload['media_title_ids']);
        self::assertSame(
            $payload['media_title_ids'],
            array_values(array_unique($payload['media_title_ids'])),
        );
    }

    public function testOverCapTitleListUpgradesToACatalogEventInsteadOfSilentlyTruncating(): void
    {
        // A truncated id list with catalog_changed=false would tell listeners
        // "only these titles changed" and strand any open view for a title past
        // the cap. Over the cap the event must widen, not lie.
        $payload = TitleTagsChangedEvent::forTitles(range(1, 201))->toArray();

        self::assertTrue($payload['catalog_changed']);
        self::assertSame([], $payload['media_title_ids']);
    }

    public function testCatalogPayloadRequestsARefreshWithoutEnumeratingTitles(): void
    {
        $payload = TitleTagsChangedEvent::forCatalog()->toArray();

        self::assertSame([], $payload['media_title_ids']);
        self::assertTrue($payload['catalog_changed']);
    }
    /**
     * THE CAP IS A BOUNDARY AND BOTH SIDES OF IT MATTER.
     *
     * At or below the cap the event names the titles that changed; one past it, the
     * honest signal is the catalog-wide event, because a truncated list with
     * `catalog_changed=false` tells every listener "only these changed" and strands an
     * open view for a title that was dropped off the end. `>` and `>=` differ at exactly
     * the cap, where the wrong answer throws away a perfectly deliverable id list and
     * makes every client re-fetch the whole catalog.
     *
     * Kills `TitleTagsChangedEvent.php:37:GreaterThan`.
     */
    public function testExactlyTheCapStillNamesItsTitles(): void
    {
        $atCap = range(1, SettingsRegistry::TITLE_TAG_EVENT_MAX_TITLE_IDS);
        $overCap = range(1, SettingsRegistry::TITLE_TAG_EVENT_MAX_TITLE_IDS + 1);

        $at = TitleTagsChangedEvent::forTitles($atCap)->toArray();
        self::assertSame($atCap, $at['media_title_ids']);
        self::assertFalse($at['catalog_changed']);

        $over = TitleTagsChangedEvent::forTitles($overCap)->toArray();
        self::assertSame([], $over['media_title_ids']);
        self::assertTrue($over['catalog_changed'], 'One past the cap is the catalog-wide event.');
    }

    /**
     * The payload's `version` is what a browser reads to decide whether it understands
     * the message. Removing it, or moving it off 1, is a schema change the client cannot
     * be told about.
     *
     * Kills `TitleTagsChangedEvent.php:64:ArrayItemRemoval`, `:65:DecrementInteger` and
     * `:65:IncrementInteger`.
     */
    public function testThePayloadCarriesSchemaVersionOne(): void
    {
        $payload = TitleTagsChangedEvent::forCatalog()->toArray();

        self::assertArrayHasKey('version', $payload);
        self::assertSame(1, $payload['version']);
    }

}
