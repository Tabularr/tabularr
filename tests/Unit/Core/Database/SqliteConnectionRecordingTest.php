<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/SqliteConnection.php
 *
 * A recording returns the text of each statement the work ran on the connection, by any of its
 * ways to run one, each text once, and a recording inside another adds what it saw to the outer.
 * The connection also counts the statements that may write, by any of its ways to run one.
 */
final class SqliteConnectionRecordingTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('CREATE TABLE t (n INTEGER)'));
    }

    public function testEveryWayToRunAStatementIsRecordedOnce(): void
    {
        $prepared = $this->db->prepare('SELECT COUNT(*) FROM t');
        self::assertNotFalse($prepared);

        [$value, $texts] = $this->db->recordingStatements(function () use ($prepared): int {
            self::assertTrue($this->db->exec('INSERT INTO t (n) VALUES (1)'));
            self::assertNotFalse($this->db->query('SELECT n FROM t'));
            self::assertNotFalse($prepared->execute());
            self::assertNotFalse($prepared->execute());

            return (int) $this->db->querySingle('SELECT MAX(n) FROM t');
        });

        self::assertSame(1, $value);
        self::assertSame(['INSERT INTO t (n) VALUES (1)', 'SELECT n FROM t', 'SELECT COUNT(*) FROM t', 'SELECT MAX(n) FROM t'], $texts);
    }

    public function testNothingIsRecordedOutsideARecording(): void
    {
        self::assertTrue($this->db->exec('SELECT 1'));
        $this->db->noteStatements(['SELECT 2']);

        [, $texts] = $this->db->recordingStatements(static fn(): null => null);

        self::assertSame([], $texts);
    }

    public function testAnInnerRecordingAddsWhatItSawToTheOuterOne(): void
    {
        [$inner, $outer] = $this->db->recordingStatements(function (): array {
            self::assertTrue($this->db->exec('SELECT 1'));
            [, $inner] = $this->db->recordingStatements(function (): null {
                self::assertTrue($this->db->exec('SELECT 2'));
                $this->db->noteStatements(['SELECT 3']);

                return null;
            });

            return $inner;
        });

        self::assertSame(['SELECT 2', 'SELECT 3'], $inner);
        self::assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], $outer);
    }

    /**
     * A statement that may write moves {@see SqliteConnection::writesRun()} each time it runs, by
     * any way to run one, and a read or the control of a transaction leaves it, so a caller that
     * keeps what it read learns without a statement that this connection may have written since.
     */
    public function testEveryRunOfAStatementThatMayWriteIsCounted(): void
    {
        $insert = $this->db->prepare('INSERT INTO t (n) VALUES (1)');
        $select = $this->db->prepare('SELECT COUNT(*) FROM t');
        self::assertNotFalse($insert);
        self::assertNotFalse($select);
        $start = $this->db->writesRun();

        self::assertTrue($this->db->exec('BEGIN'));
        self::assertNotFalse($select->execute());
        self::assertNotFalse($this->db->query('SELECT n FROM t'));
        self::assertNotFalse($this->db->querySingle('SELECT MAX(n) FROM t'));
        self::assertTrue($this->db->exec('COMMIT'));
        self::assertSame($start, $this->db->writesRun(), 'Reads and the control of a transaction write nothing.');

        self::assertNotFalse($insert->execute());
        self::assertNotFalse($insert->execute());
        self::assertSame($start + 2, $this->db->writesRun(), 'Each run of a prepared write is counted.');
        self::assertTrue($this->db->exec('UPDATE t SET n = 2'));
        self::assertNotFalse($this->db->query('DELETE FROM t WHERE n = 3'));
        self::assertNotFalse($this->db->querySingle('INSERT INTO t (n) VALUES (4) RETURNING n'));
        self::assertTrue($this->db->exec('CREATE TABLE u (n INTEGER)'));
        self::assertSame($start + 6, $this->db->writesRun(), 'A write by exec(), query(), or querySingle(), a schema change included, is counted.');
    }

    /** A connection opened again counts as a write, because what was read on the one before tells nothing of it. */
    public function testOpeningAgainCountsAsAWrite(): void
    {
        $start = $this->db->writesRun();
        self::assertTrue($this->db->close());
        $this->db->open(':memory:');

        self::assertSame($start + 1, $this->db->writesRun());
    }
}
