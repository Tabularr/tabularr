<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\Config\Model\MediaKind;
use App\MediaInfo\ServarrQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The quality name Sonarr and Radarr give a source at a picture's size, as their own
 * AugmentQualityFromMediaInfo and QualityFinder decide it on the develop branches.
 */
final class ServarrQualityTest extends TestCase
{
    /** @return iterable<string, array{?int, ?int, ?int}> */
    public static function sizes(): iterable
    {
        yield '3840x2160' => [3840, 2160, 2160];
        yield 'width 3200' => [3200, 1340, 2160];
        yield 'height 2100' => [2800, 2100, 2160];
        yield '1920x1080' => [1920, 1080, 1080];
        yield 'width 1800' => [1800, 750, 1080];
        yield '1440x1080 by height' => [1440, 1080, 1080];
        yield 'height 1000' => [1300, 1000, 1080];
        yield '1916x1076' => [1916, 1076, 1080];
        yield '1280x720' => [1280, 720, 720];
        yield '1600x900 is 720 to them' => [1600, 900, 720];
        yield 'width 1200' => [1200, 500, 720];
        yield 'height 700' => [960, 700, 720];
        yield '1024x576' => [1024, 576, 576];
        yield '720x576' => [720, 576, 576];
        yield 'height 560' => [720, 560, 576];
        yield 'width 1000' => [1000, 400, 576];
        yield '720x540' => [720, 540, 480];
        yield '704x528' => [704, 528, 480];
        yield '720x480' => [720, 480, 480];
        yield '640x360' => [640, 360, 480];
        yield 'no height' => [640, null, null];
        yield 'no width' => [null, 480, null];
        yield 'neither' => [null, null, null];
        yield 'a large width alone' => [3840, 0, 2160];
    }

    #[DataProvider('sizes')]
    public function testTheResolutionIsTheirMediaInfoThreshold(?int $width, ?int $height, ?int $resolution): void
    {
        self::assertSame($resolution, ServarrQuality::resolution($width, $height));
    }

    /** @return iterable<string, array{string, MediaKind, int, ?string}> */
    public static function sonarrNames(): iterable
    {
        yield 'Sonarr, HDTV at 480' => ['HDTV-720p', MediaKind::Series, 480, 'SDTV'];
        yield 'Sonarr, HDTV at 576' => ['HDTV-576p', MediaKind::Series, 576, 'SDTV'];
        yield 'Sonarr, HDTV at 720' => ['HDTV-576p', MediaKind::Series, 720, 'HDTV-720p'];
        yield 'Sonarr, HDTV at 1080' => ['HDTV-720p', MediaKind::Series, 1080, 'HDTV-1080p'];
        yield 'Sonarr, HDTV at 2160' => ['HDTV-1080p', MediaKind::Series, 2160, 'HDTV-2160p'];
        yield 'Sonarr, SDTV at 720' => ['SDTV', MediaKind::Series, 720, 'HDTV-720p'];
        yield 'Sonarr, SDTV at 480' => ['SDTV', MediaKind::Series, 480, 'SDTV'];
        yield 'Sonarr, WEB-DL at 480' => ['WEBDL-720p', MediaKind::Series, 480, 'WEBDL-480p'];
        yield 'Sonarr, WEB-DL at 576' => ['WEBDL-1080p', MediaKind::Series, 576, 'WEBDL-480p'];
        yield 'Sonarr, WEB-DL at 720' => ['WEBDL-1080p', MediaKind::Series, 720, 'WEBDL-720p'];
        yield 'Sonarr, WEB-DL at 2160' => ['WEBDL-1080p', MediaKind::Series, 2160, 'WEBDL-2160p'];
        yield 'Sonarr, WEBRip at 576' => ['WEBRip-720p', MediaKind::Series, 576, 'WEBRip-480p'];
        yield 'Sonarr, WEBRip at 1080' => ['WEBRip-720p', MediaKind::Series, 1080, 'WEBRip-1080p'];
        yield 'Sonarr, Bluray at 480' => ['Bluray-720p', MediaKind::Series, 480, 'Bluray-480p'];
        yield 'Sonarr, Bluray at 576' => ['Bluray-720p', MediaKind::Series, 576, 'Bluray-576p'];
        yield 'Sonarr, Bluray at 1080' => ['Bluray-720p', MediaKind::Series, 1080, 'Bluray-1080p'];
        yield 'Sonarr, remux at 2160' => ['Bluray-1080p Remux', MediaKind::Series, 2160, 'Bluray-2160p Remux'];
        yield 'Sonarr, remux at 720 has no quality' => ['Bluray-1080p Remux', MediaKind::Series, 720, null];
        yield "Radarr's remux name to Sonarr" => ['Remux-1080p', MediaKind::Series, 1080, 'Bluray-1080p Remux'];
        yield 'Sonarr, DVD at 480' => ['DVD', MediaKind::Series, 480, 'DVD'];
        yield 'Sonarr, DVD at 576 rolls up to Bluray' => ['DVD', MediaKind::Series, 576, 'Bluray-576p'];
        yield 'Sonarr, DVD at 720' => ['DVD', MediaKind::Series, 720, 'Bluray-720p'];
        yield 'Sonarr, Raw-HD at 1080' => ['Raw-HD', MediaKind::Series, 1080, 'Raw-HD'];
        yield 'Sonarr, Raw-HD at 720 takes the next source' => ['Raw-HD', MediaKind::Series, 720, 'WEBDL-720p'];
        yield 'Sonarr, no BR-DISK in Sonarr' => ['BR-DISK', MediaKind::Series, 1080, null];
        yield 'Sonarr, no CAM in Sonarr' => ['CAM', MediaKind::Series, 480, null];
    }

