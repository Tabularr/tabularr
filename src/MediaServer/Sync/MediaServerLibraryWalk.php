<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * What an adapter's walk of one library established.
 *
 * A complete walk re-stamped every row the library still has, so the library joins the
 * sweep scope and its watermark may advance. A narrowed walk, such as the Jellyfin family's
 * incremental or artist-scoped pass, proved its own coverage and stamped only what it
 * fetched. Sweeping its library would delete every row it skipped, so it never joins.
 *
 * A walk answered every change of the library up to its start when it read every item the
 * server saved before that moment, either all at once or since an earlier walk that had read
 * the rest. A complete walk did, and so did every filtered walk of the Jellyfin family that read
 * its whole listing, because it read every item saved since the last walk that covered the
 * library began: one that proved itself, one that leaves items the server has not saved yet for
 * the next run, which no change names until the server saves them after the walk began, and one
 * whose count differed and whose library was then checked show by show. The pipeline notes such a
 * library's folders, which Get Recent Changes from Managers and Servers relies on to read a
 * library at most once a run.
 *
 * A complete walk may also prove that the library can be swept on its own on a pass that does
 * not sweep, which the Jellyfin family's walk does when its count check started it and it saw
 * every item the server counts. The pipeline then removes that library's stale rows at once and
 * stores `$sweptWatermark`, whose incremental baseline describes the library as the walk saw it,
 * and it stores `$watermark` when the sweep fails, so the baseline never claims rows a sweep did
 * not remove.
 *
 * A check of each show, which Plex runs in place of a walk of a TV section whose stamps moved,
 * reads only the shows that changed, so it is narrowed, but once every show it read finished it
 * proves the section holds nothing else a plain scan fills, and `$checkedStamps` holds the
 * section's stamps for the pipeline to store. The time of the last full walk stays, because the
 * check reads the files Tabularr tracked since then that no server row names yet, and a stamp
 * that moved it would leave those files out of every later check.
 */
final readonly class MediaServerLibraryWalk
{
    private function __construct(
        public bool                     $complete,
        public ?MediaServerLibraryState $watermark = null,
        public ?MediaServerLibraryState $sweptWatermark = null,
        public ?MediaServerLibraryState $checkedStamps = null,
        public bool                     $answeredEveryChange = false,
    ) {}

    /**
     * @param MediaServerLibraryState|null $watermark the state to store when no page of the
     *        walk failed, or null to leave the stored watermark alone
     */
    public static function complete(?MediaServerLibraryState $watermark): self
    {
        return new self(true, $watermark, answeredEveryChange: true);
    }

    /**
     * A complete walk whose library a pass that does not sweep sweeps on its own.
     *
     * @param MediaServerLibraryState $watermark the state to store when the sweep fails
     * @param MediaServerLibraryState $sweptWatermark the state to store after the sweep
     */
    public static function completeAndSweepable(MediaServerLibraryState $watermark, MediaServerLibraryState $sweptWatermark): self
    {
        return new self(true, $watermark, $sweptWatermark, answeredEveryChange: true);
    }

    public static function narrowed(): self
    {
        return new self(false);
    }

    /**
     * A narrowed walk that read every item the server saved since the last walk that covered the
     * library began, so it answered every change of the library up to its own start.
     */
    public static function narrowedThroughItsStart(): self
    {
        return new self(false, answeredEveryChange: true);
    }

    /**
     * A check of each show that read every show it had to, whose library's stamps the pipeline
     * stores without moving the time of the last full walk.
     */
    public static function checked(MediaServerLibraryState $stamps): self
    {
        return new self(false, null, null, $stamps);
    }
}
