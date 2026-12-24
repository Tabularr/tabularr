<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;

/**
 * Counts how many of the items a filtered walk returned are new since the baseline
 * watermark, which is the number the incremental walk's deletion check is missing.
 *
 * A filtered walk sees only what changed, so on its own it cannot notice that something
 * disappeared, because a deleted item is indistinguishable from an unchanged one.
 * Reconciling the library's item count closes that hole, given one extra fact:
 *
 *     total_now = total_then + additions_that_survived - deletions_of_older_items
 *
 * `total_then` is the stored baseline, `total_now` comes from an unfiltered `Limit=0` probe,
 * and `additions_that_survived` is what this class counts. An item created after the watermark
 * that no longer exists is not returned by the walk and not in `total_now`, so it drops out of
 * both sides. Equality therefore holds exactly when nothing older was deleted, and any other
 * result forces a full walk. That full walk sweeps on a pass that sweeps, and on a pass that
 * does not sweep it may sweep the one library when the pass asks for it and the walk saw every
 * item the server counts, which docs/LIBRARY_SCAN_CONTRACT.md "Get Recent Changes from Managers
 * and Servers reads what a service says changed" describes.
 *
 * Newness comes first from `DateCreated`, a fact the server reports about its own item in the
 * clock domain of the watermark that came from its `Date` header. Jellyfin and Emby take it
 * from the file's modified time, which an import by Sonarr or Radarr keeps, so an item moved in
 * with an old file time has a `DateCreated` older than the watermark and would count as an edit.
 * The tally keeps the ids of such items, {@see oldItemIds()}, and the walk counts each one that
 * Tabularr first stored after it recorded the baseline as an addition, see
 * {@see \App\MediaServer\Repositories\MediaServerTargetRepository::countItemsFirstStoredAfter()}.
 * The rows can say that, because the baseline is recorded only when the app's rows match the
 * server's items, so an item the baseline counted that Tabularr tracks had rows then. An item
 * Tabularr does not track has no row at all and stays an edit, because its rows cannot tell
 * whether the server held it then. Counting a moved-in item also keeps it from balancing the
 * count of an item the server removed, which it did while it counted as an edit.
 *
 * The comparison is strict against the raw watermark rather than the margin-adjusted bound
 * the filter was sent with. The margin exists to make the walk fetch a little extra, and
 * letting it into the arithmetic would count items already in `total_then` as additions and
 * inflate the expected total.
 */
final class IncrementalWalkTally
{
    private int $additions = 0;

    private int $seen = 0;

    private bool $tooLong = false;

    /** @var array<int, true> the hash of each id recorded, so an item read twice counts once */
    private array $recorded = [];

    /**
     * The most ids of old items the tally keeps. A listing that saved more old items again is a
     * server refreshing its library, and the walk then counts none of them as moved in, which
     * fails the count check and costs a full walk, the safe direction.
     */
    private const int MAX_OLD_ITEM_IDS = 2000;

    /** @var list<string> the ids of the items whose `DateCreated` is not after the watermark */
    private array $oldItemIds = [];

    private bool $tooManyOldItems = false;

    /**
     * @param int $watermarkEpoch the raw stored watermark in the server's clock, rather than
     *        the margin-adjusted `MinDateLastSaved` bound
     * @param int|null $libraryTotal the library's whole item count, given to a filtered walk's
     *        tally so it can turn down a listing that holds more than half of the library, which
     *        a full walk reads faster than the filtered walk and the full walk after it together
     * @param int $pageSize the walk's page size, because a listing that fits on its first page
     *        costs nothing more to read, whatever share of the library it holds
     */
    public function __construct(
        private readonly int  $watermarkEpoch,
        private readonly ?int $libraryTotal = null,
        private readonly int  $pageSize = 0,
    ) {}

    /**
     * Whether the walk reads on past the first page of a listing of `$total` items. It turns down
     * a listing longer than one page that holds more than half of the library's items, and
     * remembers that it did.
     */
    public function acceptsListingOf(int $total): bool
    {
        if ($this->libraryTotal !== null && $total > $this->pageSize && $total * 2 > $this->libraryTotal) {
            $this->tooLong = true;
            return false;
        }

        return true;
    }

    /** Whether the walk turned down its listing as holding most of the library. */
    public function turnedDownTheListing(): bool
    {
        return $this->tooLong;
    }

    /**
     * Classifies one item the walk returned.
     *
     * An item with no readable `DateCreated` counts as an addition, which is the safe
     * direction. Over-counting additions inflates the expected total, so the reconciliation
     * fails and the library is checked again, show by show for a TV library and in full
     * otherwise. Under-counting would let a deletion balance out and be missed, which is the
     * outcome this mechanism exists to prevent.
     *
     * An item whose id the tally has recorded already counts no more, because a walk can read
     * one item twice when items change places during it, and if that walk also passed over
     * another item it would count as many items as the server holds and pass the count check,
     * which would then remove the passed-over item's rows. An item without an id counts each
     * time, which is the safe direction for the same reason as above, and the pager counts
     * such an item as a move anyway.
     *
     * @param array<array-key, mixed> $item
     */
    public function record(array $item): void
    {
        $id = $item['Id'] ?? null;
        if (is_string($id) && $id !== '') {
            // An eight-byte hash as an integer key keeps the record of a large music library's walk near
            // 16 MB, where the ids themselves as string keys would cost about twice as much. Two
            // ids that share a hash count once, which fails the check and costs a full walk,
            // the safe direction, and is expected about once in 10^8 walks of that size.
            $key = self::keyOf($id);
            if (isset($this->recorded[$key])) {
                return;
            }
            $this->recorded[$key] = true;
        }
        $this->seen++;

        $created = trim(Cast::toString($item['DateCreated'] ?? ''));
        if ($created === '') {
            $this->additions++;
            return;
        }

        $epoch = DbClock::parse($created);
        if ($epoch === null || $epoch > $this->watermarkEpoch) {
            $this->additions++;
            return;
        }
        if (is_string($id) && $id !== '') {
            if (count($this->oldItemIds) < self::MAX_OLD_ITEM_IDS) {
                $this->oldItemIds[] = $id;
            } else {
                $this->tooManyOldItems = true;
            }
        }
    }

    /**
     * The ids of the items the walk returned whose `DateCreated` is not after the watermark, which
     * are edits of items the baseline counted or items moved in with an old file time. Empty when
     * there were more than {@see MAX_OLD_ITEM_IDS}, so none of them counts as moved in.
     *
     * @return list<string>
     */
    public function oldItemIds(): array
    {
        return $this->tooManyOldItems ? [] : $this->oldItemIds;
    }

    /**
     * Whether the walk returned the item with this id. Two ids that share a hash both read as
     * returned, which makes an item the server has not saved yet look saved, so the count
     * check walks the library in full, the safe direction.
     */
    public function returned(string $id): bool
    {
        return $id !== '' && isset($this->recorded[self::keyOf($id)]);
    }

    /** The eight-byte hash of an id as an integer key, see {@see record()}. */
    private static function keyOf(string $id): int
    {
        $key = unpack('q', hash('xxh64', $id, true));

        return is_array($key) ? Cast::toInt($key[1] ?? 0) : 0;
    }

    /** Items created after the watermark, meaning new since the baseline. */
    public function additions(): int
    {
        return $this->additions;
    }

    /** Every item the filtered walk returned, additions and in-place edits alike. */
    public function seen(): int
    {
        return $this->seen;
    }
}
