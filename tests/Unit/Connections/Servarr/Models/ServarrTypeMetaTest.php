<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrTitleEditField;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use PHPUnit\Framework\TestCase;

final class ServarrTypeMetaTest extends TestCase
{
    public function testForTypeRadarr(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        self::assertSame('radarr', $meta->type);
        self::assertSame('v3', $meta->apiVersion);
        self::assertSame('movie', $meta->endpoint);
        self::assertSame('movieId', $meta->idField);
        self::assertSame('tmdb', $meta->idType);
        self::assertSame('RescanMovie', $meta->rescanCommand);
        self::assertSame('movieFileId', $meta->fileRenameIdField);
        self::assertSame('movieFileIds', $meta->fileEditorIdField);
        self::assertSame('/moviefile/editor', $meta->fileEditorEndpoint);
        self::assertSame('/moviefile', $meta->fileApiPath);
        self::assertSame('moviefile', $meta->fileApiSingular);
        self::assertSame('path', $meta->filePathField);
        self::assertSame('movie', $meta->entityLabel);
        self::assertSame('movie', $meta->fileLabel);
        // The premiere is the release date, and the home release is read beside it.
        self::assertSame('inCinemas', $meta->releaseDateField);
        self::assertSame('releaseDate', $meta->homeReleaseDateField);
        self::assertContains('inCinemas', $meta->itemKeys);
        self::assertContains('releaseDate', $meta->itemKeys);
        self::assertContains('images', $meta->itemKeys);
        self::assertSame(['coverType'], $meta->itemNestedKeys['images'] ?? null);
        foreach (['sortTitle', 'originalTitle', 'alternateTitles'] as $variantKey) {
            self::assertContains($variantKey, $meta->itemKeys, $variantKey . ' feeds the mediamanager_titles identity columns.');
        }
        self::assertSame('title', $meta->itemFlattenKeys['alternateTitles'] ?? null);
    }

    public function testForTypeSonarr(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertSame('sonarr', $meta->type);
        self::assertSame('v3', $meta->apiVersion);
        self::assertSame('series', $meta->endpoint);
        self::assertSame('seriesId', $meta->idField);
        self::assertSame('tvdb', $meta->idType);
        self::assertSame('RescanSeries', $meta->rescanCommand);
        self::assertSame('episodeFileId', $meta->fileRenameIdField);
        self::assertSame('episodeFileIds', $meta->fileEditorIdField);
        self::assertSame('/episodefile/editor', $meta->fileEditorEndpoint);
        self::assertSame('/episodefile', $meta->fileApiPath);
        self::assertSame('episodeFile', $meta->fileApiSingular);
        self::assertSame('relativePath', $meta->filePathField);
        self::assertSame('series', $meta->entityLabel);
        self::assertSame('episode', $meta->fileLabel);
        self::assertSame('firstAired', $meta->releaseDateField);
        self::assertSame('', $meta->homeReleaseDateField);
        self::assertContains('images', $meta->itemKeys);
        self::assertSame(['coverType'], $meta->itemNestedKeys['images'] ?? null);
        // A series record has no `originalTitle`, but the key list is the union of both
        // types by design, so requesting it here costs nothing and guards the day it appears.
        foreach (['sortTitle', 'originalTitle', 'alternateTitles'] as $variantKey) {
            self::assertContains($variantKey, $meta->itemKeys, $variantKey . ' feeds the mediamanager_titles identity columns.');
        }
        self::assertSame('title', $meta->itemFlattenKeys['alternateTitles'] ?? null);
    }

