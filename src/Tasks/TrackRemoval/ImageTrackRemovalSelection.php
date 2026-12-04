<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\StillImageFormat;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/** Uses stored hints before reading current stream IDs and attachment MIME types. */
class ImageTrackRemovalSelection
{
    public function __construct(
        private readonly MkvMergeProvider $mkvmerge,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Stored hints admit files that may contain image streams or attachments. */
    public static function hasCandidates(MediaInfoRecord $record, bool $attachments): bool
    {
        if (array_any($record->videoTracks, static fn(MediaInfoVideo $track): bool => StillImageFormat::isImage($track->format ?? ''))) {
            return true;
        }
        $general = $record->general;
        return ($general->imageCount ?? 0) > 0
            || strcasecmp(Cast::toString($general->misc['Cover'] ?? ''), 'Yes') === 0
            || ($attachments && Cast::toString($general->extra['Attachments'] ?? '') !== '');
    }

    /** @return Result<ImageTrackRemovalPlan> */
    public function select(TaskRunFile $file, MediaInfoRecord $record, bool $attachments): Result
    {
        if (strtolower($file->getExtension()) === 'mkv') {
            $read = $this->mkvmerge->readFresh($file->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $metadata = $read->getValue();
            if (!is_array($metadata['tracks'] ?? null) || ($attachments && !is_array($metadata['attachments'] ?? null))) {
                return Result::invalidMetadataFailure('Could not identify the image tracks and attachments');
            }
            return $this->build($metadata['tracks'], $attachments ? $metadata['attachments'] : [], true, $record);
        }
        $read = $this->ffprobe->streamData($file->getRealPath(), true)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        return $this->build($read->getValue(), [], false, $record);
    }

    /**
     * @param array<array-key, mixed> $tracks
     * @param array<array-key, mixed> $attachments
     * @return Result<ImageTrackRemovalPlan>
     */
    private function build(array $tracks, array $attachments, bool $mkv, MediaInfoRecord $record): Result
    {
        $orders = [];
        $attachmentIds = [];
        $items = [];
        $hasRealVideo = false;
        $storedFormats = [];
        foreach ($record->videoTracks as $stored) {
            if ($stored->uniqueId !== null) {
                $storedFormats[$stored->uniqueId] = $stored->format ?? '';
            }
        }
        foreach ($tracks as $track) {
            if (!is_array($track) || ($track[$mkv ? 'type' : 'codec_type'] ?? null) !== 'video') {
                continue;
            }
            $format = Cast::toString($track[$mkv ? 'codec' : 'codec_name'] ?? '');
            $properties = is_array($track[$mkv ? 'properties' : 'tags'] ?? null) ? $track[$mkv ? 'properties' : 'tags'] : [];
            $storedFormat = $mkv ? ($storedFormats[Cast::toString($properties['uid'] ?? '')] ?? '') : '';
            if (StillImageFormat::isImage($storedFormat)) {
                $format = $storedFormat;
            }
            $disposition = is_array($track['disposition'] ?? null) ? $track['disposition'] : [];
            $cover = !$mkv && Cast::toInt($disposition['attached_pic'] ?? 0) === 1;
            if (!StillImageFormat::isImage($format) && !$cover) {
                $hasRealVideo = true;
                continue;
            }
            $id = Cast::toIntOrNull($track[$mkv ? 'id' : 'index'] ?? null);
            if ($id === null || $id < 0) {
                return Result::invalidMetadataFailure('An image track has no valid stream ID');
            }
            $orders[] = $id;
            $title = Cast::toString($properties[$mkv ? 'track_name' : 'title'] ?? '');
            $items[] = ['text' => 'Track ' . $id . ' · ' . $format, 'title' => $title !== '' ? $title : 'Still image'];
        }
        foreach ($attachments as $attachment) {
            if (!is_array($attachment) || !str_starts_with(strtolower(Cast::toString($attachment['content_type'] ?? '')), 'image/')) {
                continue;
            }
            $id = Cast::toIntOrNull($attachment['id'] ?? null);
            if ($id === null || $id < 1) {
                return Result::invalidMetadataFailure('An image attachment has no valid attachment ID');
            }
            $attachmentIds[] = $id;
            $items[] = ['text' => Cast::toString($attachment['file_name'] ?? 'Attachment ' . $id), 'title' => 'Attachment ' . $id . ' · ' . Cast::toString($attachment['content_type'] ?? '')];
        }
        return Result::successWithObject(new ImageTrackRemovalPlan($orders, $attachmentIds, $items, $hasRealVideo));
    }
}
