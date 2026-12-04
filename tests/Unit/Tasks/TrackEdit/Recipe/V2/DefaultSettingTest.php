<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\DefaultSetting;
use PHPUnit\Framework\TestCase;

final class DefaultSettingTest extends TestCase
{
    /** Only the A language mode stores a language, and only Track number stores a number. */
    public function testOnlyTheLanguageModeStoresALanguage(): void
    {
        self::assertTrue((new DefaultSetting())->isLeave());
        self::assertSame(['mode' => 'leave'], (new DefaultSetting())->toArray());
        self::assertSame(['mode' => 'position', 'position' => 1], (new DefaultSetting(DefaultMode::Position, 'en', 1))->toArray());
        self::assertSame(['mode' => 'none'], (new DefaultSetting(DefaultMode::None, null, 3))->toArray());
        self::assertSame(['mode' => 'language', 'language' => 'ja'], (new DefaultSetting(DefaultMode::Language, 'ja'))->toArray());
        self::assertFalse((new DefaultSetting(DefaultMode::None))->isLeave());
    }
}
