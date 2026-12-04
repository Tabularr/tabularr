<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Confirm;

use App\Core\Database\SqliteConnection;
use App\Web\Confirm\Consequence;
use App\Web\Confirm\RemovedLibraryData;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;

/** The pattern that keeps a confirm true fails in both directions, and sees the writes a statement causes. */
final class AssertsConsequencesTest extends TestCase
{
    use AssertsConsequences;

    public function testAMatchingActionPasses(): void
    {
        self::assertConfirmListsTheWrites([RemovedLibraryData::ReleaseDetails], ['media_file_releases', 'cache_versions.version'], ['cache_versions' => 'a cache version']);
    }

    public function testAWriteNoLineDeclaresFails(): void
    {
        $this->assertFails([RemovedLibraryData::ReleaseDetails], ['media_file_releases', 'media_title_tags'], [], 'media_title_tags');
    }

    public function testADeclaredWriteTheActionNoLongerMakesFails(): void
    {
        $this->assertFails([RemovedLibraryData::ReleaseDetails], ['media_files.deleted_at'], ['media_files' => 'excused'], 'media_file_releases');
    }

    public function testAnExcuseTheActionNoLongerNeedsFails(): void
    {
        $this->assertFails([RemovedLibraryData::ReleaseDetails], ['media_file_releases'], ['cache_versions' => 'a cache version'], 'cache_versions');
    }

    public function testAnActionThatWritesNothingFails(): void
    {
        $this->assertFails([RemovedLibraryData::ReleaseDetails], [], [], 'proves nothing');
    }

    public function testTheRecorderSeesADeleteAnOverwriteATriggerAndACascade(): void
    {
        $db = new SqliteConnection(':memory:');
        foreach ([
            'PRAGMA foreign_keys = ON',
            'CREATE TABLE parent (id INTEGER PRIMARY KEY, name TEXT)',
            'CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parent(id) ON DELETE CASCADE)',
            'CREATE TABLE kept (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parent(id) ON DELETE SET NULL)',
            'CREATE TABLE log (id INTEGER PRIMARY KEY, seen INTEGER)',
            'CREATE TABLE untouched (id INTEGER PRIMARY KEY)',
            'CREATE TRIGGER parent_gone AFTER DELETE ON parent BEGIN UPDATE log SET seen = 1; END',
        ] as $sql) {
            self::assertTrue($db->exec($sql));
        }

        $writes = WriteRecorder::during($db, static function () use ($db): void {
            $db->exec("UPDATE parent SET name = 'x'");
            $db->exec('DELETE FROM parent WHERE id = 1');
            $db->exec('INSERT INTO untouched DEFAULT VALUES');
            $db->querySingle('SELECT COUNT(*) FROM untouched');
        });

        self::assertSame(['child', 'kept.parent_id', 'log.seen', 'parent', 'parent.name'], $writes);
        $db->close();
    }

    /**
     * @param list<Consequence> $consequences
     * @param list<string> $writes
     * @param array<string, string> $unlisted
     */
    private function assertFails(array $consequences, array $writes, array $unlisted, string $named): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($named);

        self::assertConfirmListsTheWrites($consequences, $writes, $unlisted);
    }
}
