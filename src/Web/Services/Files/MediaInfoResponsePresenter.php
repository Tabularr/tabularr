<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;

/**
 * Builds the response data array for the mediainfo endpoints from a MediaInfoRecord.
 *
 * Shared between /ui/files/{mediaFileId}/mediainfo and the routes that probe a trashed or
 * staged copy, such as /ui/trash-copies/{id}/mediainfo.
 */
final class MediaInfoResponsePresenter
{
    public function __construct(
        private readonly LanguageUtils         $langUtils,
        private readonly MediaFormatClassifier $formatClassifier,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(MediaInfoRecord $record, bool $friendlyLabels = false): array
    {
        $audioTracks = [];
        $needsTranscode = false;

        foreach ($record->audioTracks as $idx => $track) {
            $format = (string) ($track->format ?? '');
            $isIncompatible = $this->formatClassifier->isIncompatibleAudioFormat($format);
            if ($isIncompatible) {
                $needsTranscode = true;
            }

            $lang = (string) ($track->languageNormalized ?? $track->language ?? '');
            $title = (string) ($track->title ?? '');
            $commercial = (string) ($track->formatCommercialIfAny ?? '');
            $channels = $track->channels;

            $langName = $lang !== '' ? ($this->langUtils->getNameFromIso2($lang) ?? strtoupper($lang)) : '';
            $displayFormat = $friendlyLabels
                ? (MediaInfoDisplayLabels::label(MediaInfoDisplayLabels::KIND_AUDIO, $format, $track->formatProfile) ?? $format)
                : $format;
            $displayFormat = $commercial !== '' ? $commercial : $displayFormat;
            $label = $commercial !== '' ? $commercial : $displayFormat;
            if ($langName !== '') {
                $label = $langName . ' — ' . $label;
            }
            if ($channels !== null) {
                $label .= ' (' . $channels . 'ch)';
            }
            if ($title !== '') {
                $label .= ' [' . $title . ']';
            }

            $audioTracks[] = [
                'index'           => (int) ($track->streamKindOrder ?? $idx),
                'format'          => $format,
                'label'           => trim($label),
                'title'           => $title,
                'language'        => $lang,
                'language_name'   => $langName,
                'display_format'  => $displayFormat,
                'channels'        => $channels,
                'is_default'      => (bool) ($track->default ?? ($idx === 0)),
                'needs_transcode' => $isIncompatible,
                // Fidelity figures, which the audio preview player prints as pills
                // reading "FLAC · 44.1 kHz · 24-bit · 1.1 Mbps". Null when the source
                // did not report them, and the client then omits the pill rather than
                // inventing a value.
                'sampling_rate'   => $track->samplingRate,
                'bit_depth'       => $track->bitDepth,
                'bit_rate'        => $track->bitRate,
                'bit_rate_mode'   => $track->bitRateMode,
            ];
        }

        $videoCodec = null;
        $videoMime = null;
        $videoTracks = $record->videoTracks;
        if (!empty($videoTracks)) {
            $videoCodec = $videoTracks[0]->format;
            // What the client asks the browser about before deciding whether the video
            // stream can be passed through untouched. See
            // MediaFormatClassifier::browserVideoMimeType(). Null when the codec has no
            // meaningful MSE type, which the client reads as "no opinion".
            $videoMime = $this->formatClassifier->browserVideoMimeType(
                $videoTracks[0]->format,
                $videoTracks[0]->formatProfile,
                $videoTracks[0]->bitDepth,
            );
        }

        $textTracks = [];
        foreach ($record->textTracks as $idx => $track) {
            $format = (string) ($track->format ?? '');
            $isBitmap = $format !== '' && !$this->formatClassifier->isTextSubtitleFormat($format);
            $lang = (string) ($track->languageNormalized ?? $track->language ?? '');
            $title = (string) ($track->title ?? '');
            $forced = (bool) ($track->forced ?? false);
            $langName = $lang !== '' ? ($this->langUtils->getNameFromIso2($lang) ?? strtoupper($lang)) : '';
            $displayFormat = $friendlyLabels
                ? (MediaInfoDisplayLabels::label(MediaInfoDisplayLabels::KIND_TEXT, $format) ?? $format)
                : $format;

            if ($lang !== '') {
                $label = $langName;
            } elseif ($title !== '') {
                $label = $title;
                $title = '';
            } else {
                $label = $displayFormat !== '' ? $displayFormat : ('Track ' . ($idx + 1));
            }
            if ($forced) {
                $label .= ' [Forced]';
            }

            $textTracks[] = [
                'index'          => (int) ($track->streamKindOrder ?? $idx),
                'format'         => $format,
                'label'          => $label,
                'title'          => $title,
                'language'       => $lang,
                'language_name'  => $langName,
                'display_format' => $displayFormat,
                'is_default'     => (bool) ($track->default ?? false),
                'forced'         => $forced,
                'is_bitmap'      => $isBitmap,
            ];
        }

        return [
            'needs_transcode'  => $needsTranscode,
            'audio_tracks'     => $audioTracks,
            'video_codec'      => $videoCodec,
            'video_mime'       => $videoMime,
            'duration_seconds' => $record->general !== null ? $record->general->duration : null,
            'text_tracks'      => $textTracks,
            'container'        => $this->buildContainer($record->general),
            'music'            => $this->buildMusic($record->music),
        ];
    }

    /**
     * Container-level facts the audio preview shows next to the file name.
     * Null when the record carries no general track at all.
     *
     * @return array<string, mixed>|null
     */
    private function buildContainer(?MediaInfoGeneral $general): ?array
    {
        if ($general === null) {
            return null;
        }

        return [
            'format'           => $general->format,
            'file_size'        => $general->fileSize,
            'overall_bit_rate' => $general->overallBitRate,
            'title'            => $general->title,
        ];
    }

    /**
     * The tag block a music file carries, flattened to the fields a player header can
     * show. Null for anything untagged, which is every video file and most loose audio,
     * so the client branches on presence instead of testing six fields for emptiness.
     *
     * `year` prefers the explicit original year and falls back to the leading four
     * digits of a recorded date, because mediainfo reports the latter in several shapes:
     * "1994", "1994-05-31", "UTC 1994-05-31 00:00:00".
     *
     * @return array<string, mixed>|null
     */
    private function buildMusic(?MediaInfoMusic $music): ?array
    {
        if ($music === null) {
            return null;
        }

        $fields = [
            'title'        => $this->cleanTag($music->trackTitle),
            'artist'       => $this->cleanTag($music->performer),
            'album_artist' => $this->cleanTag($music->albumPerformer),
            'album'        => $this->cleanTag($music->album),
            'genre'        => $this->cleanTag($music->genre),
            'year'         => $this->resolveYear($music),
            'track_number' => $music->trackPosition,
            'track_total'  => $music->trackPositionTotal,
            'disc_number'  => $music->partPosition,
            'disc_total'   => $music->partPositionTotal,
        ];

        // A row can exist with every interesting tag empty, because mediainfo writes
        // one for a stray cover image. Presenting that as tagged would print an empty
        // header, so it collapses back to null.
        foreach ($fields as $value) {
            if ($value !== null) {
                return $fields;
            }
        }

        return null;
    }

    /** Trims a tag and folds the empty string onto null. */
    private function cleanTag(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function resolveYear(MediaInfoMusic $music): ?int
    {
        if ($music->originalYear !== null && $music->originalYear > 0) {
            return $music->originalYear;
        }

        foreach ([$music->recordedDate, $music->originalReleasedDate] as $date) {
            if ($date !== null && preg_match('/(\d{4})/', $date, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }
}
