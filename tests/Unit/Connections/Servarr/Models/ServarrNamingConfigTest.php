<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrNamingConfig;
use PHPUnit\Framework\TestCase;

final class ServarrNamingConfigTest extends TestCase
{
    public function testSonarrUsesItsEpisodeLayout(): void
    {
        $config = new ServarrNamingConfig('sonarr', 'Sonarr', 'episode', '', '', 'movie');
        self::assertSame('episode', $config->standardLayout());
    }

    public function testWhitespaceDailyFormatDoesNotHideAnAnimeDisagreement(): void
    {
        $config = new ServarrNamingConfig('sonarr', 'Sonarr', '{Custom Formats}{Quality}', '  ', '{Quality}{Custom Formats}', '');
        self::assertNotNull($config->episodeFormatDisagreement());
        $agreeing = new ServarrNamingConfig('sonarr', 'Sonarr', '{Custom Formats}', '  ', '{Custom Formats}', '');
        self::assertNull($agreeing->episodeFormatDisagreement());
    }

    public function testNonSonarrFormatsNeverProduceEpisodeWarnings(): void
    {
        $config = new ServarrNamingConfig('radarr', 'Radarr', '{Custom Formats}', '{Quality}', '', 'movie');
        self::assertNull($config->episodeFormatDisagreement());
    }

    public function testCustomFormatSlotsCoverAbsentPresentAndBothPositions(): void
    {
        self::assertSame('absent', ServarrNamingConfig::customFormatsSlot('{Quality}'));
        self::assertSame('present', ServarrNamingConfig::customFormatsSlot('{custom formats}'));
        self::assertSame('before_quality', ServarrNamingConfig::customFormatsSlot('Custom Formats Quality'));
        self::assertSame('after_quality', ServarrNamingConfig::customFormatsSlot('Quality Custom Formats'));
    }

    public function testAgreeingFormatsProduceNoWarning(): void
    {
        $config = new ServarrNamingConfig(
            'sonarr',
            'Sonarr',
            '{[Custom Formats]}{[Quality Full]}',
            '{[Custom Formats]}{[Quality Full]}',
            '{[Custom Formats]}{[Quality Full]}',
            '',
        );

        self::assertNull($config->episodeFormatDisagreement());
    }

    public function testEmptyDailyAndAnimeProduceNoWarning(): void
    {
        $config = new ServarrNamingConfig(
            'sonarr',
            'Sonarr',
            '{[Custom Formats]}{[Quality Full]}',
            '',
            '',
            '',
        );

        self::assertNull($config->episodeFormatDisagreement());
    }

    public function testCfTokenAtADifferentRelativePositionWarns(): void
    {
        $config = new ServarrNamingConfig(
            'sonarr',
            'Sonarr',
            '{[Custom Formats]}{[Quality Full]}',
            '{[Quality Full]}{[Custom Formats]}',
            '',
            '',
        );

        self::assertNotNull($config->episodeFormatDisagreement());
        self::assertStringContainsString('Daily/Anime', $config->episodeFormatDisagreement());
    }

    public function testCfTokenAbsentFromDailyWarns(): void
    {
        $config = new ServarrNamingConfig(
            'sonarr',
            'Sonarr',
            '{[Custom Formats]}{[Quality Full]}',
            '{[Quality Full]}',
            '',
            '',
        );

        self::assertNotNull($config->episodeFormatDisagreement());
    }

    public function testRadarrNeverWarnsAboutEpisodeFormats(): void
    {
        $config = new ServarrNamingConfig(
            'radarr',
            'Radarr',
            '',
            '',
            '',
            '{[Quality Full]}{[Custom Formats]}',
        );

        self::assertNull($config->episodeFormatDisagreement());
        self::assertSame('{[Quality Full]}{[Custom Formats]}', $config->standardLayout());
    }
}
