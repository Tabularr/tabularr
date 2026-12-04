<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\IfNoneMatch;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepSetting;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class KeepSettingTest extends TestCase
{
    public function testLeaveAsIsIsTheDefaultAndStoresItsModeAlone(): void
    {
        $keep = new KeepSetting(languages: ['en'], removeCommentary: true);

        self::assertTrue($keep->isLeave());
        self::assertSame(['mode' => 'leave'], $keep->toArray(StreamKind::Audio));
        self::assertSame(IfNoneMatch::KeepAll, (new KeepSetting())->ifNoneMatch);
    }

    public function testNoneStoresItsModeAlone(): void
    {
        $keep = new KeepSetting(KeepMode::None, ['en'], keepForced: true);

        self::assertSame(['mode' => 'none'], $keep->toArray(StreamKind::Text));
    }

    public function testAudioStoresTheCommentaryRemoval(): void
    {
        $keep = new KeepSetting(KeepMode::Only, ['tl', 'en'], removeCommentary: true, removeSdh: true, keepForced: true);

        self::assertFalse($keep->isLeave());
        self::assertSame([
            'mode' => 'only',
            'languages' => ['tl', 'en'],
            'remove_commentary' => true,
            'remove_no_language' => false,
            'one_per_language' => false,
            'if_none_match' => 'keep_all',
        ], $keep->toArray(StreamKind::Audio));
    }

    public function testSubtitlesStoreTheForcedKeepAndTheSdhRemoval(): void
    {
        $keep = new KeepSetting(KeepMode::Except, ['es'], removeCommentary: true, removeSdh: true, keepForced: true, removeNoLanguage: true, onePerLanguage: true, ifNoneMatch: IfNoneMatch::Remove);

        self::assertSame([
            'mode' => 'except',
            'languages' => ['es'],
            'keep_forced' => true,
            'remove_sdh' => true,
            'remove_no_language' => true,
            'one_per_language' => true,
            'if_none_match' => 'remove',
        ], $keep->toArray(StreamKind::Text));
    }
}
