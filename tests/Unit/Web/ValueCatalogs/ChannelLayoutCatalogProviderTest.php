<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaInfo\Display\MediaInfoValueLists;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\ChannelLayoutCatalogProvider;
use PHPUnit\Framework\TestCase;

final class ChannelLayoutCatalogProviderTest extends TestCase
{
    public function testTheChannelLayoutCatalogNamesEachLayoutAndRanksByAudioTracks(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('channelLayouts')->willReturn(Result::successWithArray(['L R', 'stereo']));
        $provider = new ChannelLayoutCatalogProvider($values);
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::ChannelLayout, $provider->catalog());
        self::assertSame(array_keys(MediaInfoValueLists::CHANNEL_LAYOUTS), array_keys($byValue));
        self::assertSame('Hexagonal', $byValue['L R C Cb Lb Rb']->label);
        self::assertSame(['L R', 'stereo'], $provider->library()->getValue());
    }

    /**
     * @param list<CatalogEntry> $entries
     * @return array<string, CatalogEntry>
     */
    private static function byValue(array $entries): array
    {
        $byValue = [];
        foreach ($entries as $entry) {
            self::assertArrayNotHasKey($entry->value, $byValue, $entry->value . ' is offered twice.');
            $byValue[$entry->value] = $entry;
        }

        return $byValue;
    }
}
