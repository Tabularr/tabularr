<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/** Constructs immutable track snapshots from normalized adapter values. */
final class TrackSnapshotFactory
{
    /** @param array<string, TrackFlagState> $flags */
    public static function create(
        ?string $uid,
        StreamKind $streamKind,
        int $streamOrder,
        int $streamKindOrder,
        string $language,
        string $rawLanguage,
        string $title,
        string $format,
        ?int $channels,
        string $channelLayout,
        string $serviceKind,
        array $flags,
        ?string $formatCommercial = null,
        ?int $bitRate = null,
        ?int $samplingRate = null,
        ?int $bitDepth = null,
        ?int $height = null,
        ?string $hdrFormat = null,
        ?string $formatProfile = null,
        ?int $cueCount = null,
        ?float $duration = null,
        ?string $codecId = null,
        ?int $width = null,
        ?float $frameRate = null,
    ): TrackSnapshot {
        return new TrackSnapshot(
            uid: $uid,
            streamKind: $streamKind,
            streamOrder: $streamOrder,
            streamKindOrder: $streamKindOrder,
            language: $language,
            rawLanguage: $rawLanguage,
            title: $title,
            format: $format,
            channels: $channels,
            channelLayout: $channelLayout,
            serviceKind: $serviceKind,
            flags: $flags,
            formatCommercial: $formatCommercial,
            bitRate: $bitRate,
            samplingRate: $samplingRate,
            bitDepth: $bitDepth,
            height: $height,
            hdrFormat: $hdrFormat,
            formatProfile: $formatProfile,
            cueCount: $cueCount,
            duration: $duration,
            codecId: $codecId,
            width: $width,
            frameRate: $frameRate,
        );
    }
}
