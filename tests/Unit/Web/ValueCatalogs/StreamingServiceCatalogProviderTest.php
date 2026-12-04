<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Library\Release\MediaFileReleaseRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\StreamingServiceCatalogProvider;
use PHPUnit\Framework\TestCase;

final class StreamingServiceCatalogProviderTest extends TestCase
{
    public function testTheStreamingServiceCatalogNamesEachCodeAndRanksByFiles(): void
    {
        $releases = self::createStub(MediaFileReleaseRepository::class);
        $releases->method('streamingServices')->willReturn(Result::successWithArray(['amzn', 'nf']));
        $provider = new StreamingServiceCatalogProvider($releases);
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::StreamingService, $provider->catalog());
        self::assertSame(SettingsRegistry::RELEASE_STREAMING_SERVICES, array_keys($byValue));
        self::assertSame('Netflix', $byValue['nf']->label);
        self::assertSame(['amzn', 'nf'], $provider->library()->getValue());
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
