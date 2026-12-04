<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Models;

use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use PHPUnit\Framework\TestCase;

/** Which of a provider's offered orders a resolved order asks for. */
final class MetadataProviderEpisodeOrderTest extends TestCase
{
    public function testAnOrderTakesTheProvidersOwnNumberingBeforeAnArrangement(): void
    {
        self::assertSame('', $this->select(new ResolvedEpisodeOrder(EpisodeOrder::Absolute, EpisodeOrderSource::Library))?->id);
        self::assertSame('', $this->select(new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default))?->id);
    }

    public function testAnOrderWithNoOwnNumberingTakesTheFirstArrangementOfIt(): void
    {
        self::assertSame('g-usa', $this->select(new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::MediaManager))?->id);
    }

    public function testAnAlternateIsMatchedByNameAndAnUnknownNameMatchesNothing(): void
    {
        self::assertSame('g-arc', $this->select(new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaManager, 'story arcs'))?->id);
        self::assertNull($this->select(new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaManager, '2009 Series')));
    }

    public function testAPersonsChoiceIsMatchedByIdAlone(): void
    {
        self::assertSame('g-de', $this->select(new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::User, 'German Blu-ray', 'g-de'))?->id);
        self::assertNull($this->select(new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::User, 'Gone', 'g-gone')));
    }

    public function testTheOfferedListRoundTripsThroughItsStoredShape(): void
    {
        $order = new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'USA Blu-ray', 'g-usa', 220);

        self::assertEquals($order, MetadataProviderEpisodeOrder::fromArray($order->toArray()));
        self::assertNull(MetadataProviderEpisodeOrder::fromArray(['order' => 'production']));
    }

    private function select(ResolvedEpisodeOrder $resolved): ?MetadataProviderEpisodeOrder
    {
        return MetadataProviderEpisodeOrder::select([
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute (With Specials)', 'g-abs'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'USA Blu-ray', 'g-usa'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'German Blu-ray', 'g-de'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Story Arcs', 'g-arc'),
        ], $resolved);
    }
}
