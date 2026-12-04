<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\ValueCatalog;
use App\MediaProcessing\Audio\MetadataProviders\FfmpegAudioEncoders;
use App\Web\ValueCatalogs\AudioCodecCatalogProvider;
use App\Web\ValueCatalogs\CatalogEntry;
use PHPUnit\Framework\TestCase;

final class AudioCodecCatalogProviderTest extends TestCase
{
    public function testTheAudioCodecCatalogOffersEncodersWithTheirCodecNamesAsAliases(): void
    {
        $provider = new AudioCodecCatalogProvider();
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::AudioCodec, $provider->catalog());
        self::assertSame(array_keys(FfmpegAudioEncoders::NAMES), array_keys($byValue));
        self::assertSame('DTS', $byValue['dca']->label);
        self::assertContains('dts-hd master audio', $byValue['dca']->aliases);
        self::assertNotContains('dts', $byValue['dca']->aliases, 'an alias never repeats the label');
        self::assertContains('truehd atmos', $byValue['truehd']->aliases);
        self::assertNull($provider->library());
    }

    public function testEveryAliasListIsAListSoItEncodesAsAJsonArray(): void
    {
        foreach ((new AudioCodecCatalogProvider())->supplied() as $entry) {
            self::assertTrue(array_is_list($entry->aliases), $entry->value . ' has aliases keyed out of order.');
        }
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
