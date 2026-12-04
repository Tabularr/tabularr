<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaInfo\Display\MediaInfoValueLists;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\VideoFormatLevelCatalogProvider;
use PHPUnit\Framework\TestCase;

final class VideoFormatLevelCatalogProviderTest extends TestCase
{
    public function testTheFormatLevelCatalogLabelsEachLevel(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('formatLevels')->willReturn(Result::successWithArray(['5', '4.1']));
        $provider = new VideoFormatLevelCatalogProvider($values);
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::VideoFormatLevel, $provider->catalog());
        self::assertSame(MediaInfoValueLists::FORMAT_LEVELS, array_map(static fn(CatalogEntry $entry): string => $entry->value, $provider->supplied()));
        self::assertSame('Level 4.1', $byValue['4.1']->label);
        self::assertSame(['5', '4.1'], $provider->library()->getValue());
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
