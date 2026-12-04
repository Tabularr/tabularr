<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\CountryCatalog;
use PHPUnit\Framework\TestCase;

final class CountryCatalogTest extends TestCase
{
    public function testEntriesAreEveryCurrentCountryOnceByName(): void
    {
        $entries = (new CountryCatalog())->entries();
        $values = array_map(static fn(CatalogEntry $entry): string => $entry->value, $entries);

        self::assertCount(249, $entries, 'ISO 3166-1 assigns 249 alpha-2 codes');
        self::assertSame(count($values), count(array_unique($values)));
        foreach ($values as $value) {
            self::assertMatchesRegularExpression('/^[A-Z]{2}$/', $value);
        }
        self::assertSame('Afghanistan', $entries[0]->label);
        self::assertSame('Åland Islands', $entries[1]->label, 'an accented name sorts as its plain letter');
        self::assertNotContains('EU', $values, 'a region that is no country is not offered');
    }

    public function testNameReadsACodeInEitherCase(): void
    {
        $catalog = new CountryCatalog();

        self::assertSame('United States', $catalog->name('US'));
        self::assertSame('United Kingdom', $catalog->name(' gb '));
        self::assertSame('Hong Kong', $catalog->name('HK'));
        self::assertNull($catalog->name('ZZ'));
    }
}
