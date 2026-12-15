<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Conversion\MkvConversion;
use App\MediaProcessing\Conversion\MkvConverted;
use App\MediaProcessing\Conversion\MkvTrackChanges;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\User\Convert\ConvertToMkv;

/**
 * Converts a video to MKV and edits its tracks in the same mkvmerge run, through the conversion
 * Convert to MKV runs, for a video whose container cannot hold the edit. The one new file holds
 * both, so a video is never converted with its edit missing, and a failure leaves the original.
 */
class TrackEditConverter
{
    public function __construct(
        private readonly TrackEditApplier $applier,
        private readonly MkvConversion $conversion,
        private readonly MkvSourceTracks $sourceTracks,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether the file is a video with an edit only an MKV can hold. The caller asks this only
     * while its run may convert, because the answer gives no permission.
     */
    public function isNeeded(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record): bool
    {
        $path = $item->getRealPath();

        return SidecarFiles::isVideo(basename($path)) && $this->applier->needsMkv($item->getExtension(), $entry, $record);
    }

    /**
     * Checks the plan against the file and writes the new MKV. The caller has claimed the file.
     *
     * @return Result<MkvConverted>
     */
    public function convert(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record): Result
    {
        $safety = $this->applier->validateSourceInventory($item, $entry, $record)->log($this->resultHandler, __METHOD__);
        if ($safety->isFailure()) {
            return Result::invalidMetadataFailure($safety->getMessage())->withCause($safety);
        }
        $original = $this->conversion->readOriginal($item)->log($this->resultHandler, __METHOD__);
        if ($original->isFailure()) {
            return Result::dependencyFailure('Could not read the original duration')->withCause($original);
        }
        $ids = $this->sourceTracks->trackIds($item->getRealPath(), self::wanted($record))->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return Result::invalidMetadataFailure($ids->getMessage())->withCause($ids);
        }
        $arguments = $this->applier->buildMkvMergeArgs($entry, $record, $ids->getValue());
        $removed = array_count_values(array_map(static fn(array $track): string => $track['type']->value, $this->applier->droppedTracks($entry, $record)));

        return $this->conversion->convert(
            $item,
            $original->getValue(),
            ConvertToMkv::DEFAULT_DURATION_TOLERANCE_RATIO,
            ConvertToMkv::DEFAULT_DURATION_TOLERANCE_MIN_SECONDS,
            changes: new MkvTrackChanges(
                $arguments['preInput'],
                $arguments['order'],
                $removed[StreamKind::Audio->value] ?? 0,
                $removed[StreamKind::Text->value] ?? 0,
            ),
        );
    }

    /** Deletes what a conversion that failed wrote. */
    public function cleanup(): void
    {
        $this->conversion->cleanup();
    }

    /**
     * The tracks MediaInfo read, by the stream order a plan names them with.
     *
     * @return list<array{key: int, kind: string, number: ?int}>
     */
    private static function wanted(MediaInfoRecord $record): array
    {
        $wanted = [];
        foreach (['video' => $record->videoTracks, 'audio' => $record->audioTracks, 'subtitle' => $record->textTracks] as $kind => $tracks) {
            foreach ($tracks as $track) {
                $wanted[] = ['key' => $track->streamOrder ?? $track->trackId ?? 0, 'kind' => $kind, 'number' => $track->trackId];
            }
        }

        return $wanted;
    }
}
