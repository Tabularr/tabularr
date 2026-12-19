<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R124GroupListItemRows;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R124GroupListItemRows.php
 *
 * An update moves each list of a run's `rename-moves` group into rows of its own, in the order of
 * its items and of the lists, keeps the group's other values, leaves every other group as it was,
 * and a second run of the step changes nothing.
 */
final class R124GroupListItemRowsTest extends TestCase
{
    public function testTheStepMovesTheUndoListsIntoRowsOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($db->exec('CREATE TABLE runtime.job_data_groups (
            id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, group_key TEXT NOT NULL,
            group_label TEXT, data_json TEXT NOT NULL DEFAULT \'{}\', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)'));
        $moves = '{"moves":[{"old_path":"/a/1.mkv","new_path":"/b/1.mkv","item_id":7},{"old_path":"/a/1.srt","new_path":"/b/1.srt","sidecar_of":"/a/1.mkv"}],'
            . '"made_folders":[{"path":"/b"}],"asked_connections":[{"asked":true}],"kept":{"note":"x"},"done":true,"count":2}';
        $stmt = $db->prepare('INSERT INTO runtime.job_data_groups (job_id, group_key, data_json, created_at) VALUES (:job, :key, :data, :at)');
        self::assertNotFalse($stmt);
        foreach ([[5, 'rename-moves', $moves], [6, 'rename-moves', '{}'], [6, 'season-1', '{"bitrates":[1,2]}'], [7, 'rename-moves', 'not json']] as [$job, $key, $data]) {
            $stmt->bindValue(':job', $job, SQLITE3_INTEGER);
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':data', $data, SQLITE3_TEXT);
            $stmt->bindValue(':at', '2026-12-01 10:00:00', SQLITE3_TEXT);
            self::assertNotFalse($stmt->execute());
            $stmt->reset();
        }
        $step = new R124GroupListItemRows();

        self::assertSame(124, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $applied = $step->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
            self::assertTrue($applied->isSuccess(), 'Run ' . $run . ': ' . $applied->getMessage());
        }

        $items = [];
        $result = $db->query('SELECT job_id, group_key, list_key, position, item_json FROM runtime.job_data_group_items ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $items[] = implode(' | ', array_map(static fn(mixed $value): string => (string) $value, $row));
        }
        self::assertSame([
            '5 | rename-moves | moves | 0 | {"old_path":"/a/1.mkv","new_path":"/b/1.mkv","item_id":7}',
            '5 | rename-moves | moves | 1 | {"old_path":"/a/1.srt","new_path":"/b/1.srt","sidecar_of":"/a/1.mkv"}',
            '5 | rename-moves | made_folders | 0 | {"path":"/b"}',
            '5 | rename-moves | asked_connections | 0 | {"asked":true}',
        ], $items);

        $groups = [];
        $result = $db->query('SELECT job_id, group_key, data_json, created_at FROM runtime.job_data_groups ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $groups[] = implode(' | ', array_map(static fn(mixed $value): string => (string) $value, $row));
        }
        self::assertSame([
            '5 | rename-moves | {"kept":{"note":"x"},"done":true,"count":2} | 2026-12-01 10:00:00',
            '6 | rename-moves | {} | 2026-12-01 10:00:00',
            '6 | season-1 | {"bitrates":[1,2]} | 2026-12-01 10:00:00',
            '7 | rename-moves | not json | 2026-12-01 10:00:00',
        ], $groups);
        self::assertSame(2, $db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'index' AND name LIKE 'idx_job_data_group_items_%'"));
        $db->close();
    }
}
