<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Cache\LruMemoryCache;
use App\Core\Database\Changes\ConnectionChangeMarks;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Utils\Json;

/**
 * Keeps this worker's counts for the states cache_folder_counts refuses, see
 * {@see \App\Web\Models\MediaQueryState::isPersistable()}, such as the page total of a filtered
 * view. The entry cap bounds the memory a long-lived worker spends on distinct filters.
 *
 * A count whose statement reads only tables and columns that `app_table_changes` counts, and TEMP
 * filter sets kept on such counts, is kept while none of those counts moved, so a scan's or a
 * task's commit to any other table keeps it, see {@see ConnectionChangeProbe::watchedSince()}.
 * Such an entry also needs the marker table it creates on this connection, which a connection that
 * was opened again has lost. Any other count carries the marks {@see ConnectionChangeProbe} read
 * when it was counted, and the first lookup after a commit from another connection or a write on
 * this one drops it.
 *
 * A count kept on change counts holds for every worker, because the counts are the database's,
 * so {@see self::storeUnlessChanged()} gives its stamp, the counts it was read at and its key as
 * one number, and the caller stores the count under it in `cache_folder_counts`. Another worker
 * finds it there under {@see self::sharedStamp()}, so a page the browser asks for beside another
 * request, which the other worker takes, does not count the view again. The key is in the stamp
 * because it holds the times a filter's dates name now, see
 * {@see \App\Web\Models\MediaQueryState::keptKey()}, so the caller stores one row for each view
 * under the view's own key, and a row stored for another time is never found. The caller counts
 * such a view while it holds the view's {@see FolderCountLock}, so when both workers ask for the
 * count at once, one counts and the other waits and reads what it stored.
 *
 * A count kept only by this connection's marks stays this worker's, because the marks say only
 * that nothing was written since this connection read them, which says nothing to another
 * connection. That is a count whose statement reads what no change count covers, such as a TEMP
 * table a request filled for itself or a table without the triggers of `app_table_changes`, and a
 * count stored without its statements.
 */
class TransientCountMemo
{
    /** The prefix of the TEMP tables this memo counts, which is only its marker table. */
    private const string TABLE_PREFIX = 'tbr_transient_count_';

    /** The TEMP table whose presence says that the connection is the one the counted entries were read on. */
    private const string MARKER_TABLE = self::TABLE_PREFIX . 'marker';

    /** @var LruMemoryCache<array{marks: ConnectionChangeMarks, watched: array<string, int>|null, total_files: int, total_dirs: int|null}> */
    private readonly LruMemoryCache $entries;

    /**
     * The files each count found last, kept after a write drops the count, see {@see self::lastFiles()}.
     *
     * @var LruMemoryCache<int>
     */
    private readonly LruMemoryCache $files;

    public function __construct(
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        int $maxEntries = SettingsRegistry::TRANSIENT_COUNT_MEMO_ENTRIES,
    ) {
        $this->entries = new LruMemoryCache($maxEntries);
        $this->files = new LruMemoryCache($maxEntries);
    }

    /**
     * The number of files the last count of this key found, or null when none was counted.
     *
     * It outlives the count it came from, because a write that makes the total wrong to show
     * leaves it a good measure of how broad the filter is, and the next count of a broad filter
     * reads the grouping index rather than seeking every file it matches, see
     * {@see FolderGroupQueryBuilder::buildGroupCountQuery()}.
     */
    public function lastFiles(string $key): ?int
    {
        return $this->files->get($key);
    }

    /**
     * Captures both connection marks and the change counts before a count or lookup, or null when
     * the marks could not be read. Counts that could not be read leave the marks without them.
     */
    public function readMarks(): ?ConnectionChangeMarks
    {
        return $this->connectionChangeProbe->read(self::TABLE_PREFIX)?->withCounts($this->connectionChangeProbe->countsBefore());
    }

    /**
     * File-only counts cannot answer a folder request that also needs directory totals.
     *
     * @return array{total_files: int, total_dirs: int}|null
     */
    public function find(string $key, ?ConnectionChangeMarks $marks, bool $withDirectories = true): ?array
    {
        $entry = $this->entries->get($key);
        if ($entry === null) {
            return null;
        }
        if ($marks === null || !self::holds($entry, $marks)) {
            $this->entries->forget($key);
            return null;
        }

        if ($withDirectories && $entry['total_dirs'] === null) {
            return null;
        }

        return ['total_files' => $entry['total_files'], 'total_dirs' => $entry['total_dirs'] ?? 0];
    }

    /**
     * The stamp a count of `$texts` would be kept under if it were read now, which is the stamp of
     * a count another worker read while nothing it reads has changed since, or null when no count
     * covers what the statements read.
     *
     * @param list<string> $texts
     */
    public function sharedStamp(string $key, array $texts): ?int
    {
        $watched = $this->connectionChangeProbe->watchedSince($this->connectionChangeProbe->countsBefore(), $texts);

        return $watched === null ? null : self::stampOf($watched, $key);
    }

    /**
     * Stores a count only when nothing it read changed while it ran. `$texts` are the statements
     * the count ran, and a count stored without them is kept only until the marks move. It
     * returns the stamp of a count kept on change counts, which holds for every worker, and null
     * for any other.
     *
     * @param list<string> $texts
     */
    public function storeUnlessChanged(string $key, ?ConnectionChangeMarks $before, int $files, ?int $dirs, array $texts = []): ?int
    {
        $this->files->put($key, $files);
        $watched = $before === null || $texts === [] ? null : $this->connectionChangeProbe->watchedSince($before->counts, $texts);
        if ($watched !== null && !$this->connectionChangeProbe->keepMarker(self::MARKER_TABLE)) {
            $watched = null;
        }
        $after = $this->readMarks();
        if ($before === null || $after === null) {
            $this->entries->forget($key);
            return null;
        }
        if ($watched !== null && $after->counts !== null && ConnectionChangeProbe::unchanged($watched, $after->counts)) {
            $this->entries->put($key, ['marks' => $after, 'watched' => $watched, 'total_files' => $files, 'total_dirs' => $dirs]);
            return self::stampOf($watched, $key);
        }
        if ($after->changedSince($before->dataVersion, $before->totalChanges, $before->tables)) {
            $this->entries->forget($key);
            return null;
        }
        $this->entries->put($key, ['marks' => $after, 'watched' => null, 'total_files' => $files, 'total_dirs' => $dirs]);

        return null;
    }

    /**
     * The change counts a count was read at and the key it is kept under as one number, a hash of
     * 60 bits, so two that differ give the same stamp only by a chance too small to meet.
     *
     * @param array<string, int> $watched
     */
    private static function stampOf(array $watched, string $key): int
    {
        ksort($watched);

        return (int) hexdec(substr(hash('xxh3', $key . ' ' . (Json::encodeValue($watched) ?? '')), 0, 15));
    }

    /**
     * Whether a kept count still holds: no count of a table it read moved and the marker table is
     * still there, or, for a count no change count covers, nothing committed anywhere and this
     * connection wrote nothing.
     *
     * @param array{marks: ConnectionChangeMarks, watched: array<string, int>|null, total_files: int, total_dirs: int|null} $entry
     */
    private static function holds(array $entry, ConnectionChangeMarks $now): bool
    {
        if ($entry['watched'] === null) {
            return !$now->changedSince($entry['marks']->dataVersion, $entry['marks']->totalChanges, $entry['marks']->tables);
        }

        return $now->tables === 1
            && $now->counts !== null
            && ConnectionChangeProbe::unchanged($entry['watched'], $now->counts);
    }
}