    /** @return iterable<string, array{string, MediaKind, int, ?string}> */
    public static function radarrNames(): iterable
    {
        yield 'Radarr, HDTV at 480' => ['HDTV-720p', MediaKind::Movie, 480, 'SDTV'];
        yield 'Radarr, HDTV at 576 rolls up to Bluray' => ['HDTV-576p', MediaKind::Movie, 576, 'Bluray-576p'];
        yield 'Radarr, HDTV at 720' => ['HDTV-1080p', MediaKind::Movie, 720, 'HDTV-720p'];
        yield 'Radarr, WEB-DL at 480' => ['WEBDL-720p', MediaKind::Movie, 480, 'WEBDL-480p'];
        yield 'Radarr, WEB-DL at 576 rolls up to Bluray' => ['WEBDL-720p', MediaKind::Movie, 576, 'Bluray-576p'];
        yield 'Radarr, WEBRip at 2160' => ['WEBRip-1080p', MediaKind::Movie, 2160, 'WEBRip-2160p'];
        yield 'Radarr, Bluray at 576' => ['Bluray-1080p', MediaKind::Movie, 576, 'Bluray-576p'];
        yield 'Radarr, Bluray at 2160' => ['Bluray-1080p', MediaKind::Movie, 2160, 'Bluray-2160p'];
        yield 'Radarr, remux at 2160' => ['Remux-1080p', MediaKind::Movie, 2160, 'Remux-2160p'];
        yield 'Radarr, remux at 720 has no quality' => ['Remux-1080p', MediaKind::Movie, 720, null];
        yield "Sonarr's remux name to Radarr" => ['Bluray-1080p Remux', MediaKind::Movie, 1080, 'Remux-1080p'];
        yield 'Radarr, DVD has no resolution' => ['DVD', MediaKind::Movie, 1080, 'DVD'];
        yield 'Radarr, DVD-R at 480' => ['DVD-R', MediaKind::Movie, 480, 'DVD-R'];
        yield 'Radarr, SDTV at 720' => ['SDTV', MediaKind::Movie, 720, 'HDTV-720p'];
        yield 'Radarr, BR-DISK at 1080' => ['BR-DISK', MediaKind::Movie, 1080, 'BR-DISK'];
        yield 'Radarr, BR-DISK at 2160 has no quality' => ['BR-DISK', MediaKind::Movie, 2160, null];
        yield 'Radarr, Raw-HD at 1080' => ['Raw-HD', MediaKind::Movie, 1080, 'Raw-HD'];
        yield 'Radarr, CAM has no resolution' => ['CAM', MediaKind::Movie, 1080, 'CAM'];
    }

    #[DataProvider('sonarrNames')]
    #[DataProvider('radarrNames')]
    public function testEachSourceAndSizeClassTakesTheirQualityName(string $token, MediaKind $kind, int $resolution, ?string $expected): void
    {
        self::assertSame($expected, ServarrQuality::name($kind, $token, $resolution));
    }

