<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Analyzers;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;

class MediaInfoAnalyzer
{
    /**
     * @return Result<bool>
     */
    public function hasAudioVideo(MediaInfoRecord $record): Result
    {
        return Result::successWithBool(
            $record->general !== null && $record->videoTracks !== [] && $record->audioTracks !== [],
            '',
            LogLevel::Debug,
        );
    }

    /**
     * @return Result<bool>
     */
    public function hasFrameCount(MediaInfoRecord $record): Result
    {
        return Result::successWithBool($record->general?->frameCount !== null);
    }

    /**
     * @return Result<bool>
     */
    public function isStreamable(MediaInfoRecord $record): Result
    {
        return Result::successWithBool(
            $record->videoTracks !== [] && $record->audioTracks !== [] && $record->general?->isStreamable === true,
        );
    }

    /**
     * @param int $fileSize
     * @param float $diff
     * @return Result<bool>
     */
    public function isValidStreamSize(MediaInfoRecord $record, int $fileSize, float $diff): Result
    {
        if (!$fileSize) {
            return Result::fileSystemFailure('File Size Cannot Be Determined.');
        }

        $general_streamSize = $video_streamSize = $audio_streamSize = $text_streamSize = 0;
        $text_multiplier = 1;

        $general_streamSize = $record->general === null ? 0 : ($record->general->streamSize ?? 0);
        foreach ($record->videoTracks as $track) {
            $video_streamSize += $track->streamSize ?? 0;
        }
        foreach ($record->audioTracks as $track) {
            $audio_streamSize += $track->streamSize ?? 0;
        }
        foreach ($record->textTracks as $track) {
            if ($track->streamSize !== null) {
                if (($track->misc['MuxingMode'] ?? null) === 'zlib' && $track->codecId === 'S_HDMV/PGS') {
                    $text_multiplier = 0.5;
                }
                $text_streamSize += $track->streamSize * $text_multiplier;
                $text_multiplier = 1;
            }
        }

        if (!$video_streamSize) {
            // Send it to be remuxed.
            return Result::successWithBool(false, 'The video stream size is not recorded, so the file does not pass this check.');
        }
        $streamSize = ($general_streamSize + $video_streamSize + $audio_streamSize + $text_streamSize);
        if ($streamSize > ($fileSize * (1 + $diff))) {
            return Result::successWithBool(false, 'The stream sizes add up to more than the file size allows, so the file does not pass this check.');
        }
        if ($streamSize < ($fileSize * (1 - $diff))) {
            return Result::successWithBool(false, 'The stream sizes add up to less than the file size requires, so the file does not pass this check.');
        }
        return Result::successWithBool(true);
    }

    /**
     * @return string|null
     */
    public function getVideoFormat(MediaInfoRecord $record): ?string
    {
        $videoFormat = '';
        $validFormats = ['hevc' => 'hevc', 'avc' => 'avc', 'av1' => 'av1'];

        foreach ($record->videoTracks as $track) {
            if ($track->format !== null) {
                $format = strtolower($track->format);
                if (isset($validFormats[$format])) {
                    $videoFormat = $validFormats[$format];
                }
            }
        }
        return $videoFormat;
    }

    /**
     * @return string|null
     */
    public function getVideoResolution(MediaInfoRecord $record): ?string
    {
        $height = 0;
        $width = 0;

        foreach ($record->videoTracks as $track) {
            if ($track->height !== null && $track->height > $height) {
                $height = $track->height;
            }
            if ($track->width !== null && $track->width > $width) {
                $width = $track->width;
            }
        }

        if (!$height || !$width) {
            return null;
        }

        if ($height === 2160 || $width === 3840 || $width === 4096) {
            return '2160p';
        }
        if ($height === 1080 || $width === 1920) {
            return '1080p';
        }
        if ($height === 720 || $width === 1280) {
            return '720p';
        }
        if ($height === 576) {
            return '576p';
        }
        if ($height === 480) {
            return '480p';
        }

        if ($height >= 2376 && $width >= 4224) {
            return '';
        }
        if ($height >= 1584 && $width >= 2816) {
            return '2160p';
        }
        if ($height >= 778 && $width >= 1404) {
            return '1080p';
        }
        if ($height >= 634 && $width >= 792) {
            return '720p';
        }
        if ($height >= 528 && $width >= 792) {
            return '576p';
        }
        if ($height < 528 && $width < 792) {
            return '480p';
        }
        return null;
    }

    /**
     * Extract language code from a single MediaInfo track.
     *
     */
    public function getLanguageFromTrack(MediaInfoAudio|MediaInfoText $track): ?string
    {
        return $track->languageNormalized;
    }

    /**
     * Returns unique audio languages in track order as ISO-639-1 style uppercase codes.
     *
     * @return array<int, string>
     */
    public function getAudioLanguages(MediaInfoRecord $record): array
    {
        $languages = [];

        foreach ($record->audioTracks as $track) {
            $language = $this->getLanguageFromTrack($track);
            if ($language !== null && !in_array($language, $languages, true)) {
                $languages[] = $language;
            }
        }

        return $languages;
    }
}
