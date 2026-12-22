<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;
use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackSnapshotService;

/**
 * Builds the Edit Tracks plan entries that carry Name and language and Move to Trash to a
 * video's embedded tracks.
 *
 * An Edit Tracks entry lists every stream the file keeps, in output order, and drops a
 * stream it leaves out. An entry therefore lists every stream of the stored MediaInfo record
 * in its own order and leaves each one as it is, except the planned tracks: {@see entry()}
 * changes their language, title and flags, and {@see removal()}
 * leaves them out. An entry carries the streams it was made from, and Edit Tracks compares
 * them with the file before it writes, so a stream the file gained since refuses the edit.
 */
final readonly class SubtitleTrackEditPlanner
{
    private const array FLAGS = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];

    public function __construct(
        private MediaInfoRepository  $mediaInfo,
        private TrackSnapshotService $snapshots,
        private LanguageUtils        $languages,
        private ResultHandler        $resultHandler,
    ) {}

    /**
     * The plan entry for one video, or a failure when its streams cannot be read or a planned
     * track is not among them.
     *
     * @param array<int, SubtitleNameOutcome> $outcomes the planned tracks, keyed by stream order
     * @return Result<array<string, mixed>>
     */
    public function entry(int $videoId, string $path, array $outcomes): Result
    {
        $snapshot = $this->snapshot($videoId, $path);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }

        $tracks = [];
        $planned = 0;
        foreach ($snapshot->getValue()->tracks as $track) {
            $outcome = $outcomes[$track->streamOrder] ?? null;
            $planned += $outcome === null ? 0 : 1;
            $tracks[] = [
                'source_stream_order' => $track->streamOrder,
                'uid' => $track->uid,
                'stream_kind' => $track->streamKind->value,
                'language_edit' => $outcome === null ? null : $this->languageEdit($outcome),
                'title_edit' => $outcome === null ? ['operation' => 'leave'] : self::titleEdit($outcome),
                'flags' => $outcome === null ? self::leaveAll() : self::flagEdits($outcome),
            ];
        }
        if ($planned !== count($outcomes)) {
            return Result::invalidMetadataFailure('A planned track is not in the stored MediaInfo of this video.')->withCategory(LogChannel::SUBTITLE_APPLY);
        }

        return self::built($videoId, $path, $tracks, $snapshot->getValue());
    }

    /**
     * The plan entry that removes the tracks at `$streamOrders` from one video and keeps every
     * other stream as it is, or a failure when its streams cannot be read or a track to
     * remove is not among them.
     *
     * @param list<int> $streamOrders
     * @return Result<array<string, mixed>>
     */
    public function removal(int $videoId, string $path, array $streamOrders): Result
    {
        $snapshot = $this->snapshot($videoId, $path);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }

        $removed = array_fill_keys($streamOrders, true);
        $tracks = [];
        $found = 0;
        foreach ($snapshot->getValue()->tracks as $track) {
            if (isset($removed[$track->streamOrder])) {
                $found++;
                continue;
            }
            $tracks[] = [
                'source_stream_order' => $track->streamOrder,
                'uid' => $track->uid,
                'stream_kind' => $track->streamKind->value,
                'language_edit' => null,
                'title_edit' => ['operation' => 'leave'],
                'flags' => self::leaveAll(),
            ];
        }
        if ($found !== count($removed)) {
            return Result::invalidMetadataFailure('A track to remove is not in the stored MediaInfo of this video.')->withCategory(LogChannel::SUBTITLE_APPLY);
        }
        if ($tracks === []) {
            return Result::invalidMetadataFailure('Removing these tracks would leave the video with no stream.')->withCategory(LogChannel::SUBTITLE_APPLY);
        }

        return self::built($videoId, $path, $tracks, $snapshot->getValue());
    }

    /** @return Result<TrackFileSnapshot> */
    private function snapshot(int $videoId, string $path): Result
    {
        $record = $this->mediaInfo->findRecordByMediaFileId($videoId)->log($this->resultHandler, __METHOD__);
        if ($record->isFailure() || !$record->getValue() instanceof MediaInfoRecord) {
            return Result::invalidMetadataFailure('The stored MediaInfo of this video is unavailable.')->withCategory(LogChannel::SUBTITLE_APPLY);
        }

        return $this->snapshots->fromMediaInfo($record->getValue(), $videoId, $path, strtolower(TempDirectoryNames::extensionOf($path)))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param list<array<string, mixed>> $tracks
     * @return Result<array<string, mixed>>
     */
    private static function built(int $videoId, string $path, array $tracks, TrackFileSnapshot $snapshot): Result
    {
        return Result::successWithArray(
            [
                'media_file_id' => $videoId,
                'path' => $path,
                'container' => strtolower(TempDirectoryNames::extensionOf($path)),
                'tracks' => $tracks,
                'source' => array_map(static fn(TrackSourceRef $track): array => $track->toArray(), $snapshot->sourceRefs()),
            ],
            'Track edit entry built.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /**
     * The language the track takes as a three-letter code, which an MP4 needs, or null when
     * it keeps its language.
     */
    private function languageEdit(SubtitleNameOutcome $outcome): ?string
    {
        $now = $outcome->now->languageCode;
        $after = $outcome->after->languageCode;
        if ($after === '' || $after === $now) {
            return null;
        }

        return $this->languages->iso639Code($after) ?? $after;
    }

    /**
     * The title edit of one planned track: the title the change sets, or leave.
     *
     * @return array{operation: string, value?: string}
     */
    private static function titleEdit(SubtitleNameOutcome $outcome): array
    {
        return $outcome->change->title === null || $outcome->after->title === $outcome->now->title
            ? ['operation' => 'leave']
            : ['operation' => 'set', 'value' => $outcome->after->title];
    }

    /**
     * The flag edits of one planned track. A chosen role writes the forced and default
     * flags, and a chosen flag writes that flag, whatever MediaInfo reported, because
     * MediaInfo before 26.05 does not report the Matroska SDH flag, so a flag it missed is
     * still set or cleared. A flag left on Keep is left.
     *
     * @return array<string, string>
     */
    private static function flagEdits(SubtitleNameOutcome $outcome): array
    {
        $flags = self::leaveAll();
        $change = $outcome->change;
        $after = $outcome->after;
        $role = $change->role !== SubtitleRoleChoice::Keep;
        foreach ([
            'default' => [$role, $after->default],
            'forced' => [$role, $after->forced],
            'hearing_impaired' => [$change->sdh !== SubtitleFlagChoice::Keep, $after->hearingImpairedFlag],
            'visual_impaired' => [$change->ad !== SubtitleFlagChoice::Keep, $after->visualImpaired],
            'commentary' => [$change->commentary !== SubtitleFlagChoice::Keep, $after->commentary],
            'original' => [$change->original !== SubtitleFlagChoice::Keep, $after->original],
        ] as $flag => [$write, $wanted]) {
            if ($write) {
                $flags[$flag] = ($wanted ? TrackFlagEdit::On : TrackFlagEdit::Off)->value;
            }
        }

        return $flags;
    }

    /** @return array<string, string> */
    private static function leaveAll(): array
    {
        return array_fill_keys(self::FLAGS, TrackFlagEdit::Leave->value);
    }
}
