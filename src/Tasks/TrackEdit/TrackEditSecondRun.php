<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;

/**
 * What a run of a compiled plan leaves in a file, so a launch can compile the plan again on that
 * file and see whether a second run would change it once more.
 *
 * A preset settles after one run when its second run finds nothing to change. One whose rules undo
 * each other, such as Default Track set to None beside a rule that marks a track without the Default
 * mark as the default, one whose title change matches its own result, and one that removes the
 * second subtitle track, which takes another track at each run, do not, so
 * {@see TrackEditLaunchPlanner} compiles each file of a schedule or a trigger twice, remembers the
 * tracks such a preset left, and a later run skips a file whose tracks are those.
 *
 * {@see fileAfter()} predicts the file from the plan alone. The prediction reads the file's tracks
 * as MediaInfo reports them, because the next run reads them from MediaInfo too, so it keeps every
 * value the plan does not write and takes the plan's value for each one it does.
 *
 * {@see stateKeyAsRead()} is the key of that prediction as the next run reads it, which differs for
 * a flag MediaInfo cannot report: the SDH, Audio Description, Commentary, and Original flags of a
 * Matroska file read before MediaInfo 26.05, and the Enabled flag of every file. A run writes such
 * a flag, but the next read finds it as unknown, or for Enabled as on, as
 * {@see TrackSnapshotService} reads it, so the key keeps the value the source file was read with.
 */
final class TrackEditSecondRun
{
    /** The format MediaInfo gives an SRT track of an MKV. */
    private const string SRT_IN_MKV = 'UTF-8';

    /**
     * The file as a run of the preview's plan writes it: the kept tracks in their new order, with
     * the language, the title, and the flags the plan gives them. A skipped preview leaves the file
     * as it is.
     */
    public static function fileAfter(TrackFileSnapshot $file, TrackCompilationPreview $preview): TrackFileSnapshot
    {
        return self::predicted($file, $preview, false);
    }

    /**
     * The key of the file a run of the preview's plan leaves, as the next run reads it from
     * MediaInfo: each flag that MediaInfo cannot report keeps the value the source file was read
     * with, whatever the plan writes to it. A conversion to MKV turns an MP4's text subtitles into
     * SRT, which MediaInfo names UTF-8, so the key holds that format.
     */
    public static function stateKeyAsRead(TrackFileSnapshot $file, TrackCompilationPreview $preview, bool $converts = false): string
    {
        return self::stateKey(self::predicted($file, $preview, true, $converts));
    }

    /**
     * The file a run of the plan writes, with each flag MediaInfo cannot report as the source file
     * was read when `$asRead` holds, and with the plan's value of every flag when it does not.
     */
    private static function predicted(TrackFileSnapshot $file, TrackCompilationPreview $preview, bool $asRead, bool $converts = false): TrackFileSnapshot
    {
        if ($preview->skipped) {
            return $file;
        }
        $streams = [];
        $places = [];
        foreach ($preview->keptTracks() as $order => $track) {
            $source = $track->source;
            $kind = $source->streamKind->value;
            $place = $places[$kind] ?? 0;
            $places[$kind] = $place + 1;
            $flags = [];
            foreach ($source->flags as $flag => $read) {
                $flags[$flag] = $asRead && self::unreported($flag, $read) ? $read : TrackFlagState::fromNullable($track->projectedFlag($flag));
            }
            $languageChanged = $track->language !== $source->language;
            $streams[] = new TrackSnapshot(
                uid: $source->uid,
                streamKind: $source->streamKind,
                streamOrder: $order,
                streamKindOrder: $place,
                language: $track->language,
                rawLanguage: $languageChanged ? $track->language : $source->rawLanguage,
                title: self::writtenTitle($track),
                format: $converts && SubtitleFormat::fromMediaInfo($source->format, $source->codecId) === SubtitleFormat::TimedText ? self::SRT_IN_MKV : $source->format,
                channels: $source->channels,
                channelLayout: $source->channelLayout,
                serviceKind: $source->serviceKind,
                flags: $flags,
                formatCommercial: $source->formatCommercial,
                bitRate: $source->bitRate,
                samplingRate: $source->samplingRate,
                bitDepth: $source->bitDepth,
                height: $source->height,
                hdrFormat: $source->hdrFormat,
                formatProfile: $source->formatProfile,
                cueCount: $source->cueCount,
                duration: $source->duration,
                codecId: $source->codecId,
                width: $source->width,
                frameRate: $source->frameRate,
            );
        }

        return TrackFileSnapshotFactory::create($file->mediaFileId, $file->path, $file->container, $file->originalLanguage, $streams, []);
    }

    /**
     * Whether a run of the preview's plan changes the file: it removes a track, moves one, or gives
     * one another title, language, or flag. A title that differs only in the spaces at its ends is
     * no change, because the plan then leaves the title as it is.
     */
    public static function changesFile(TrackCompilationPreview $preview): bool
    {
        if ($preview->skipped) {
            return false;
        }
        $orders = [];
        foreach ($preview->tracks as $track) {
            if ($track->removed) {
                return true;
            }
            $source = $track->source;
            $orders[$source->streamKind->value][] = $source->streamOrder;
            if (self::writtenTitle($track) !== $source->title || $track->language !== $source->language) {
                return true;
            }
            foreach ($track->flags as $flag => $edit) {
                if ($edit !== TrackFlagEdit::Leave && $edit->value() !== $source->flag($flag)->value()) {
                    return true;
                }
            }
        }
        $kept = array_map(static fn(TrackCompiledStream $track): int => $track->source->streamOrder, $preview->keptTracks());
        $sorted = $kept;
        sort($sorted);

        return $kept !== $sorted;
    }

    /**
     * A key of the file's tracks as a run reads them: each track's type, language, title, flags,
     * format, and channels in their order, and the original language of the title. These are the
     * values a plan writes or keeps, and nothing a remux or an edit in place can change by itself,
     * such as a track's UID or bit rate, so the key of the file a run predicts is the key of the
     * file MediaInfo reads after the run.
     */
    public static function stateKey(TrackFileSnapshot $file): string
    {
        $tracks = [];
        foreach ($file->tracks as $track) {
            $flags = [];
            foreach ($track->flags as $name => $state) {
                $flags[$name] = $state->value;
            }
            ksort($flags);
            $tracks[] = [$track->streamKind->value, $track->language, $track->title, $flags, $track->format, $track->channels];
        }

        return hash('sha256', Json::encodeValue([$file->originalLanguage, $tracks], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?? '');
    }

    /**
     * Whether MediaInfo cannot report the flag of a track it read as `$read`: the Enabled flag,
     * which it reports for no track, and any other flag it read as unknown.
     */
    private static function unreported(string $flag, TrackFlagState $read): bool
    {
        return $flag === 'enabled' || $read === TrackFlagState::Unknown;
    }

    /** The title the plan writes, which stays the source's own when the two differ only in the spaces at their ends. */
    private static function writtenTitle(TrackCompiledStream $track): string
    {
        return trim($track->title) === trim($track->source->title) ? $track->source->title : $track->title;
    }
}
