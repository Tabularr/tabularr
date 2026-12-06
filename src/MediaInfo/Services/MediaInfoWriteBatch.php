<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\MediaInfo\Models\MediaInfoRecord;

/**
 * The MediaInfo records a parallel populate has read and not written yet, with the per-file hook
 * calls that wait for them, which {@see MediaInfoService} writes together in one transaction.
 *
 * The records are due once {@see SettingsRegistry::MEDIAINFO_WRITE_BATCH_FILES} files are held or
 * {@see SettingsRegistry::MEDIAINFO_WRITE_BATCH_SECONDS} have passed since the first of them was
 * held, so a scan's reads take the write lock once for about fifty files rather than once for
 * each. The hook call about a file whose record is held waits for the write too, because a caller
 * that hears that a file was read reads its row, and the row is in the database only once its
 * transaction commits.
 *
 * A write that finds another connection writing keeps the records and the calls, and the reads
 * go on, until {@see mayKeep()} says it must wait.
 *
 * A process that ends before a write loses the records it held. Each of those files keeps the
 * MediaInfo it had before, which a changed file, given a row of its own by the walk, does not
 * have, so the next scan reads it again.
 */
final class MediaInfoWriteBatch
{
    /** @var array<int, MediaInfoRecord> The records held, by media file ID, in the order they came. */
    private array $records = [];

    /** @var list<array{int, string}> The hook calls held, each a media file ID and its stage. */
    private array $calls = [];

    /** When the oldest record held was held, on the monotonic clock. */
    private ?float $heldSince = null;

    /** Holds `$record` for the next write, in place of one held for the same file, at `$now`. */
    public function hold(MediaInfoRecord $record, float $now): void
    {
        $mediaFileId = $record->general->mediaFileId ?? 0;
        unset($this->records[$mediaFileId]);
        $this->records[$mediaFileId] = $record;
        $this->heldSince ??= $now;
    }

    /**
     * Whether a write of `$held` records may keep them when another connection holds the write
     * lock, rather than wait for it. Past {@see SettingsRegistry::MEDIAINFO_WRITE_HELD_MOST_FILES}
     * records, and at the end of a run, a write waits as every write does, because SQLite gives a
     * waiting writer no turn and the lanes' writes could otherwise keep the records from ever
     * being written.
     */
    public static function mayKeep(int $held, bool $finish): bool
    {
        return !$finish && $held < SettingsRegistry::MEDIAINFO_WRITE_HELD_MOST_FILES;
    }

    /** How many records are held. */
    public function count(): int
    {
        return count($this->records);
    }

    /** Whether a record of the file is held. */
    public function holds(int $mediaFileId): bool
    {
        return isset($this->records[$mediaFileId]);
    }

    /** Holds the hook call that says what happened to a file whose record is held until its write. */
    public function call(int $mediaFileId, string $stage): void
    {
        $this->calls[] = [$mediaFileId, $stage];
    }

    /** Whether nothing is held. */
    public function isEmpty(): bool
    {
        return $this->records === [] && $this->calls === [];
    }

    /** Whether enough records are held, or the oldest has waited long enough at `$now`, to write them. */
    public function isDue(float $now): bool
    {
        return count($this->records) >= SettingsRegistry::MEDIAINFO_WRITE_BATCH_FILES
            || ($this->heldSince !== null && $now - $this->heldSince >= SettingsRegistry::MEDIAINFO_WRITE_BATCH_SECONDS);
    }

    /**
     * The records held, in the order they came.
     *
     * @return list<MediaInfoRecord>
     */
    public function records(): array
    {
        return array_values($this->records);
    }

    /**
     * The hook calls held, once the records are written, after which nothing is held.
     *
     * @return list<array{int, string}>
     */
    public function takeCalls(): array
    {
        $calls = $this->calls;
        $this->records = [];
        $this->calls = [];
        $this->heldSince = null;

        return $calls;
    }
}
