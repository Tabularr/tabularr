<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaInfo\Models\MediaInfoText;

/**
 * Which subtitle tracks of a video a task of Tabularr added, so a listing of the tracks that arrived
 * with the video leaves them out, because Tabularr's own work never joins New Subtitles.
 *
 * `places` counts the video's subtitle tracks from 0 in the order the file holds them, as
 * {@see EmbeddedTrackFacts::$added} does, and `last` is how many of the last ones hold files the task
 * embedded, which every tool adds after the tracks the video had.
 */
final readonly class TracksATaskAdded
{
    /** @param list<int> $places */
    public function __construct(public array $places = [], public int $last = 0) {}

    /** These tracks after a task that recorded `$facts` wrote the video again. */
    public function after(EmbeddedTrackFacts $facts): self
    {
        return new self(EmbeddedTrackFacts::placesWith($this->places, $facts->added), $this->last + count($facts->sidecars));
    }

    /**
     * The tracks that arrived with the video, each at its index.
     *
     * @param array<int, MediaInfoText> $tracks the video's subtitle tracks, in the file's order
     * @return array<int, MediaInfoText>
     */
    public function arrivedAmong(array $tracks): array
    {
        $kept = $this->last > 0 ? array_slice($tracks, 0, -$this->last, true) : $tracks;
        $added = array_intersect_key(array_keys($tracks), array_flip($this->places));

        return array_diff_key($kept, array_flip($added));
    }

    /** What the owed row keeps, or null when no task added a track. */
    public function toDetail(): ?string
    {
        return $this->places === [] && $this->last === 0 ? null : Json::encodeStored(['places' => $this->places, 'last' => $this->last]);
    }

    public static function fromDetail(string $detail): self
    {
        $stored = $detail === '' ? [] : Json::decodeStoredArrayOrEmpty($detail);
        $places = is_array($stored['places'] ?? null) ? array_values(array_filter($stored['places'], is_int(...))) : [];

        return new self($places, max(0, Cast::toInt($stored['last'] ?? 0)));
    }
}
