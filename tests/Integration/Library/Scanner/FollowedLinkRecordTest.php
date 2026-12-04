<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Scanner\FollowedLinkRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of the linked folders a scan entered, which a scan replaces per walked folder.
 * It runs against the attached runtime schema, because the table a fresh install creates is
 * half of what it proves.
 */
final class FollowedLinkRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('followed-links');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $runtime->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** A scan replaces the rows under the folders it walked and leaves every other row. */
    public function testAScanReplacesOnlyTheRowsUnderTheFoldersItWalked(): void
    {
        $record = $this->record();
        self::assertSame(3, $record->replaceUnder(['/media'], [
            '/media/tv/Removed' => '/outside/Removed',
            '/media/tv/Kept'    => '/outside/Kept',
            '/media/movies/Elsewhere' => '/outside/Elsewhere',
        ])->getValue());

        $changes = $record->replaceUnder(['/media/tv'], [
            '/media/tv/Kept' => '/outside/Kept',
            '/media/tv/New'  => '/outside/New',
        ]);

        self::assertSame(2, $changes->getValue());
        self::assertSame([
            '/media/movies/Elsewhere' => '/outside/Elsewhere',
            '/media/tv/Kept'          => '/outside/Kept',
            '/media/tv/New'           => '/outside/New',
        ], $this->rows());
    }

    /** A link pointed at another folder is rewritten, and an unchanged scan writes nothing. */
    public function testAMovedTargetIsRewrittenAndAnUnchangedScanWritesNothing(): void
    {
        $record = $this->record();
        self::assertSame(1, $record->replaceUnder(['/media'], ['/media/tv/Show' => '/outside/Old'])->getValue());

        self::assertSame(1, $record->replaceUnder(['/media'], ['/media/tv/Show' => '/outside/New'])->getValue());
        self::assertSame(0, $record->replaceUnder(['/media'], ['/media/tv/Show' => '/outside/New'])->getValue());
        self::assertSame(['/media/tv/Show' => '/outside/New'], $this->rows());
    }

    /** A scan of the link itself replaces its own row, because a folder is within itself. */
    public function testAScanOfTheLinkItselfReplacesItsRow(): void
    {
        $record = $this->record();
        self::assertSame(1, $record->replaceUnder(['/media'], ['/media/tv/Show' => '/outside/Show'])->getValue());

        self::assertSame(1, $record->replaceUnder(['/media/tv/Show'], [])->getValue());
        self::assertSame([], $this->rows());
    }

    /** A run that walked no folder, such as one scoped to files, changes nothing. */
    public function testARunWithNoWalkedFolderChangesNothing(): void
    {
        $record = $this->record();
        self::assertSame(1, $record->replaceUnder(['/media'], ['/media/tv/Show' => '/outside/Show'])->getValue());

        self::assertSame(0, $record->replaceUnder([], [])->getValue());
        self::assertSame(['/media/tv/Show' => '/outside/Show'], $this->rows());
    }

    /**
     * A link the run could not open keeps its row, and so does a link below a folder it could
     * not open, so the watcher adds it back when its target returns.
     */
    public function testALinkTheRunCouldNotOpenKeepsItsRow(): void
    {
        $record = $this->record();
        self::assertSame(3, $record->replaceUnder(['/media'], [
            '/media/tv/Dangling'         => '/outside/Dangling',
            '/media/tv/Locked/Show/Link' => '/outside/Behind',
            '/media/tv/Removed'          => '/outside/Removed',
        ])->getValue());

        $changes = $record->replaceUnder(['/media'], [], ['/media/tv/Dangling', '/media/tv/Locked']);

        self::assertSame(1, $changes->getValue());
        self::assertSame([
            '/media/tv/Dangling'         => '/outside/Dangling',
            '/media/tv/Locked/Show/Link' => '/outside/Behind',
        ], $this->rows());
    }

    /**
     * A link the app renamed moves its row and the rows of the links below it to the new name,
     * keeping each target, and leaves a sibling whose name only starts the same.
     */
    public function testARenamedLinkMovesItsRowAndTheRowsBelowIt(): void
    {
        $record = $this->record();
        self::assertSame(3, $record->replaceUnder(['/media'], [
            '/media/tv/Show'          => '/outside/Show',
            '/media/tv/Show/Season 1' => '/elsewhere/Season 1',
            '/media/tv/Show 2'        => '/outside/Show 2',
        ])->getValue());

        self::assertSame(2, $record->renameLink('/media/tv/Show', '/media/tv/Show Renamed')->getValue());

        self::assertSame([
            '/media/tv/Show 2'                => '/outside/Show 2',
            '/media/tv/Show Renamed'          => '/outside/Show',
            '/media/tv/Show Renamed/Season 1' => '/elsewhere/Season 1',
        ], $this->rows());
        self::assertSame(0, $record->renameLink('/media/tv/Gone', '/media/tv/Other')->getValue());
    }

    /** The watcher reads the links under its watched paths, in path order. */
    public function testTheLinksUnderTheWatchedPathsAreReadInPathOrder(): void
    {
        $record = $this->record();
        self::assertSame(4, $record->replaceUnder(['/media'], [
            '/media/tv/Zed'        => '/outside/Zed',
            '/media/tv/Alpha'      => '/outside/Alpha',
            '/media/movies/Film'   => '/outside/Film',
            '/media/tv-other/Show' => '/outside/Show',
        ])->getValue());

        self::assertSame(['/media/tv/Alpha', '/media/tv/Zed'], $record->linksUnder(['/media/tv'])->getValue());
        self::assertSame(
            ['/media/movies/Film', '/media/tv/Alpha', '/media/tv/Zed'],
            $record->linksUnder(['/media/tv', '/media/movies'])->getValue(),
        );
        self::assertSame([], $record->linksUnder([])->getValue());
    }

    /** @return array<string, string> */
    private function rows(): array
    {
        $rows = [];
        $result = $this->mainDatabase()->getDb()->query('SELECT link_path, target_path FROM "runtime"."scan_followed_links" ORDER BY link_path');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::string($row['link_path'] ?? null)] = RowCast::string($row['target_path'] ?? null);
        }

        return $rows;
    }

    private function record(): FollowedLinkRecord
    {
        return new FollowedLinkRecord(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }
}
