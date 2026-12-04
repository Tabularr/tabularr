<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\Cast;
use App\Library\Scanner\ScanFence;

/**
 * The titles one connection's change feed named, which a scan's pass reads on that connection
 * beside its own scope.
 *
 * A library that holds one of `$titlePaths` is walked whatever its stamp says, because Jellyfin
 * and Emby stamp a library with its newest item, which an edit of an item already there leaves
 * as it was. `$itemIds` holds every id the feed gave a title, and a title whose stored id the
 * server no longer holds, or that has none, is fetched by those ids rather than searched for by
 * name, or rather than walked when the title has no kind and one server library tells it. A title
 * can have more than one, because a movie folder that holds two release files is two movie items
 * on Jellyfin and Emby. See docs/LIBRARY_SCAN_CONTRACT.md "A scan reads what each media server
 * says changed before it reads the server".
 */
final readonly class MediaServerFeedTitles
{
    /**
     * @param list<string> $titlePaths the title folders the feed named that Tabularr holds
     * @param array<string, list<string>> $itemIds every id the feed gave a title, by title folder
     */
    public function __construct(
        public array $titlePaths = [],
        public array $itemIds = [],
    ) {}

    /**
     * The titles the fence of a scan over selected paths holds, with their ids, so a title the
     * feed named outside the scan's paths joins none of its passes.
     */
    public function inside(ScanFence $fence): self
    {
        if ($fence->coversEveryLibrary()) {
            return $this;
        }
        $kept = $fence->keep($this->titlePaths);

        return new self($kept, array_intersect_key($this->itemIds, array_fill_keys($kept, true)));
    }

    /**
     * These titles as plain values, which a wave 2 lane reads back with {@see fromSaved()}. The ids
     * are kept as pairs, because a title folder named only by digits would turn into a number as
     * a key.
     *
     * @return array{titlePaths: list<string>, itemIds: list<array{string, list<string>}>}
     */
    public function toSaved(): array
    {
        $itemIds = [];
        foreach ($this->itemIds as $titlePath => $ids) {
            $itemIds[] = [(string) $titlePath, $ids];
        }

        return ['titlePaths' => $this->titlePaths, 'itemIds' => $itemIds];
    }

    /** The titles {@see toSaved()} wrote, or none from a value of another shape. */
    public static function fromSaved(mixed $saved): self
    {
        if (!is_array($saved)) {
            return new self();
        }
        $itemIds = [];
        foreach (is_array($saved['itemIds'] ?? null) ? $saved['itemIds'] : [] as $pair) {
            $titlePath = is_array($pair) ? Cast::toString($pair[0] ?? '') : '';
            if (is_array($pair) && $titlePath !== '') {
                $itemIds[$titlePath] = Cast::toNonEmptyStringList($pair[1] ?? null);
            }
        }

        return new self(Cast::toNonEmptyStringList($saved['titlePaths'] ?? null), $itemIds);
    }
}