    public function testForTypeLidarr(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        self::assertSame('lidarr', $meta->type);
        self::assertSame('v1', $meta->apiVersion);
        self::assertSame('artist', $meta->endpoint);
        self::assertSame('artistId', $meta->idField);
        self::assertSame('musicbrainz', $meta->idType);
        self::assertSame('trackFileId', $meta->fileRenameIdField);
        self::assertSame('/trackfile', $meta->fileApiPath);
        self::assertSame('path', $meta->filePathField);
        self::assertSame('artist', $meta->entityLabel);
        self::assertSame('track', $meta->fileLabel);
        self::assertContains('albumId', $meta->fileKeys);
        self::assertContains('artistId', $meta->fileKeys);
        self::assertContains('images', $meta->itemKeys);
        self::assertSame(['coverType'], $meta->itemNestedKeys['images'] ?? null);
    }

    public function testForTypeUnknownReturnsNull(): void
    {
        self::assertNull(ServarrTypeMeta::forType(''));
        self::assertNull(ServarrTypeMeta::forType('unknown'));
    }

    public function testRadarrFileKeys(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        self::assertContains('movieId', $meta->fileKeys);
        self::assertContains('relativePath', $meta->fileKeys);
        self::assertContains('quality', $meta->fileKeys);
        self::assertContains('customFormats', $meta->fileKeys);
        self::assertContains('customFormatScore', $meta->fileKeys);
    }

    public function testSonarrFileKeys(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertContains('seriesId', $meta->fileKeys);
        self::assertContains('seasonNumber', $meta->fileKeys);
        self::assertContains('relativePath', $meta->fileKeys);
        self::assertContains('quality', $meta->fileKeys);
        self::assertContains('releaseType', $meta->fileKeys);
    }

    public function testRadarrQualityProfileKeys(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        self::assertContains('name', $meta->qualityProfileKeys);
        self::assertContains('upgradeAllowed', $meta->qualityProfileKeys);
        self::assertContains('cutoff', $meta->qualityProfileKeys);
        self::assertContains('language', $meta->qualityProfileKeys);
        self::assertContains('id', $meta->qualityProfileKeys);
    }

    public function testSonarrQualityProfileKeys(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertContains('name', $meta->qualityProfileKeys);
        self::assertContains('upgradeAllowed', $meta->qualityProfileKeys);
        self::assertContains('cutoff', $meta->qualityProfileKeys);
        self::assertContains('id', $meta->qualityProfileKeys);
        // Sonarr does NOT have 'language' in quality profile keys (unlike Radarr)
        self::assertNotContains('language', $meta->qualityProfileKeys);
    }

    public function testRadarrAndSonarrDiffer(): void
    {
        $radarr = ServarrTypeMeta::forType('radarr');
        $sonarr = ServarrTypeMeta::forType('sonarr');

        self::assertNotNull($radarr);
        self::assertNotNull($sonarr);

        self::assertNotSame($radarr->endpoint, $sonarr->endpoint);
        self::assertNotSame($radarr->idField, $sonarr->idField);
        self::assertNotSame($radarr->filePathField, $sonarr->filePathField);
    }
    public function testEditTitleFieldsAreDeclaredPerTypeAndLidarrHasNone(): void
    {
        $radarr = ServarrTypeMeta::forType('radarr');
        $sonarr = ServarrTypeMeta::forType('sonarr');
        $lidarr = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($radarr);
        self::assertNotNull($sonarr);
        self::assertNotNull($lidarr);

        self::assertSame(
            ['monitored', 'qualityProfileId', 'minimumAvailability', 'path', 'tags'],
            array_map(static fn(ServarrTitleEditField $field): string => $field->value, $radarr->titleEditFields),
        );
        self::assertSame(
            ['monitored', 'monitorNewItems', 'seasonFolder', 'qualityProfileId', 'seriesType', 'language', 'seasonType', 'path', 'tags'],
            array_map(static fn(ServarrTitleEditField $field): string => $field->value, $sonarr->titleEditFields),
        );
        self::assertSame([], $lidarr->titleEditFields);
        self::assertSame('RefreshSeries', $sonarr->refreshCommand);
        self::assertSame('RefreshMovie', $radarr->refreshCommand);
    }
}
