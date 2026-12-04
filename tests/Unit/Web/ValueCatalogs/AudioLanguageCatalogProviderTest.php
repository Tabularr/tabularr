<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\ValueCatalog;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\AudioLanguageCatalogProvider;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;

final class AudioLanguageCatalogProviderTest extends TestCase
{
    public function testItOffersTheSharedLanguageListRankedByAudioTracks(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('languages')->willReturnCallback(static fn(StreamKind $kind): Result => Result::successWithArray(
            $kind === StreamKind::Audio ? ['JA', 'EN'] : ['DE'],
        ));
        $catalog = new LanguageCatalog(new LanguageUtils());
        $provider = new AudioLanguageCatalogProvider($catalog, $values);

        self::assertSame(ValueCatalog::AudioLanguage, $provider->catalog());
        self::assertEquals($catalog->entries(), $provider->supplied());
        self::assertSame(['JA', 'EN'], $provider->library()->getValue());
    }
}