    public function testATokenThatNamesNoQualityHasNone(): void
    {
        self::assertNull(ServarrQuality::name(MediaKind::Series, 'x265', 1080));
        self::assertNull(ServarrQuality::name(MediaKind::Series, 'HDTV', 1080));
        self::assertNull(ServarrQuality::name(MediaKind::Music, 'HDTV-720p', 1080));
    }

    /** @return iterable<string, array{string, MediaKind, int, int, string}> */
    public static function names(): iterable
    {
        yield 'Crazy for Palace' => ['Crazy for Palace (2013) - S01E01 - Pilot [HDTV-576p][x265][AAC 2.0]', MediaKind::Series, 720, 576, 'Crazy for Palace (2013) - S01E01 - Pilot [SDTV][x265][AAC 2.0]'];
        yield 'a 720p upgrade of an SDTV file' => ['Show - S01E01 - Pilot [SDTV][x265]', MediaKind::Series, 1280, 720, 'Show - S01E01 - Pilot [HDTV-720p][x265]'];
        yield 'a revision word stays' => ['Show - S01E01 - Pilot [WEBDL-1080p Proper][x265]', MediaKind::Series, 1280, 720, 'Show - S01E01 - Pilot [WEBDL-720p Proper][x265]'];
        yield 'an anime version stays' => ['Show - S01E01 - 001 - [CR][WEBDL-1080p v4][8bit][x265]', MediaKind::Series, 1920, 1080, 'Show - S01E01 - 001 - [CR][WEBDL-1080p v4][8bit][x265]'];
        yield 'any letter case' => ['Show - S01E01 [hdtv-720P]', MediaKind::Series, 720, 480, 'Show - S01E01 [SDTV]'];
        yield 'a Radarr remux' => ['Movie (2020) [Remux-1080p][HEVC]', MediaKind::Movie, 3840, 2160, 'Movie (2020) [Remux-2160p][HEVC]'];
        yield 'Sonarr default naming, no brackets' => ['Show - S01E01 - Pilot HDTV-720p', MediaKind::Series, 720, 480, 'Show - S01E01 - Pilot SDTV'];
        yield 'a bare DVD word is no token' => ['Show.S01E01.DVD.x264-GROUP', MediaKind::Series, 720, 576, 'Show.S01E01.DVD.x264-GROUP'];
        yield 'a bracketed DVD is a token' => ['Show - S01E01 [DVD][x264]', MediaKind::Series, 720, 576, 'Show - S01E01 [Bluray-576p][x264]'];
        yield 'no quality to give leaves the token' => ['Show - S01E01 [Bluray-1080p Remux]', MediaKind::Series, 1280, 720, 'Show - S01E01 [Bluray-1080p Remux]'];
        yield 'a resolution alone is no quality token' => ['Show - S01E01 [576p][x265]', MediaKind::Series, 720, 480, 'Show - S01E01 [576p][x265]'];
    }

    #[DataProvider('names')]
    public function testANamesQualityTokenTakesTheirName(string $name, MediaKind $kind, int $width, int $height, string $expected): void
    {
        self::assertSame($expected, ServarrQuality::translateName($kind, $name, $width, $height));
    }

    public function testTheQualityNameANameCarries(): void
    {
        self::assertSame('SDTV', ServarrQuality::nameIn('Show - S01E01 [SDTV][x265]'));
        self::assertSame('Bluray-1080p Remux', ServarrQuality::nameIn('Show - S01E01 [Bluray-1080p Remux]'));
        self::assertSame('HDTV-576p', ServarrQuality::nameIn('Show - S01E01 - Pilot [HDTV-576p][x265]'));
        self::assertNull(ServarrQuality::nameIn('Show.S01E01.DVD.x264-GROUP'));
        self::assertNull(ServarrQuality::nameIn('Show - S01E01 [1080p]'));
    }

    /**
     * A quality name with no resolution is spelled as Sonarr and Radarr spell it, so a file named
     * `[DVD]` is given DVD and never the first name of their lists.
     */
    public function testAQualityNameWithNoResolutionKeepsItsOwnName(): void
    {
        foreach (['DVD', 'DVD-R', 'Raw-HD', 'BR-DISK', 'CAM', 'TELESYNC', 'TELECINE', 'WORKPRINT', 'DVDSCR', 'REGIONAL', 'SDTV'] as $name) {
            self::assertSame($name, ServarrQuality::nameIn('Show - S01E01 [' . $name . ']'), $name);
            self::assertSame($name, ServarrQuality::nameIn('Show - S01E01 [' . strtolower($name) . ' Proper]'), strtolower($name));
        }
    }
}
