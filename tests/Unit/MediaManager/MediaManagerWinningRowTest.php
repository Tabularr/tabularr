<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Database\SqliteConnection;
use App\MediaManager\MediaManagerWinningRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the SQL text and the connection-scoped winner for each media manager satellite grain. */
final class MediaManagerWinningRowTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string|null}> */
    public static function satelliteCases(): iterable
    {
        foreach (['title' => ['titles', 'media_title_id'], 'volume' => ['volumes', 'media_volume_id'], 'entry' => ['entries', 'media_entry_id']] as $grain => [$suffix, $column]) {
            foreach ([null, ':wanted_connection'] as $placeholder) {
                yield $grain . ($placeholder === null ? ' unscoped' : ' scoped') => [$grain . 'WinningIdSubquery', 'mediamanager_' . $suffix, $column, $placeholder];
            }
        }
    }

    /** @param 'titleWinningIdSubquery'|'volumeWinningIdSubquery'|'entryWinningIdSubquery' $method */
    #[DataProvider('satelliteCases')]
    public function testStaticSqlPreservesTheAliasCorrelationAndPlaceholder(string $method, string $table, string $column, ?string $placeholder): void
    {
        $filter = $placeholder === null ? '' : ' AND s.connection_id = :wanted_connection';
        $inUse = ' AND +s.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL)';
        self::assertSame(
            '(SELECT s.id FROM ' . $table . ' s WHERE s.' . $column . ' = c.id' . $filter . $inUse . ' ORDER BY s.connection_id LIMIT 1)',
            MediaManagerWinningRow::$method('c.id', $placeholder),
        );
        self::assertSame(
            '(SELECT s.id FROM ' . $table . ' s WHERE s.' . $column . ' = c.id' . $filter . ' ORDER BY s.connection_id LIMIT 1)',
            MediaManagerWinningRow::$method('c.id', $placeholder, everyConnection: true),
        );
    }

    /** @param 'titleWinningIdSubquery'|'volumeWinningIdSubquery'|'entryWinningIdSubquery' $method */
    #[DataProvider('satelliteCases')]
    public function testLowestConnectionWinsUnlessTheCallerRestrictsIt(string $method, string $table, string $column, ?string $placeholder): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY, ' . $column . ' INTEGER NOT NULL, connection_id INTEGER NOT NULL, UNIQUE(' . $column . ', connection_id))');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        $db->exec('INSERT INTO connections (id) VALUES (1), (2), (5)');
        $insert = $db->prepare('INSERT INTO ' . $table . ' (id, ' . $column . ', connection_id) VALUES (:id, :canonical, :connection)');
        self::assertNotFalse($insert);
        foreach ([[10, 7, 5], [20, 7, 2], [1, 8, 1]] as [$id, $canonical, $connection]) {
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':canonical', $canonical, SQLITE3_INTEGER);
            $insert->bindValue(':connection', $connection, SQLITE3_INTEGER);
            $result = $insert->execute();
            self::assertNotFalse($result);
            $result->finalize();
        }
        $stmt = $db->prepare('SELECT ' . MediaManagerWinningRow::$method('c.id', $placeholder) . ' AS winner FROM (SELECT :canonical AS id) c');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':canonical', 7, SQLITE3_INTEGER);
        if ($placeholder !== null) {
            $stmt->bindValue($placeholder, 5, SQLITE3_INTEGER);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        self::assertSame(['winner' => $placeholder === null ? 20 : 10], $result->fetchArray(SQLITE3_ASSOC));
        $result->finalize();
        $stmt->bindValue(':canonical', 9, SQLITE3_INTEGER);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        self::assertSame(['winner' => null], $result->fetchArray(SQLITE3_ASSOC));
        $result->finalize();
        if ($placeholder !== null) {
            $stmt->bindValue(':canonical', 7, SQLITE3_INTEGER);
            $stmt->bindValue($placeholder, 99, SQLITE3_INTEGER);
            $result = $stmt->execute();
            self::assertNotFalse($result);
            self::assertSame(['winner' => null], $result->fetchArray(SQLITE3_ASSOC));
            $result->finalize();
        }
        // A connection that is off never wins, so the next connection in use does.
        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $stmt->bindValue(':canonical', 7, SQLITE3_INTEGER);
        if ($placeholder !== null) {
            $stmt->bindValue($placeholder, 5, SQLITE3_INTEGER);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        self::assertSame(['winner' => 10], $result->fetchArray(SQLITE3_ASSOC));
        $result->finalize();
        $stmt->close();
        $insert->close();
        $db->close();
    }
}
