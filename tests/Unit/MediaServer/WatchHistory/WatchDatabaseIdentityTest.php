<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\MediaServer\WatchHistory\WatchDatabaseIdentity;
use App\MediaServer\WatchHistory\WatchHistorySave;
use Tests\Support\WatchHistoryDatabaseTest;

/**
 * Whether the library database is still the one a watch history save was made from, against the
 * real schema. The series of the harness has five items, 101 to 301.
 */
final class WatchDatabaseIdentityTest extends WatchHistoryDatabaseTest
{
    public function testTheSameDatabaseMatchesAndANewOneDoesNot(): void
    {
        $saved = $this->current();

        self::assertTrue($this->holds($saved));
        $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES (1, 'media', '2026-11-25 08:00:00', '2026-11-25 08:00:00')");
        self::assertTrue($this->holds($saved), 'A database that grew since is the same one.');
        $this->installation = 'fedcba9876543210';
        self::assertFalse($this->holds($saved));
        self::assertFalse($this->holds(null), 'A save that names no database matches none.');
    }

    public function testAnItemNumberedAgainAtAnotherTimeIsAnotherDatabase(): void
    {
        $saved = $this->current();
        $this->exec("UPDATE media_items SET created_at = '2026-11-25 08:00:00' WHERE id = 301");

        self::assertFalse($this->holds($saved));
    }

    public function testADatabaseThatHasNotNumberedThatFarIsAnOlderOne(): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (400, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $saved = $this->current();
        $this->exec('DELETE FROM media_items WHERE id = 400');
        $this->exec("UPDATE sqlite_sequence SET seq = 301 WHERE name = 'media_items'");

        self::assertFalse($this->holds($saved));
    }

    public function testOnePurgedItemLeavesTheMatchAndNoneOfThemLeftEndsIt(): void
    {
        $saved = $this->current();
        self::assertSame([301, 202, 201, 102, 101], array_keys($saved->items));

        $this->deleteItems([301]);
        self::assertTrue($this->holds($saved), 'A purge of the newest item leaves the others.');

        // A backup restored through Tabularr numbers past the replaced database, and holds none of these items.
        $this->deleteItems([202, 201, 102, 101]);
        self::assertFalse($this->holds($saved));
    }

    public function testASaveKeepsItsDatabaseThroughItsManifest(): void
    {
        $save = new WatchHistorySave('', 'plex-1', 'Plex', 'plex', 1, 1, 'Test', [], [], [], [], [], database: $this->current());

        $read = WatchHistorySave::fromArray('watch-history-20261124-120000', $save->toArray(), 0);

        self::assertEquals($save->database, $read?->database);
        self::assertNull(WatchHistorySave::fromArray('watch-history-20261124-120000', ['database' => null] + $save->toArray(), 0)?->database);
    }

    private function current(): WatchDatabaseIdentity
    {
        $current = $this->databases()->current();
        self::assertTrue($current->isSuccess(), $current->getMessage());

        return $current->getValue();
    }

    private function holds(?WatchDatabaseIdentity $saved): bool
    {
        $holds = $this->databases()->holds($saved);
        self::assertTrue($holds->isSuccess(), $holds->getMessage());

        return $holds->getValue();
    }

    /** @param list<int> $ids */
    private function deleteItems(array $ids): void
    {
        $in = implode(', ', $ids);
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("DELETE FROM media_entry_items WHERE media_item_id IN ($in)");
        $this->exec("DELETE FROM media_files WHERE media_item_id IN ($in)");
        $this->exec("DELETE FROM media_items WHERE id IN ($in)");
    }
}
