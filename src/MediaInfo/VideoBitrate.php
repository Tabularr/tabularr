<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\ScriptTaskApi;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * The bitrate of a video track as Tabularr reads it, which the track's row stores beside
 * MediaInfo's own figure, the Media Table's Bitrate column shows, sorts, and filters by, and Find
 * Low Bitrate for Resolution compares, so the column and the task never differ.
 *
 * It is the track's own figure, its stream size over its length, or the file's overall bitrate less
 * its audio tracks' bitrates, in that order. An audio track with no bitrate counts as video there,
 * which leaves the figure high rather than low.
 *
 * A track's own figure more than {@see FARTHEST_SHARE} away from the file's is not the stream's, so
 * the file's takes its place where the file has one picture stream, which the file's figure would
 * otherwise count twice. On lab guest 1425, with MediaInfo 24.01 and 25.04, every figure that was the
 * stream's own, from mkvmerge's statistics tags or an MP4, lay within 1% of the file's, and every
 * one that was not, the encoder's target on a short clip or a source's statistics tags an ffmpeg
 * encode kept, lay 11% or more away.
 *
 * A Matroska file that FFmpeg, HandBrake, Tdarr, or Unmanic writes from a file mkvmerge wrote keeps
 * the source's statistics tags on every stream, and MediaInfo gives each track the source's bitrate
 * and stream size from them. mkvmerge writes the tags of its own streams, and MediaInfo reads no
 * other program's, so in a Matroska file whose muxing application is not mkvmerge a track that holds
 * a stream size, which only the tags give there, kept the tags of another file. Every track bitrate
 * of such a file is then unknown, except a constant bitrate MediaInfo reads from the stream's own
 * headers, as for AC-3, and the file's overall bitrate stands in. MediaInfo gives no field that
 * names the program that wrote the tags, so the muxing application stands in for it, measured on lab
 * guest 1433 (private verify/task-and-scan-leftovers-2026-12-17, item 5).
 */
#[ScriptTaskApi('The bitrate Tabularr reads for a video track, which the Bitrate column shows.')]
final class VideoBitrate
{
    /** How far a track's own figure may lie from the file's, as a share of the file's, before it is taken as unknown. */
    public const float FARTHEST_SHARE = 0.10;

    /** The muxing application, as MediaInfo names it, that writes the statistics tags of its own streams. */
    private const string WRITES_OWN_STATISTICS = 'mkvmerge';

    /** MediaInfo's Format of a Matroska file. */
    private const string MATROSKA = 'matroska';

    /** MediaInfo's BitRate_Mode of a bitrate it reads from the stream's headers. */
    private const string CONSTANT = 'cbr';

    public static function of(MediaInfoVideo $video, MediaInfoRecord $record): VideoBitrateFigure
    {
        $copied = self::keepsCopiedStatistics($record);
        $overall = $record->general->overallBitRate ?? 0;
        $audio = 0;
        foreach ($record->audioTracks as $track) {
            $audio += self::ownAudioBitrate($track, $copied) ?? 0;
        }
        $fromFile = $overall > $audio ? (float) ($overall - $audio) : null;

        if ($copied) {
            return $fromFile === null
                ? new VideoBitrateFigure(null)
                : new VideoBitrateFigure($fromFile, VideoBitrateSource::FileWithCopiedStatistics, ($video->bitRate ?? 0) > 0 ? $video->bitRate : null);
        }
        if (($video->bitRate ?? 0) > 0) {
            if ($fromFile !== null && count(MainVideoStream::pictureStreams($record)) === 1 && abs($video->bitRate - $fromFile) > self::FARTHEST_SHARE * $fromFile) {
                return new VideoBitrateFigure($fromFile, VideoBitrateSource::FileFarFromTrack, $video->bitRate);
            }

            return new VideoBitrateFigure((float) $video->bitRate);
        }
        if (($video->streamSize ?? 0) > 0 && ($video->duration ?? 0.0) > 0.0) {
            return new VideoBitrateFigure($video->streamSize * 8 / $video->duration, VideoBitrateSource::StreamSize);
        }

        return $fromFile !== null ? new VideoBitrateFigure($fromFile, VideoBitrateSource::File) : new VideoBitrateFigure(null);
    }

    /**
     * Whether the file kept the statistics tags of another file: a Matroska file whose muxing
     * application is not mkvmerge and one of whose video or audio tracks holds a stream size.
     */
    public static function keepsCopiedStatistics(MediaInfoRecord $record): bool
    {
        $general = $record->general;
        if ($general === null || strtolower(trim($general->format ?? '')) !== self::MATROSKA) {
            return false;
        }
        if (str_starts_with(strtolower(trim($general->encodedApplication ?? '')), self::WRITES_OWN_STATISTICS)) {
            return false;
        }

        return array_any([...$record->videoTracks, ...$record->audioTracks], static fn(MediaInfoVideo|MediaInfoAudio $track): bool => ($track->streamSize ?? 0) > 0);
    }

    /** An audio track's own bitrate, or null when the file kept another file's statistics tags and the figure is theirs. */
    private static function ownAudioBitrate(MediaInfoAudio $track, bool $copied): ?int
    {
        $bitRate = max(0, $track->bitRate ?? 0);
        if ($bitRate === 0 || ($copied && strtolower(trim($track->bitRateMode ?? '')) !== self::CONSTANT)) {
            return null;
        }

        return $bitRate;
    }
}
