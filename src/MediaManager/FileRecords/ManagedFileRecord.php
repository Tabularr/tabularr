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
     */
    public function __construct(
        public int $id,
        public array $on,
        public FileRecordDetails $details,
        public string $audioLanguages = '',
        public bool $isMain = true,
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
        );
    }

    /** @return array<string, mixed> */
    public function stored(): array
    {
        return ['id' => $this->id, 'on' => $this->on, 'details' => $this->details->stored(), 'audio' => $this->audioLanguages, 'main' => $this->isMain];
    }

    public function isSameAs(self $other): bool
    {
        return $this->id === $other->id && $this->on === $other->on && $this->details->isSameAs($other->details);
    }
}
