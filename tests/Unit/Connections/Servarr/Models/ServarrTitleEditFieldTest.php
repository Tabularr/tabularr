<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrTitleEditField;
use App\Core\Utils\NameMark;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use PHPUnit\Framework\TestCase;

final class ServarrTitleEditFieldTest extends TestCase
{
    public function testEachFieldIsKeyedByTheRecordKeyItWrites(): void
    {
        self::assertSame(
            ['monitored', 'monitorNewItems', 'seasonFolder', 'qualityProfileId', 'seriesType', 'minimumAvailability', 'language', 'seasonType', 'path', 'tags'],
            array_map(static fn(ServarrTitleEditField $field): string => $field->value, ServarrTitleEditField::cases()),
        );
    }

    public function testTheKindsFollowTheControls(): void
    {
        self::assertSame(MediaManagerTitleFieldKind::Toggle, ServarrTitleEditField::Monitored->kind());
        self::assertSame(MediaManagerTitleFieldKind::Toggle, ServarrTitleEditField::SeasonFolder->kind());
        self::assertSame(MediaManagerTitleFieldKind::Path, ServarrTitleEditField::Path->kind());
        self::assertSame(MediaManagerTitleFieldKind::Tags, ServarrTitleEditField::Tags->kind());
        foreach ([ServarrTitleEditField::NewSeasons, ServarrTitleEditField::QualityProfile, ServarrTitleEditField::SeriesType,
            ServarrTitleEditField::MinimumAvailability, ServarrTitleEditField::MetadataLanguage, ServarrTitleEditField::EpisodeOrder] as $field) {
            self::assertSame(MediaManagerTitleFieldKind::Choice, $field->kind(), $field->value);
        }
    }

    public function testOnlyTheSonarrFiveRowsAndNewSeasonsDependOnTheRecord(): void
    {
        self::assertSame('monitorNewItems', ServarrTitleEditField::NewSeasons->presenceKey());
        self::assertSame('language', ServarrTitleEditField::MetadataLanguage->presenceKey());
        self::assertSame('seasonTypes', ServarrTitleEditField::EpisodeOrder->presenceKey());
        self::assertNull(ServarrTitleEditField::Monitored->presenceKey());
        self::assertNull(ServarrTitleEditField::MinimumAvailability->presenceKey());
    }

    public function testSeriesTypeLanguageAndEpisodeOrderChangesQueueARefresh(): void
    {
        $queuing = array_values(array_filter(
            ServarrTitleEditField::cases(),
            static fn(ServarrTitleEditField $field): bool => $field->queuesRefresh(),
        ));

        self::assertSame([ServarrTitleEditField::SeriesType, ServarrTitleEditField::MetadataLanguage, ServarrTitleEditField::EpisodeOrder], $queuing);
    }

    public function testFixedOptionsUseTheAppsValues(): void
    {
        self::assertSame(['announced', 'inCinemas', 'released'], array_keys(ServarrTitleEditField::MinimumAvailability->fixedOptions()));
        self::assertSame(['standard', 'daily', 'anime'], array_keys(ServarrTitleEditField::SeriesType->fixedOptions()));
        self::assertSame(['all', 'none'], array_keys(ServarrTitleEditField::NewSeasons->fixedOptions()));
        self::assertSame([], ServarrTitleEditField::QualityProfile->fixedOptions());
    }

    public function testDescriptionsNameTheProductAndTheEntity(): void
    {
        self::assertSame('Radarr searches for this movie while it is monitored.', ServarrTitleEditField::Monitored->description('Radarr', 'movie'));
        self::assertSame(NameMark::fromStars('Sonarr keeps this series in this folder. *Move Title* moves it.'), ServarrTitleEditField::Path->description('Sonarr', 'series'));
        foreach (ServarrTitleEditField::cases() as $field) {
            self::assertStringEndsWith('.', $field->description('Sonarr', 'series'));
            self::assertNotSame('', $field->label());
        }
    }
}
