<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\DefaultSetting;
use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepSetting;
use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesSetting;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class TrackTypeSettingsTest extends TestCase
{
    public function testEachTypeStoresTheSettingsItOffersInTheBuildersOrder(): void
    {
        self::assertSame(
            ['default', 'missing_language', 'names'],
            array_keys(TrackRecipeV2Factory::typeSettings(StreamKind::Video)->toArray()),
        );
        self::assertSame(
            ['keep', 'order', 'default', 'missing_language', 'names'],
            array_keys(TrackRecipeV2Factory::typeSettings(StreamKind::Audio)->toArray()),
        );
        self::assertSame(
            ['keep', 'order', 'default', 'forced', 'sdh', 'missing_language', 'names'],
            array_keys(TrackRecipeV2Factory::typeSettings(StreamKind::Text)->toArray()),
        );
        self::assertSame(['mode' => 'leave'], TrackRecipeV2Factory::typeSettings(StreamKind::Text)->toArray()['forced']);
        self::assertSame(['mode' => 'leave'], TrackRecipeV2Factory::typeSettings(StreamKind::Text)->toArray()['sdh']);
    }

    public function testChangedCountCountsTheSettingsThatAreNotOnLeave(): void
    {
        self::assertSame(0, TrackRecipeV2Factory::typeSettings(StreamKind::Text)->changedCount());

        $text = TrackRecipeV2Factory::typeSettings(
            StreamKind::Text,
            keep: new KeepSetting(KeepMode::None, keepForced: true),
            default: new DefaultSetting(DefaultMode::Position, position: 1),
            names: new NamesSetting(NamesMode::Clear),
            forced: FlagMode::FromTitle,
            sdh: FlagMode::Clear,
        );

        self::assertSame(5, $text->changedCount());
        self::assertSame(['mode' => 'from_title'], $text->toArray()['forced']);
        self::assertSame(['mode' => 'clear'], $text->toArray()['sdh']);
    }
}
