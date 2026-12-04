<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * The v1 JSON shape of a file's MediaInfo, `MediaInfo` in `api/openapi.yaml`.
 *
 * It publishes a chosen set of MediaInfo's fields under stable names rather than the whole
 * report, so a new MediaInfo release cannot change the contract. A track's `index` is its
 * stream order in the container.
 */
final class MediaInfoResource
{
    /** @return array<string, mixed> */
    public static function toArray(int $fileId, MediaInfoRecord $record): array
    {
        $general = $record->general;
        $music = $record->music;

        return [
            'fileId'  => $fileId,
            'general' => [
                'format'             => $general?->format,
                'formatProfile'      => $general?->formatProfile,
                'durationSeconds'    => $general?->duration,
                'overallBitsPerSecond' => $general?->overallBitRate,
                'sizeBytes'          => $general?->fileSize,
                'title'              => $general?->title,
                'encodedApplication' => $general?->encodedApplication,
                'encodedLibrary'     => $general?->encodedLibrary,
            ],
            'video'   => array_values(array_map(self::video(...), $record->videoTracks)),
            'audio'   => array_values(array_map(self::audio(...), $record->audioTracks)),
            'text'    => array_values(array_map(self::text(...), $record->textTracks)),
            'music'   => $music === null ? null : [
                'album'                     => $music->album,
                'albumArtist'               => $music->albumPerformer,
                'trackTitle'                => $music->trackTitle,
                'trackNumber'               => $music->trackPosition,
                'trackCount'                => $music->trackPositionTotal,
                'discNumber'                => $music->partPosition,
                'discCount'                 => $music->partPositionTotal,
                'artist'                    => $music->performer,
                'genre'                     => $music->genre,
                'recordedDate'              => $music->recordedDate,
                'musicbrainzReleaseId'      => $music->musicbrainzReleaseId,
                'musicbrainzReleaseGroupId' => $music->musicbrainzReleaseGroupId,
                'musicbrainzRecordingId'    => $music->musicbrainzRecordingId,
                'musicbrainzTrackId'        => $music->musicbrainzTrackId,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function video(MediaInfoVideo $track): array
    {
        return [
            'index'           => $track->streamOrder,
            'format'          => $track->format,
            'formatProfile'   => $track->formatProfile,
            'codecId'         => $track->codecId,
            'width'           => $track->width,
            'height'          => $track->height,
            'framesPerSecond' => $track->frameRate,
            'bitDepth'        => $track->bitDepth,
            'bitsPerSecond'   => $track->bitRate,
            'hdrFormat'       => $track->hdrFormat,
            'scanType'        => $track->scanType,
            'durationSeconds' => $track->duration,
            'language'        => $track->languageNormalized ?? $track->language,
            'title'           => $track->title,
            'default'         => $track->default,
            'forced'          => $track->forced,
        ];
    }

    /** @return array<string, mixed> */
    private static function audio(MediaInfoAudio $track): array
    {
        return [
            'index'           => $track->streamOrder,
            'format'          => $track->format,
            'commercialName'  => $track->formatCommercialIfAny,
            'codecId'         => $track->codecId,
            'channels'        => $track->channels,
            'channelLayout'   => $track->channelLayout,
            'samplingRateHz'  => $track->samplingRate,
            'bitDepth'        => $track->bitDepth,
            'bitsPerSecond'   => $track->bitRate,
            'durationSeconds' => $track->duration,
            'language'        => $track->languageNormalized ?? $track->language,
            'title'           => $track->title,
            'default'         => $track->default,
            'forced'          => $track->forced,
        ];
    }

    /** @return array<string, mixed> */
    private static function text(MediaInfoText $track): array
    {
        return [
            'index'    => $track->streamOrder,
            'format'   => $track->format,
            'codecId'  => $track->codecId,
            'language' => $track->languageNormalized ?? $track->language,
            'title'    => $track->title,
            'default'  => $track->default,
            'forced'   => $track->forced,
        ];
    }
}
