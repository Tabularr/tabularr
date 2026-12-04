<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\UpsertChangeGuard;
use PHPUnit\Framework\TestCase;

/** The guarded `DO UPDATE` clause writes an existing row only when a value differs. */
final class UpsertChangeGuardTest extends TestCase
{
    public function testTheClauseAssignsEachColumnStampsTheRowAndComparesEachValue(): void
    {
        self::assertSame(
            'SET title = excluded.title, labels = COALESCE(:labels, t.labels), updated_at = excluded.updated_at'
            . ' WHERE (excluded.title) IS NOT t.title OR (COALESCE(:labels, t.labels)) IS NOT t.labels',
            UpsertChangeGuard::set('t', ['title' => 'excluded.title', 'labels' => 'COALESCE(:labels, t.labels)']),
        );
        self::assertSame(
            'SET a = excluded.a, seen = 1 WHERE (excluded.a) IS NOT t.a',
            UpsertChangeGuard::set('t', ['a' => 'excluded.a'], 'seen = 1'),
        );
        self::assertSame(['a' => 'excluded.a', 'b' => 'excluded.b'], UpsertChangeGuard::incoming(['a', 'b']));
    }

    /**
     * SQLite runs the guarded update only for a differing value, so an identical upsert
     * reports no change and keeps its stamp. NULL to NULL is no change, and NULL to a value is.
     */
    public function testAnIdenticalUpsertWritesNothingAndADifferenceWritesTheRow(): void
    {
        $db = new \SQLite3(':memory:');
        self::assertTrue($db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, title TEXT, note TEXT, updated_at TEXT)'));
        $upsert = static function (?string $title, ?string $note, string $at) use ($db): int {
            $sql = 'INSERT INTO t (id, title, note, updated_at) VALUES (1, :title, :note, :at) ON CONFLICT(id) DO UPDATE '
                . UpsertChangeGuard::set('t', UpsertChangeGuard::incoming(['title', 'note']));
            $stmt = $db->prepare($sql);
            self::assertNotFalse($stmt);
            $stmt->bindValue(':title', $title, $title === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(':note', $note, $note === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(':at', $at, SQLITE3_TEXT);
            self::assertNotFalse($stmt->execute());

            return $db->changes();
        };

        self::assertSame(1, $upsert('Film', null, 'run-1'));
        self::assertSame(0, $upsert('Film', null, 'run-2'));
        self::assertSame('run-1', $db->querySingle('SELECT updated_at FROM t'));
        self::assertSame(1, $upsert('Film', 'A note', 'run-3'));
        self::assertSame(1, $upsert('Renamed', 'A note', 'run-4'));
        self::assertSame(['title' => 'Renamed', 'note' => 'A note', 'updated_at' => 'run-4'], $db->querySingle('SELECT title, note, updated_at FROM t', true));
    }

    /**
     * A further condition gates the update as a whole. With it false a stored row is left
     * as it is whatever differs, and a new row is still inserted.
     */
    public function testAFalseConditionHoldsAStoredRowAndStillInsertsANewOne(): void
    {
        $db = new \SQLite3(':memory:');
        self::assertTrue($db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, title TEXT, updated_at TEXT)'));
        $upsert = static function (int $id, string $title, bool $updates, string $at) use ($db): int {
            $sql = 'INSERT INTO t (id, title, updated_at) VALUES (:id, :title, :at) ON CONFLICT(id) DO UPDATE '
                . UpsertChangeGuard::set('t', UpsertChangeGuard::incoming(['title']), onlyWhen: ':updates = 1');
            $stmt = $db->prepare($sql);
            self::assertNotFalse($stmt);
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':title', $title, SQLITE3_TEXT);
            $stmt->bindValue(':updates', $updates ? 1 : 0, SQLITE3_INTEGER);
            $stmt->bindValue(':at', $at, SQLITE3_TEXT);
            self::assertNotFalse($stmt->execute());

            return $db->changes();
        };

        self::assertSame(1, $upsert(1, 'Film', false, 'run-1'));
        self::assertSame(0, $upsert(1, 'Renamed', false, 'run-2'));
        self::assertSame(['title' => 'Film', 'updated_at' => 'run-1'], $db->querySingle('SELECT title, updated_at FROM t', true));
        self::assertSame(1, $upsert(1, 'Renamed', true, 'run-3'));
        self::assertSame(['title' => 'Renamed', 'updated_at' => 'run-3'], $db->querySingle('SELECT title, updated_at FROM t', true));
    }
}
