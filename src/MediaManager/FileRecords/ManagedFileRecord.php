<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Utils\Cast;

/** One file as a media manager records it: where it is, what it is for, and its details. */
final readonly class ManagedFileRecord
{
    /**
     * @param int $id The record's ID at the media manager, which gives a file a new one whenever it reads the file as new.
     * @param list<int> $on The IDs of the episodes, the movie, or the tracks the file is for, in ascending order.
     * @param string $audioLanguages The languages of its audio tracks as the media manager read them, such as "eng/jpn", or ''.
     * @param bool $isMain Whether it is the file the media manager shows, where a movie has more files than one.
     * @param int $size The size of the file as the media manager last read it from the disk, or 0 when it gives none.
     * @param int $resolution The resolution a library scan of the media manager gives a quality by the file's picture, such as 1080, or 0 when it did not read the picture.
     */
    public function __construct(
        public int $id,
        public array $on,
        public FileRecordDetails $details,
        public string $audioLanguages = '',
        public bool $isMain = true,
        public int $size = 0,
        public int $resolution = 0,
    ) {}

    /** @param array<array-key, mixed>|null $data What {@see stored()} gave. */
    public static function fromStored(?array $data): ?self
    {
        if ($data === null || Cast::toInt($data['id'] ?? 0) < 1) {
            return null;
        }

        return new self(
            Cast::toInt($data['id'] ?? 0),
            array_values(array_map(Cast::toInt(...), is_array($data['on'] ?? null) ? $data['on'] : [])),
            FileRecordDetails::from(is_array($data['details'] ?? null) ? $data['details'] : []),
            Cast::toString($data['audio'] ?? ''),
            Cast::toBool($data['main'] ?? true),
            Cast::toInt($data['size'] ?? 0),
            Cast::toInt($data['resolution'] ?? 0),
        );
    }

    /** @return array<string, mixed> */
    public function stored(): array
    {
        return ['id' => $this->id, 'on' => $this->on, 'details' => $this->details->stored(), 'audio' => $this->audioLanguages, 'main' => $this->isMain, 'size' => $this->size, 'resolution' => $this->resolution];
    }

    public function isSameAs(self $other): bool
    {
        return $this->id === $other->id && $this->on === $other->on && $this->details->isSameAs($other->details);
    }

    /**
     * Whether nobody changed the record since it read as `$earlier`, where the media manager reads the quality
     * again once another file is at the path and leaves the rest of the record as it was, as Lidarr does for a
     * file that is no better than the one before it. The size in the record tells that it read another file.
     */
    public function isRereadOf(self $earlier): bool
    {
        return $this->size !== $earlier->size
            && $this->isSameAs(new self($earlier->id, $earlier->on, $earlier->details->with(['quality' => $this->details->quality])));
    }
}
