<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\Cast;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\Scanner\ScanState;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * What a scan cleans up after files that went missing with their folder, over a real database
 * and real files.
 *
 * A scan of every library names no folder, so it cleans up the folders its walk found a file in.
 * A folder that is gone has none, and the missing files' own folders stand in for it.
 */
final class FullScanCleanupTest extends ControllerDatabaseTest
{
    private string $other = '';

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->other . '/Kept', 0777, true);
        // Three files on disk, and a folder of two that is gone with a file in a subfolder.
        $this->file(20, 2, 'Here', $this->libraryPath . '/Here/a.mkv');
        $this->file(21, 2, 'Here', $this->libraryPath . '/Here/b.mkv');
        $this->file(30, 3, 'Gone', $this->libraryPath . '/Gone/a.mkv', onDisk: false);
        $this->file(31, 3, 'Gone', $this->libraryPath . '/Gone/Season 01/b.mkv', onDisk: false);
        // The other library holds a file, and one an earlier scan marked missing.
        $this->file(40, 4, 'Kept', $this->other . '/Kept/a.mkv');
        $this->file(50, 5, 'Past', $this->other . '/Past/a.mkv', onDisk: false);
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00', deleted_reason = 'missing' WHERE id IN (2, 50)");
        $this->db->exec('DELETE FROM media_files WHERE id = 3');
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function definitionOverrides(): array
    {
        $this->other = $this->root . '/Other';

        return [LibraryRegistry::class => FixedLibraryRegistry::of([
            new Library('library', 'Library', '', [new LibraryPath($this->libraryPath, 'series', 1, null, false)]),
            new Library('other', 'Other', '', [new LibraryPath($this->other, 'series', 1, null, false)]),
        ])];
    }

    /** @return iterable<string, array{bool}> whether the scan names the library */
    public static function scans(): iterable
    {
        yield 'a scan of that library' => [true];
        yield 'a scan of every library' => [false];
    }

    #[DataProvider('scans')]
    public function testAGoneFoldersFilesLoseTheirRegenerableData(bool $named): void
    {
        $identity = $this->identity();

        $state = $this->scan($named ? [$this->libraryPath] : []);

        self::assertSame(2, $state->stats()->getMissing());
        self::assertSame([30, 31], $this->ids("SELECT id FROM media_files WHERE deleted_at IS NOT NULL AND deleted_reason = 'missing' AND id NOT IN (2, 50)"));
        // The other library's earlier missing file keeps its data, as in a scan of this one.
        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'media_file_releases'] as $table) {
            self::assertSame([20, 21, 40, 50], array_values(array_diff($this->ids('SELECT media_file_id FROM ' . $table), [1])), $table);
        }
        self::assertSame($identity, $this->identity(), 'No title, volume, entry, item, or file row is deleted.');
    }

    /**
     * A file missing from a library's own folder reaches that library's earlier rows and no
     * other's, as a scan of it does.
     */
    #[DataProvider('scans')]
    public function testAFileMissingFromTheLibraryFolderItselfStaysInsideTheLibrary(bool $named): void
    {
        $this->file(22, 2, 'Here', $this->libraryPath . '/Earlier/a.mkv', onDisk: false);
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00', deleted_reason = 'missing' WHERE id = 22");
        $this->file(32, 3, 'Gone', $this->libraryPath . '/loose.mkv', onDisk: false);
        $this->file(23, 2, 'Here', $this->libraryPath . '/Here/c.mkv');

        $this->scan($named ? [$this->libraryPath] : []);

        self::assertSame([20, 21, 23, 40, 50], $this->ids('SELECT media_file_id FROM media_file_releases'));
    }

    /** A row an earlier scan marked missing keeps its data while no file goes missing from its folder. */
    public function testAFullScanLeavesTheOtherFoldersEarlierRowsAlone(): void
    {
        $this->file(22, 2, 'Here', $this->libraryPath . '/Earlier/a.mkv', onDisk: false);
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00', deleted_reason = 'missing' WHERE id = 22");

        $this->scan([]);

        self::assertSame([20, 21, 22, 40, 50], $this->ids('SELECT media_file_id FROM media_file_releases'));
    }

    /**
     * Sonarr and Radarr put an upgrade beside the old file under another name and remove the old one.
     * Its MediaInfo is kept as it is for an upgrade under the same name, so its tracks can be told
     * apart from those of the new file. A file with no other video in its place keeps none.
     */
    public function testAFileAnUpgradeTookThePlaceOfKeepsItsMediaInfo(): void
    {
        $this->file(24, 2, 'Here', $this->libraryPath . '/Here/d 720p.mkv', onDisk: false);
        $this->file(25, 2, 'Here', $this->libraryPath . '/Here/d 1080p.mkv');
        $this->file(26, 2, 'Here', $this->libraryPath . '/Here/e.mkv', onDisk: false);
        $this->file(27, 2, 'Here', $this->libraryPath . '/Here/e.en.srt');
        $this->file(28, 2, 'Here', $this->libraryPath . '/Here/f 720p.mkv', onDisk: false);
        $this->file(29, 2, 'Here', $this->libraryPath . '/Here/f 480p.mkv');
        foreach ([24 => 70, 25 => 70, 26 => 71, 27 => 71, 28 => 72, 29 => 72] as $file => $item) {
            if ($this->ids('SELECT id FROM media_items WHERE id = ' . $item) === []) {
                $this->insert('media_items', ['id' => $item, 'media_title_id' => 2, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
            }
            $this->db->exec('UPDATE media_files SET media_item_id = ' . $item . ' WHERE id = ' . $file);
        }
        $this->db->exec("UPDATE media_files SET created_at = datetime('now') WHERE id IN (25, 27)");
        $this->db->exec("UPDATE media_files SET created_at = datetime('now', '-30 days') WHERE id = 29");
        $this->db->exec('UPDATE mediainfo_general_tracks SET source_size = (SELECT file_size FROM media_files WHERE id = media_file_id), source_mtime = (SELECT file_mtime FROM media_files WHERE id = media_file_id)');

        $this->scan([$this->libraryPath]);

        self::assertSame([24], $this->ids('SELECT media_file_id FROM media_file_snapshots'));
        self::assertSame([], $this->ids('SELECT media_file_id FROM mediainfo_general_tracks WHERE media_file_id IN (24, 26, 28)'));
    }

    /** A library whose share dropped lists nothing, so its rows stay live and keep their data. */
    public function testALibraryWhoseMountDroppedIsLeftAlone(): void
    {
        unlink($this->other . '/Kept/a.mkv');
        rmdir($this->other . '/Kept');
        $this->file(41, 4, 'Kept', $this->other . '/Kept/Season 01/b.mkv', onDisk: false);
        $identity = $this->identity();

        $state = $this->scan([]);

        self::assertSame([$this->other], $state->stats()->getRootsLostDuringScan());
        self::assertSame([40, 41], $this->ids('SELECT id FROM media_files WHERE deleted_at IS NULL AND id IN (40, 41)'));
        self::assertSame([20, 21, 40, 41, 50], $this->ids('SELECT media_file_id FROM media_file_releases'));
        self::assertSame($identity, $this->identity());
    }

    /** A scan the Bulk Delete Guard stops marks nothing missing and cleans up nothing. */
    public function testAScanTheGuardStopsCleansUpNothing(): void
    {
        foreach (range(60, 69) as $id) {
            $this->file($id, 3, 'Gone', $this->libraryPath . '/Gone/' . $id . '.mkv', onDisk: false);
        }
        $before = $this->ids('SELECT media_file_id FROM media_file_releases');

        $state = $this->scan([]);

        self::assertSame([0, 12], [$state->stats()->getMissing(), $state->stats()->getRefusedMissing()]);
        self::assertSame($before, $this->ids('SELECT media_file_id FROM media_file_releases'));
    }

    /** @param list<string> $directories none for every library */
    private function scan(array $directories): ScanState
    {
        self::assertTrue($this->service(BulkDeletionGuard::class)->isEnabled());
        [$state] = $this->service(ScannedFilePipeline::class)->reconcile(
            new NullRowUpdatePublisher(),
            $this->service(ScanProgressReporterFactory::class)->inert(),
            new ScanScope($directories),
            start: ScanStart::Person,
        );

        return $state;
    }

    private function file(int $id, int $titleId, string $title, string $path, bool $onDisk = true): void
    {
        if ((int) Cast::toInt($this->db->querySingle('SELECT COUNT(*) FROM media_titles WHERE id = ' . $titleId)) === 0) {
            $this->seedTitle($titleId, $title, dirname($path), ['kind' => 'series']);
        }
        $this->seedFile($id, $titleId, $path);
        $this->seedGeneral($id, 'Matroska', 120.0);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'stream_order' => 0, 'format' => 'AVC']);
        $this->insert('media_file_releases', ['media_file_id' => $id, 'parsed_from' => basename($path), 'parser_version' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->db->exec('UPDATE media_files SET library_id = 1 WHERE id = ' . $id);
        if (!$onDisk) {
            return;
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'fixture');
        touch($path, 1);
    }

    /** @return list<list<int>> the rows of each identity table and of the files */
    private function identity(): array
    {
        return array_map(
            fn(string $table): array => $this->ids('SELECT id FROM ' . $table),
            ['media_titles', 'media_volumes', 'media_entries', 'media_items', 'media_files'],
        );
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        $ids = [];
        $rows = $this->db->query($sql);
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            $ids[] = Cast::toInt($row[0]);
        }
        sort($ids);

        return $ids;
    }
}
