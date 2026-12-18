<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

use App\Core\ScriptTaskApi;
use App\Core\Utils\Json;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\MediaInfoParseSpeed;

/**
 * Immutable aggregate of all MediaInfo tracks for a single media file.
 *
 * Built through MediaInfoRecordBuilder and never mutated after construction.
 */
#[ScriptTaskApi('What MediaInfoService answers.')]
final readonly class MediaInfoRecord
{
    /**
     * @param array<int, MediaInfoVideo> $videoTracks
     * @param array<int, MediaInfoAudio> $audioTracks
     * @param array<int, MediaInfoText> $textTracks
     */
    public function __construct(
        public ?MediaInfoGeneral $general = null,
        public array             $videoTracks = [],
        public array             $audioTracks = [],
        public array             $textTracks = [],
        public ?MediaInfoMusic   $music = null,
    ) {}

    /**
     * Whether this record describes nothing, meaning a probe that answered and read no
     * content.
     *
     * The in-memory twin of
     * {@see \App\MediaInfo\Database\MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW}, applied to
     * a record that has not been persisted yet. That timing lets the ffprobe fallback fire
     * before a useless row is written, rather than a SQL predicate discovering it a scan
     * later.
     *
     * The track lists answer here what the SQL's four `NOT EXISTS` sub-queries answer there,
     * and {@see MediaInfoGeneral::describesNoContent()} answers the counter half. A null
     * general is emptier still, because nothing can be stored from it and
     * {@see \App\MediaInfo\Database\MediaInfoRepository::replaceRecord()} refuses it.
     */
    public function describesNoContent(): bool
    {
        return ($this->general === null || $this->general->describesNoContent())
            && $this->videoTracks === []
            && $this->audioTracks === []
            && $this->textTracks === []
            && $this->music === null;
    }

    /**
     * A copy whose General track carries the marker for a file no prober could read, or, with
     * `$timedOut`, for one whose reads met their time limit.
     *
     * Returns the record unchanged when there is no General track to mark, because such a
     * record cannot be persisted and there is nothing for a marker to ride on. See
     * {@see MediaInfoGeneral::UNREADABLE_MISC_KEY}.
     */
    public function withUnreadableMarker(bool $timedOut = false): self
    {
        if ($this->general === null) {
            return $this;
        }

        return new self(
            general    : $this->general->withUnreadableMarker($timedOut),
            videoTracks: $this->videoTracks,
            audioTracks: $this->audioTracks,
            textTracks : $this->textTracks,
            music      : $this->music,
        );
    }

    /** A copy whose General track records the level mediainfo read the file at. */
    public function withParseSpeed(?MediaInfoParseSpeed $parseSpeed): self
    {
        if ($this->general === null) {
            return $this;
        }

        return new self(
            general    : $this->general->withParseSpeed($parseSpeed),
            videoTracks: $this->videoTracks,
            audioTracks: $this->audioTracks,
            textTracks : $this->textTracks,
            music      : $this->music,
        );
    }

    /**
     * A copy whose video tracks carry `$writer` as the program that wrote the file's statistics tags,
     * as ffprobe names it, or '' when no stream names one. The bitrate figure and the mark of a file
     * that waits for its writer read the writer, so the copy works its values out again by
     * {@see MediaInfoDerivation}, because a read works a record out before ffprobe names the writer.
     */
    public function withStatisticsWriter(string $writer): self
    {
        return MediaInfoDerivation::again(new self(
            general    : $this->general,
            videoTracks: array_map(static fn(MediaInfoVideo $video): MediaInfoVideo => $video->withStatisticsWriter($writer), $this->videoTracks),
            audioTracks: $this->audioTracks,
            textTracks : $this->textTracks,
            music      : $this->music,
        ));
    }

    /**
     * An XXH3 hash of the full mediainfo record content, excluding the database-specific
     * metadata id, mediaFileId, sourceMtime and sourceSize.
     *
     * It says whether parsed model data has changed since a prior parse, through a new
     * column or updated extraction, so a force refresh skips database writes for unchanged
     * files.
     */
    public function computeHash(): string
    {
        $canonical = [];

        if ($this->general !== null) {
            // The stamp and the flag follow from the values, so they are left out, as MediaInfo's own
            // values are while no rule changed one, which keeps the hash of a row stored before
            // Tabularr kept them.
            $canonical['general'] = $this->modelToHashArray(
                $this->general,
                ['id', 'mediaFileId', 'sourceMtime', 'sourceSize', 'mediainfoHash', 'createdAt', 'updatedAt', 'parseSpeed', 'derivationVersion', 'waitsForRead'],
            );
            // A count of none was empty before it was 0, and the hash of a stored row says it
            // still is, so a file that did not change is not written again for it.
            foreach (['videoCount', 'audioCount', 'textCount', 'imageCount', 'menuCount', 'otherCount'] as $count) {
                $canonical['general'][$count] = ($canonical['general'][$count] ?? 0) ?: null;
            }
        }

        if ($this->music !== null) {
            // A change in the music tags triggers a re-persist, as a track change does.
            $canonical['music'] = $this->modelToHashArray(
                $this->music,
                ['id', 'mediaFileId', 'createdAt', 'updatedAt'],
            );
        }

        $canonical['video'] = array_map(
            fn(MediaInfoVideo $v) => $this->modelToHashArray($v, ['id', 'mediaFileId']),
            $this->videoTracks,
        );
        $canonical['audio'] = array_map(
            fn(MediaInfoAudio $a) => $this->modelToHashArray($a, ['id', 'mediaFileId']),
            $this->audioTracks,
        );
        $canonical['text'] = array_map(
            fn(MediaInfoText $t) => $this->modelToHashArray($t, ['id', 'mediaFileId']),
            $this->textTracks,
        );

        $encoded = Json::encodeValue($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === null) {
            // The fallback for an encoding failure.
            $encoded = serialize($canonical);
        }

        return hash('xxh3', $encoded, true);
    }

    /**
     * The model's public properties as an array, excluding the given metadata-only keys,
     * which do not represent mediainfo content.
     *
     * @param string[] $excludeKeys
     * @return array<string, mixed>
     */
    private function modelToHashArray(object $model, array $excludeKeys): array
    {
        /** @var array<string, mixed> $props */
        $props = get_object_vars($model);
        foreach ($excludeKeys as $key) {
            unset($props[$key]);
        }
        if (($props['given'] ?? null) === [] || (array_key_exists('given', $props) && $props['given'] === null)) {
            unset($props['given']);
        }
        return $props;
    }
}
