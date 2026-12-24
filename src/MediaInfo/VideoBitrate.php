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
 * and stream size from them. A track of a Matroska file whose muxing application is not mkvmerge that
 * holds a stream size, which only the tags give there, has tags that another program wrote, and the
 * tags are the file's own only when that program is mkvpropedit, which refreshes them from the file's
 * own streams in place and keeps the muxing application, as Rebuild Track Size Metadata runs it, or
 * the program that wrote the file, as MakeMKV writes its own. Otherwise the file kept the tags of
 * another file, so every track bitrate of it is unknown, except a constant bitrate MediaInfo reads
 * from the stream's own headers, as for AC-3, and the file's overall bitrate stands in. MediaInfo
 * 26.10 and earlier name no program that wrote the tags, so the read stores the name ffprobe gives
 * beside each video track, and a file whose name was not read yet is taken as having kept another
 * file's tags. MediaInfo 26.12 and later leave the tags a file written by libavformat kept out of the
 * tracks' bitrates and stream sizes, so such a file holds no stream size and needs no name, and its
 * overall bitrate stands in the same way. Every other file, and every file an older MediaInfo reads,
 * still needs the name.
 */
#[ScriptTaskApi('The bitrate Tabularr reads for a video track, which the Bitrate column shows.')]
final class VideoBitrate
{
    /** How far a track's own figure may lie from the file's, as a share of the file's, before it is taken as unknown. */
    public const float FARTHEST_SHARE = 0.10;

    /** The muxing application, as MediaInfo names it, that writes the statistics tags of its own streams. */
    private const string WRITES_OWN_STATISTICS = 'mkvmerge';

    /** The program that refreshes a Matroska file's statistics tags from its own streams in place. */
    private const string REFRESHES_STATISTICS = 'mkvpropedit';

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
     * Whether the file kept the statistics tags of another file: a file whose tags {@see
     * hasStatisticsTagsOfAnotherProgram()} and whose writer is not known to be mkvpropedit or the
     * program that wrote the file.
     */
    public static function keepsCopiedStatistics(MediaInfoRecord $record): bool
    {
        if (!self::hasStatisticsTagsOfAnotherProgram($record)) {
            return false;
        }
        $writer = self::programOf(self::statisticsWriterOf($record) ?? '');

        return $writer === '' || ($writer !== self::REFRESHES_STATISTICS && $writer !== self::programOf($record->general->encodedApplication ?? ''));
    }

    /**
     * Whether the file's statistics tags are known to be another file's: a file whose tags {@see
     * hasStatisticsTagsOfAnotherProgram()} and whose stored writer names a program other than
     * mkvpropedit and the program that wrote the file. Its track sizes are then that file's, so
     * Rebuild Track Size Metadata takes them as wrong whatever they add up to. A file whose writer
     * was not read, or whose tags name none, is not, because nothing says another program wrote them.
     */
    public static function hasStatisticsOfAnotherFile(MediaInfoRecord $record): bool
    {
        return self::programOf(self::statisticsWriterOf($record) ?? '') !== '' && self::keepsCopiedStatistics($record);
    }

    /**
     * Whether a video track of a Matroska file another program than mkvmerge wrote has a bitrate from
     * its statistics tags that lies far from the file's, the figure's source
     * {@see VideoBitrateSource::FileFarFromTrack}. FFmpeg keeps the tags mkvpropedit wrote into a
     * file it encodes, the writer included, so the stored writer cannot tell them out, and their
     * sizes can add up to the file with MediaInfo's general remainder. Rebuild Track Size Metadata
     * then takes the file as one with wrong track sizes. A file mkvmerge wrote holds tags of its own
     * streams, whatever its bitrate lies from, as a file whose fonts are attached does.
     */
    public static function hasFarStatisticsOfAnotherProgram(MediaInfoRecord $record): bool
    {
        return self::hasStatisticsTagsOfAnotherProgram($record)
            && array_any($record->videoTracks, static fn(MediaInfoVideo $video): bool => self::of($video, $record)->source === VideoBitrateSource::FileFarFromTrack);
    }

    /**
     * The SQL of {@see programOf()} over the text `$column` holds: its first word in lowercase, or
     * '' for a column that is NULL or holds only white space, so a query and this class name the
     * same program.
     */
    public static function programSql(string $column): string
    {
        $spaced = "replace(replace(replace(replace(replace(COALESCE({$column}, ''), char(9), ' '), char(10), ' '), char(11), ' '), char(12), ' '), char(13), ' ')";
        $trimmed = "trim({$spaced})";

        return "lower(substr({$trimmed}, 1, instr({$trimmed} || ' ', ' ') - 1))";
    }

    /**
     * Whether the file `$fileId` names waits for the bitrate of its video tracks, because Tabularr is
     * working it out again or has not read the program that wrote its statistics tags, as SQL a query
     * keeps such a file by, so a task works it out or names it as waiting rather than leaves it out.
     */
    public static function waitsSql(string $fileId): string
    {
        return MediaInfoDerivation::waitsSql('mediainfo_video_tracks', 'bit_rate_figure', $fileId, read: true) ?? '0';
    }

    /**
     * Whether the read of the file needs the name of the program that wrote its statistics tags, which
     * ffprobe gives: a file whose tags another program wrote and whose writer was not read.
     */
    public static function needsStatisticsWriter(MediaInfoRecord $record): bool
    {
        return self::statisticsWriterOf($record) === null && self::hasStatisticsTagsOfAnotherProgram($record);
    }

    /** The program that wrote the file's statistics tags, as its video tracks hold it, '' when none is named, or null when it was not read. */
    public static function statisticsWriterOf(MediaInfoRecord $record): ?string
    {
        foreach ($record->videoTracks as $video) {
            if ($video->statisticsWriter !== null) {
                return $video->statisticsWriter;
            }
        }

        return null;
    }

    /**
     * Whether a program other than the one that wrote the file wrote its statistics tags: a Matroska
     * file whose muxing application is not mkvmerge and one of whose video or audio tracks holds a
     * stream size.
     */
    private static function hasStatisticsTagsOfAnotherProgram(MediaInfoRecord $record): bool
    {
        $general = $record->general;
        if ($general === null || strtolower(trim($general->format ?? '')) !== self::MATROSKA) {
            return false;
        }
        if (self::programOf($general->encodedApplication ?? '') === self::WRITES_OWN_STATISTICS) {
            return false;
        }

        return array_any([...$record->videoTracks, ...$record->audioTracks], static fn(MediaInfoVideo|MediaInfoAudio $track): bool => ($track->streamSize ?? 0) > 0);
    }

    /**
     * The program a writing application names, its first word in lowercase, as "mkvpropedit" of
     * "mkvpropedit v82.0 (...) 64-bit", which {@see programSql()} gives in a query.
     */
    private static function programOf(string $application): string
    {
        $words = preg_split('/\s+/', strtolower($application), 2, PREG_SPLIT_NO_EMPTY);

        return $words === false || $words === [] ? '' : $words[0];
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
