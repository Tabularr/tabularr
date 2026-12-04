<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\ValueCatalog;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\LanguageCatalogProvider;
use PHPUnit\Framework\TestCase;

final class LanguageCatalogProviderTest extends TestCase
{
    public function testItOffersTheSharedLanguageListRankedByEveryTrack(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('allLanguages')->willReturn(Result::successWithArray(['JA', 'EN']));
        $catalog = new LanguageCatalog(new LanguageUtils());
        $provider = new LanguageCatalogProvider($catalog, $values);

        self::assertSame(ValueCatalog::Language, $provider->catalog());
        self::assertEquals($catalog->entries(), $provider->supplied());
        self::assertSame(['JA', 'EN'], $provider->library()->getValue());
    }
}
