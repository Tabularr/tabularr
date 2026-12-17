<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Config\Model\SonarrSeriesType;
use App\Connections\Servarr\Models\SonarrSeriesFields;
use PHPUnit\Framework\TestCase;

/** Sonarr 5's episode order and metadata language, read from the lab captures and edge shapes. */
final class SonarrSeriesFieldsTest extends TestCase
{
    public function testTheSonarr5HaruhiCaptureNamesItsOrderAndLanguage(): void
    {
        $series = self::capture('sonarr5-series-haruhi.json');

        self::assertSame('official', SonarrSeriesFields::episodeOrder($series));
        self::assertSame('Aired Order', SonarrSeriesFields::episodeOrderName($series));
        self::assertSame('English', SonarrSeriesFields::metadataLanguage($series));
    }

    public function testTheSonarr4CaptureCarriesNeither(): void
    {
        $series = self::capture('sonarr4-series-haruhi.json');

        self::assertNull(SonarrSeriesFields::episodeOrder($series));
        self::assertNull(SonarrSeriesFields::episodeOrderName($series));
        self::assertNull(SonarrSeriesFields::metadataLanguage($series));
    }

    public function testTheOrderNameComesFromTheMatchingType(): void
    {
        $orders = [['name' => 'Aired Order', 'type' => 'official'], ['name' => 'DVD Order', 'type' => 'dvd'], ['name' => '2009 Series', 'type' => 'alternate']];

        self::assertSame('2009 Series', SonarrSeriesFields::episodeOrderName(['seasonType' => 'alternate', 'seasonTypes' => $orders]));
        self::assertNull(SonarrSeriesFields::episodeOrderName(['seasonType' => 'altdvd', 'seasonTypes' => $orders]), 'An order the list does not offer has no name.');
        self::assertNull(SonarrSeriesFields::episodeOrderName(['seasonType' => 'official', 'seasonTypes' => []]), 'A series Sonarr 5 has not refreshed lists no orders.');
        self::assertSame('official', SonarrSeriesFields::episodeOrder(['seasonType' => ' official ']));
    }

    public function testAMalformedLanguageIsNull(): void
    {
        self::assertNull(SonarrSeriesFields::metadataLanguage(['language' => 'English']));
        self::assertNull(SonarrSeriesFields::metadataLanguage(['language' => ['id' => 1]]));
        self::assertSame('Japanese', SonarrSeriesFields::metadataLanguage(['language' => ['id' => 8, 'name' => 'Japanese']]));
    }

    /** @return array<string, mixed> */
    private static function capture(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(__DIR__ . '/../../../../Fixtures/Servarr/' . $file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Every Sonarr answers the type of a series, and Radarr answers none. */
    public function testTheSeriesTypeIsReadFromEverySonarr(): void
    {
        self::assertSame(SonarrSeriesType::Anime, SonarrSeriesFields::seriesType(['seriesType' => 'anime']));
        self::assertNull(SonarrSeriesFields::seriesType(['title' => 'A Movie']));
    }

    /** Use Season Folders is a series' own setting, and Radarr's movie carries none. */
    public function testUseSeasonFoldersIsReadOnlyWhenSonarrAnswersIt(): void
    {
        self::assertTrue(SonarrSeriesFields::seasonFolders(['seasonFolder' => true]));
        self::assertFalse(SonarrSeriesFields::seasonFolders(['seasonFolder' => false]));
        self::assertNull(SonarrSeriesFields::seasonFolders(['title' => 'A Movie']));
        self::assertNull(SonarrSeriesFields::seasonFolders(['seasonFolder' => 'yes']));
    }
}
