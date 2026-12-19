<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory\PutBack;

use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A title folder renamed whole takes every file in it to the new folder, so the ledger takes it as
 * the rename of each file the server listed under the folder when the history was saved.
 */
#[CoversClass(WatchPutBackLedger::class)]
final class WatchPutBackLedgerFolderTest extends TestCase
{
    private string $directory;

    private string $root;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/ledger-folder-' . bin2hex(random_bytes(4));
        $this->directory = $this->root . '/owed';
        mkdir($this->directory, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEachFileTheServerListedUnderTheFolderMovesWithIt(): void
    {
        $ledger = $this->ledger();
        $ledger->saved('plex-1', 'save-1', [$this->root . '/Show/Season 01/S01E01.mkv', $this->root . '/Show/Season 01/S01E02.mkv', $this->root . '/Other/S01E01.mkv']);
        $ledger->movingFolder($this->root . '/Show', $this->root . '/Show (2002)');
        mkdir($this->root . '/Show (2002)');

        $part = $ledger->contents()->parts[0];

        self::assertSame([
            [$this->root . '/Show/Season 01/S01E01.mkv', $this->root . '/Show (2002)/Season 01/S01E01.mkv'],
            [$this->root . '/Show/Season 01/S01E02.mkv', $this->root . '/Show (2002)/Season 01/S01E02.mkv'],
        ], $part->moves);
        self::assertSame([$this->root . '/Show (2002)/Season 01/S01E01.mkv', $this->root . '/Show (2002)/Season 01/S01E02.mkv', $this->root . '/Other/S01E01.mkv'], $part->expected());
        self::assertSame([$this->root . '/Show/Season 01/S01E01.mkv', $this->root . '/Show/Season 01/S01E02.mkv'], $part->left());
        self::assertTrue($part->owes());
    }

    public function testAFolderRenameThatDidNotHappenMovesNothing(): void
    {
        $ledger = $this->ledger();
        $ledger->saved('plex-1', 'save-1', [$this->root . '/Show/S01E01.mkv']);
        $ledger->movingFolder($this->root . '/Show', $this->root . '/Show (2002)');
        mkdir($this->root . '/Show (2002)');
        $ledger->stayed();

        self::assertFalse($ledger->contents()->parts[0]->owes());
    }

    /** The process may end between the line and the rename, and a folder that is not at its new path did not move. */
    public function testAFolderNotAtItsNewPathDidNotMove(): void
    {
        $ledger = $this->ledger();
        $ledger->saved('plex-1', 'save-1', [$this->root . '/Show/S01E01.mkv']);
        $ledger->movingFolder($this->root . '/Show', $this->root . '/Show (2002)');

        self::assertFalse($ledger->contents()->parts[0]->owes());
    }

    /** A file renamed in the folder before the folder moves is taken along at its new name. */
    public function testAFileRenamedBeforeTheFolderMovedGoesAlongUnderItsNewName(): void
    {
        $ledger = $this->ledger();
        $ledger->saved('plex-1', 'save-1', [$this->root . '/Show/S01E01.mkv']);
        mkdir($this->root . '/Show (2002)');
        $ledger->moving($this->root . '/Show/S01E01.mkv', $this->root . '/Show/S01E02.mkv');
        $ledger->movingFolder($this->root . '/Show', $this->root . '/Show (2002)');

        self::assertSame([$this->root . '/Show (2002)/S01E02.mkv'], $ledger->contents()->parts[0]->expected());
    }

    private function ledger(): WatchPutBackLedger
    {
        $ledger = (new WatchPutBackLedgers($this->directory, new SpyLogger()))->start();
        self::assertNotNull($ledger);

        return $ledger;
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->remove($path . '/' . $name);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
