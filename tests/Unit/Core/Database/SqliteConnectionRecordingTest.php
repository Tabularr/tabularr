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
}
