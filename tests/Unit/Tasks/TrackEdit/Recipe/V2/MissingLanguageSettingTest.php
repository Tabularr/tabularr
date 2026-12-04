<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\MissingLanguageMode;
use App\Tasks\TrackEdit\Recipe\V2\MissingLanguageSetting;
use PHPUnit\Framework\TestCase;

final class MissingLanguageSettingTest extends TestCase
{
    public function testOnlyTheLanguageModeStoresALanguage(): void
    {
        self::assertTrue((new MissingLanguageSetting())->isLeave());
        self::assertSame(['mode' => 'leave'], (new MissingLanguageSetting())->toArray());
        self::assertSame(['mode' => 'original_language'], (new MissingLanguageSetting(MissingLanguageMode::OriginalLanguage, 'en'))->toArray());
        self::assertSame(['mode' => 'language', 'language' => 'tl'], (new MissingLanguageSetting(MissingLanguageMode::Language, 'tl'))->toArray());
    }
}
