<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Utils\Cast;

/**
 * One subtitle track of a cached video: where it sits in the container and what the cache
 * holds for it.
 *
 * `streamOrder` is the container-wide track position, which is mkvmerge's track id for
 * Matroska and ffprobe's stream index otherwise. MediaInfo stores the same number as
 * `stream_order`. `uniqueId` is the Matroska track UID and is null for other containers.
 * `imageFileName` names the kept PGS stream of a timing track, or is empty when the stream
 * was too large to keep.
 */
final readonly class EmbeddedTextTrack
{
    public function __construct(
        public int                   $streamOrder,
        public ?string               $uniqueId,
        public string                $codec,
        public EmbeddedTextTrackKind $kind,
        public string                $fileName = '',
        public string                $format = '',
        public string                $imageFileName = '',
    ) {}

    /** @return array{stream_order: int, unique_id: ?string, codec: string, kind: string, file: string, format: string, image: string} */
    public function toArray(): array
    {
        return [
            'stream_order' => $this->streamOrder,
            'unique_id'    => $this->uniqueId,
            'codec'        => $this->codec,
            'kind'         => $this->kind->value,
            'file'         => $this->fileName,
            'format'       => $this->format,
            'image'        => $this->imageFileName,
        ];
    }

    /**
     * Rebuilds a track from {@see toArray()}, or returns null for a row that is not one.
     *
     * @param array<mixed> $row
     */
    public static function fromArray(array $row): ?self
    {
        $kind = EmbeddedTextTrackKind::tryFrom(Cast::toString($row['kind'] ?? ''));
        $streamOrder = $row['stream_order'] ?? null;
        if ($kind === null || !is_int($streamOrder) || $streamOrder < 0) {
            return null;
        }

        $fileName = Cast::toString($row['file'] ?? '');
        $imageFileName = Cast::toString($row['image'] ?? '');
        // A file name from the manifest is joined to the entry directory, so anything that
        // could leave that directory makes the row invalid.
        foreach ([$fileName, $imageFileName] as $name) {
            if ($name !== '' && basename($name) !== $name) {
                return null;
            }
        }
        if ($kind !== EmbeddedTextTrackKind::Unsupported && $fileName === '') {
            return null;
        }

        $uniqueId = $row['unique_id'] ?? null;

        return new self(
            $streamOrder,
            is_string($uniqueId) && $uniqueId !== '' ? $uniqueId : null,
            Cast::toString($row['codec'] ?? ''),
            $kind,
            $fileName,
            Cast::toString($row['format'] ?? ''),
            $imageFileName,
        );
    }
}
