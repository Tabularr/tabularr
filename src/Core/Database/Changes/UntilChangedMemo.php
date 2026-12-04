<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

use App\Core\Models\Result;

/**
 * Keeps values this worker read from the main database until a table they read changes, for a
 * read that costs too much to repeat on every page, such as the counts of Metadata Matches.
 *
 * The memo records the statements a read ran and learns from SQLite which tables and columns they
 * read, see {@see ConnectionChangeProbe::readsOf()}. When `app_table_changes` counts the writes to each
 * of them, see {@see \App\Core\Database\Schema\TableChangeCounts}, the value is kept until one of
 * those counts moves or this connection writes, so a commit to any other table, such as a scan's
 * or a task's bookkeeping, leaves it kept. A value that read anything no count covers is kept only
 * until any commit from another connection or any write on this one, as `PRAGMA data_version` and
 * `total_changes()` say. In both cases no write anywhere has to say that it changed the value.
 *
 * A value is kept only when nothing it depends on moved while it was read, because a write that
 * landed during the read may be missing from it. A connection that was opened again loses its TEMP
 * tables, and with them the marker table the memo creates beside its first value, so every kept
 * value is dropped then, even when the new connection's numbers happen to equal the old ones. A
 * value answered from the memo inside the read of another value adds its statements to that read,
 * so the outer value depends on what the inner one read.
 *
 * A failed read is never kept. The entries are bounded by the keys a caller passes, which name a
 * query and its few parameters, never a person's input.
 */
final class UntilChangedMemo
{
    /** The TEMP table whose presence says that the connection is the one the entries were read on. */
    public const string MARKER_TABLE = 'tbr_until_changed_marker';

    /**
     * Each kept value with the marks read after it, the change count of each table it read or
     * null when no count covers what it read, and the statements it ran.
     *
     * @var array<string, array{marks: ConnectionChangeMarks, counts: array<string, int>|null, texts: list<string>, result: Result<mixed>}>
     */
    private array $entries = [];

    /**
     * @param MemoRecounts $recounts The tally of the values a web request counted again, which
     *     the container shares with the web kernel, see {@see MemoRecounts}.
     */
    public function __construct(
        private readonly ConnectionChangeProbe $probe,
        private readonly MemoRecounts $recounts = new MemoRecounts(),
    ) {}

    /**
     * The kept value of `$key` while nothing it read has changed, or else the value `$read` reads
     * now, kept for the next call when nothing it read changed while it was read.
     *
     * @template T
     * @param callable(): Result<T> $read
     * @return Result<T>
     */
    public function remember(string $key, callable $read): Result
    {
        $before = $this->probe->read(self::MARKER_TABLE);
        if ($before !== null && $before->tables === 0) {
            $this->entries = [];
        }
        $counts = $before === null ? null : $this->probe->changeCounts();
        $kept = $this->entries[$key] ?? null;
        if ($before !== null && $kept !== null && self::holds($kept, $before, $counts)) {
            $this->probe->note($kept['texts']);

            /** @var Result<T> */
            return $kept['result'];
        }
        unset($this->entries[$key]);
        $inTransaction = $this->probe->inTransaction();

        $started = hrtime(true);

        /** @var array{0: Result<T>, 1: list<string>} $recorded */
        $recorded = $this->probe->recording($read);
        [$result, $texts] = $recorded;
        $this->recounts->add((hrtime(true) - $started) / 1_000_000);
        if ($result->isFailure() || $before === null || $inTransaction || $this->probe->inTransaction() || !$this->probe->keepMarker(self::MARKER_TABLE)) {
            return $result;
        }
        $reads = $counts === null ? null : $this->probe->readsOf($texts);
        $watched = $reads === null || $counts === null ? null : ConnectionChangeProbe::watchedCounts($reads, $counts);
        $after = $this->probe->read(self::MARKER_TABLE);
        if ($after === null) {
            return $result;
        }
        if ($watched !== null) {
            $now = $this->probe->changeCounts();
            if ($now !== null && ConnectionChangeProbe::unchanged($watched, $now)) {
                $this->entries[$key] = ['marks' => $after, 'counts' => $watched, 'texts' => $texts, 'result' => $result];
            }
        } elseif (!$after->changedSince($before->dataVersion, $before->totalChanges, 1)) {
            $this->entries[$key] = ['marks' => $after, 'counts' => null, 'texts' => $texts, 'result' => $result];
        }

        return $result;
    }

    /**
     * Whether a kept value still holds: no count of a table it read moved, or, for a value no
     * count covers, nothing committed anywhere and this connection wrote nothing. A write of this
     * connection to a table a value read moves that table's count as any other write does, so a
     * write of its own elsewhere, such as a TEMP table a media table view fills, keeps the value.
     *
     * @param array{marks: ConnectionChangeMarks, counts: array<string, int>|null, texts: list<string>, result: Result<mixed>} $kept
     * @param array<string, array{count: int, columns: list<string>|null}>|null $counts
     */
    private static function holds(array $kept, ConnectionChangeMarks $now, ?array $counts): bool
    {
        if ($kept['counts'] === null) {
            return !$now->changedSince($kept['marks']->dataVersion, $kept['marks']->totalChanges, 1);
        }

        return $now->tables === 1
            && $counts !== null
            && ConnectionChangeProbe::unchanged($kept['counts'], $counts);
    }
}
