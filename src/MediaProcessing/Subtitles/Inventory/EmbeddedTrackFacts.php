<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * What a task did to the subtitle tracks of the video it works on, recorded on the file's item
 * data so the carry of each track's check reads it once the new video's MediaInfo is stored.
 *
 * `sidecars` are the files the task embedded, in the order it embedded them. `retimed` names the
 * old tracks whose timing it changed, whether a task run or a sync in Edit Subtitles asked for it.
 * A track is named as {@see SubtitleSource::key()} names it after the video's
 * id, `uid:<unique id>` or else `order:<stream order>`, because mkvmerge's track id is MediaInfo's
 * stream order in a Matroska file. See {@see EmbeddedTrackCarry}.
 */
final readonly class EmbeddedTrackFacts
{
    public const string ITEM_DATA_KEY = '__embeddedTrackFacts';

    /**
     * @param list<EmbeddedSidecar> $sidecars
     * @param list<string> $retimed
     * @param list<int> $added the places of the tracks a mux wrote beside the video's own, among its
     *                         subtitle tracks and counted from 0, which holds no track of `$sidecars`
     */
    public function __construct(
        public array $sidecars = [],
        public array $retimed = [],
        public array $added = [],
    ) {}

    /** A track's name by its UID, or by its stream order when it has none. */
    public static function trackKey(?string $uniqueId, ?int $streamOrder): string
    {
        $uid = trim((string) $uniqueId);

        return $uid !== '' ? 'uid:' . $uid : 'order:' . ($streamOrder ?? -1);
    }

    public static function keyOf(MediaInfoText $track): string
    {
        return self::trackKey($track->uniqueId, $track->streamOrder);
    }

    /** The facts recorded on the file so far, or none. */
    public static function of(TaskRunFile $file): self
    {
        $facts = $file->getItemDataValue(self::ITEM_DATA_KEY);

        return $facts instanceof self ? $facts : new self();
    }

    public function recordOn(TaskRunFile $file): void
    {
        $file->setItemDataValue(self::ITEM_DATA_KEY, $this);
    }

    public function withSidecar(EmbeddedSidecar $sidecar): self
    {
        return new self([...$this->sidecars, $sidecar], $this->retimed, $this->added);
    }

    /** The same facts with one more retimed track. */
    public function withRetimed(string $trackKey): self
    {
        $retimed = in_array($trackKey, $this->retimed, true) ? $this->retimed : [...$this->retimed, $trackKey];

        return new self($this->sidecars, $retimed, $this->added);
    }

    /**
     * The same facts with the tracks one more mux added, at their places in the video it wrote.
     *
     * @param list<int> $places
     */
    public function withAdded(array $places): self
    {
        return new self($this->sidecars, $this->retimed, self::placesWith($this->added, $places));
    }

    /**
     * The places of the tracks added so far once a later mux added others, each of which moves the
     * tracks behind it one place on.
     *
     * @param list<int> $places
     * @param list<int> $new
     * @return list<int>
     */
    public static function placesWith(array $places, array $new): array
    {
        sort($new);
        foreach ($new as $place) {
            $places = array_map(static fn(int $held): int => $held >= $place ? $held + 1 : $held, $places);
            $places[] = $place;
        }
        sort($places);

        return $places;
    }

    /**
     * The indexes of the old tracks the keys name, in the keys' order. An order key also finds a
     * track that has a UID, because a task may read a track without it, and a key no track has
     * is left out.
     *
     * @param list<string> $keys
     * @param array<int, MediaInfoText> $before
     * @return list<int>
     */
    public static function indexesOf(array $keys, array $before): array
    {
        $byKey = [];
        foreach ($before as $index => $track) {
            $byKey[self::keyOf($track)] ??= $index;
            $byKey[self::trackKey(null, $track->streamOrder)] ??= $index;
        }
        $indexes = [];
        foreach ($keys as $key) {
            if (isset($byKey[$key])) {
                $indexes[] = $byKey[$key];
            }
        }

        return $indexes;
    }
}
