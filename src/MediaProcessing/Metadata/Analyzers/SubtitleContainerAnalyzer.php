<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Analyzers;

use App\Core\Utils\Cast;
use App\MediaInfo\Models\MediaInfoRecord;

class SubtitleContainerAnalyzer
{
    /**
     * @param array{media: array{track: array<int, array<string, mixed>>}} $mediaInfo
     * @return array{includeIndexes:array<int, int>, skipped:array<int, string>}
     */
    public function planMp4SubtitleMapping(array $mediaInfo): array
    {
        $includeIndexes = [];
        $skipped = [];
        $subtitleStreamIndex = 0;

        foreach ($mediaInfo['media']['track'] ?? [] as $track) {
            if (($track['@type'] ?? '') !== 'Text') {
                continue;
            }

            $format = strtoupper(Cast::toString($track['Format'] ?? ''));
            $codecId = strtoupper(Cast::toString($track['CodecID'] ?? ''));
            $streamLabel = Cast::toString($track['ID'] ?? $subtitleStreamIndex);

            if (self::isTextSubtitleConvertibleToMp4($format, $codecId)) {
                $includeIndexes[] = $subtitleStreamIndex;
            } else {
                $skipped[$subtitleStreamIndex] = sprintf(
                    'Skipping subtitle stream %s for MP4 (Format=%s CodecID=%s)',
                    $streamLabel,
                    $format !== '' ? $format : 'UNKNOWN',
                    $codecId !== '' ? $codecId : 'UNKNOWN',
                );
            }

            $subtitleStreamIndex++;
        }

        return [
            'includeIndexes' => $includeIndexes,
            'skipped'        => $skipped,
        ];
    }

    /**
     * The subtitle tracks of a record that an MP4 cannot hold, such as "subtitle 2 (PGS)",
     * counted from 1 among the subtitles. The same test as the MP4 remux plan.
     *
     * @return list<string>
     */
    public static function mp4IncompatibleSubtitles(MediaInfoRecord $record): array
    {
        $incompatible = [];
        foreach (array_values($record->textTracks) as $position => $track) {
            $format = strtoupper($track->format ?? '');
            $codecId = strtoupper($track->codecId ?? '');
            if (!self::isTextSubtitleConvertibleToMp4($format, $codecId)) {
                $incompatible[] = 'subtitle ' . ($position + 1) . ' (' . ($track->format ?? $track->codecId ?? 'unknown') . ')';
            }
        }
        return $incompatible;
    }

    /**
     * The styled subtitle tracks of a record, ASS and SSA, such as "subtitle 1 (ASS)", counted
     * from 1 among the subtitles, which an MP4 holds as plain text: the words and times stay,
     * and the styling, positions, and effects are lost.
     *
     * @return list<string>
     */
    public static function mp4FlattenedSubtitles(MediaInfoRecord $record): array
    {
        $flattened = [];
        foreach (array_values($record->textTracks) as $position => $track) {
            $format = strtoupper($track->format ?? '');
            $codecId = strtoupper($track->codecId ?? '');
            if (str_contains($format, 'ASS') || str_contains($format, 'SSA') || str_contains($codecId, 'S_TEXT/ASS') || str_contains($codecId, 'S_TEXT/SSA')) {
                $flattened[] = 'subtitle ' . ($position + 1) . ' (' . ($track->format ?? $track->codecId ?? 'ASS') . ')';
            }
        }

        return $flattened;
    }

    private static function isTextSubtitleConvertibleToMp4(string $format, string $codecId): bool
    {
        if (str_contains($format, 'WEBVTT') || str_contains($codecId, 'WEBVTT')) {
            // ffmpeg often reports S_TEXT/WEBVTT in MKV as unknown or none, so it is
            // skipped to keep the MP4 remux working.
            return false;
        }

        if (
            str_contains($format, 'SUBRIP')
            || str_contains($format, 'SRT')
            || str_contains($codecId, 'SRT')
            || str_contains($format, 'ASS')
            || str_contains($format, 'SSA')
            || str_contains($codecId, 'ASS')
            || str_contains($codecId, 'SSA')
            || str_contains($format, 'TEXT')
            || str_contains($format, 'UTF')
            || str_contains($format, 'TIMED_TEXT')
            || str_contains($format, 'MOV_TEXT')
            || str_contains($codecId, 'TX3G')
        ) {
            return true;
        }

        if (
            str_contains($format, 'PGS')
            || str_contains($format, 'HDMV_PGS')
            || str_contains($format, 'VOB')
            || str_contains($format, 'DVD_SUBTITLE')
            || str_contains($format, 'IMAGE')
        ) {
            return false;
        }

        return false;
    }
}
