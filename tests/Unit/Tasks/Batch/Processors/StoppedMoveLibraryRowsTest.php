<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\ReturnedTitle;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\Services\ReturningFiles;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\Tasks\Batch\Processors\RenumberedFilesFollowUp;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The library row of a file a stopped run moved follows it to its new path when the next run
 * finds it there, keeping its item and its MediaInfo as a rename the library scan finds keeps
 * them, so the next scan counts nothing as missing. A row already at the new path whose file is
 * gone is set aside as missing first. A file whose bytes changed, a file the library does not
 * list, and a file the library lists at its new path already are left to the scan.
 */
final class StoppedMoveLibraryRowsTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const int MTIME = 1_700_000_000;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = PathNormalizer::normalize($this->createTemporaryDirectory('stopped-move-rows'));
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    }

    public function testTheRowOfAVideoFollowsItWithItsItemAndItsMediaInfo(): void
    {
        $old = $this->folder . '/Show - S01E01 Old.mkv';
        $new = $this->folder . '/Show - S01E01 New.mkv';
        $id = $this->seedFile($old, 'video');
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration) VALUES ($id, " . self::MTIME . ", 5, 'Matroska', 1421.0)");
        $this->moveOnDisk($old, $new);

        $fact = $this->libraryRows()->follow($old, $new);

        self::assertSame([['id' => $id, 'deleted_reason' => 'renamed']], $this->rows("SELECT id, deleted_reason FROM media_files WHERE file_path = '" . \SQLite3::escapeString($old) . "'"));
        $live = $this->rows("SELECT id, media_item_id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($new) . "'");
        self::assertCount(1, $live);
        self::assertEquals(\App\Tasks\Batch\Results\MediaMutationFact::renamed($id, RowCast::int($live[0]['id'])), $fact, 'It gives the change an open Media Table takes.');
        self::assertSame(10, $live[0]['media_item_id'], 'the video keeps its item');
        self::assertSame([['format' => 'Matroska']], $this->rows('SELECT format FROM mediainfo_general_tracks WHERE media_file_id = ' . RowCast::int($live[0]['id'])), 'the MediaInfo of unchanged bytes follows');
    }

    public function testAFileWhoseBytesChangedIsLeftToTheScan(): void
    {
        $old = $this->folder . '/Show - S01E01.mkv';
        $new = $this->folder . '/Show - S01E01 [CMv1].mkv';
        $this->seedFile($old, 'video');
        unlink($old);
        file_put_contents($new, 'a new version of the video');

        self::assertNull($this->libraryRows()->follow($old, $new));
        self::assertSame([], $this->rows("SELECT id FROM media_files WHERE file_path = '" . \SQLite3::escapeString($new) . "'"));
    }

    public function testAFileTheLibraryDoesNotListOrListsAtItsNewPathIsLeftAlone(): void
    {
        $untracked = $this->folder . '/Show - S01E01 Old.en.srt';
        file_put_contents($this->folder . '/Show - S01E01 New.en.srt', 'subtitle');
        $old = $this->folder . '/Show - S01E02 Old.mkv';
        $new = $this->folder . '/Show - S01E02 New.mkv';
        $this->seedFile($old, 'video');
        $this->moveOnDisk($old, $new);
        $this->seedFile($new, null);

        self::assertNull($this->libraryRows()->follow($untracked, $this->folder . '/Show - S01E01 New.en.srt'));
        self::assertNull($this->libraryRows()->follow($old, $new));
        self::assertSame(2, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
    }

    /**
     * Files that traded names each take the other's path, so every row is found at its old path before
     * the first one moves, and each live row ends at its file's new path with that file's size.
     */
    public function testTheRowsOfFilesThatTradedNamesEachFollowTheirFile(): void
    {
        $one = $this->folder . '/Show - S01E01.mkv';
        $two = $this->folder . '/Show - S01E02.mkv';
        $oneId = $this->seedFile($one, 'video one');
        $twoId = $this->seedFile($two, 'the video of two');
        $this->moveOnDisk($one, $one . '.aside');
        $this->moveOnDisk($two, $one);
        $this->moveOnDisk($one . '.aside', $two);

        $facts = $this->libraryRows()->followAll([$one => $two, $two => $one]);

        self::assertCount(2, $facts);
        self::assertSame(['renamed', 'renamed'], array_column($this->rows("SELECT deleted_reason FROM media_files WHERE id IN ($oneId, $twoId) ORDER BY id"), 'deleted_reason'));
        self::assertSame(
            [['file_path' => $one, 'file_size' => strlen('the video of two')], ['file_path' => $two, 'file_size' => strlen('video one')]],
            $this->rows('SELECT file_path, file_size FROM media_files WHERE deleted_at IS NULL ORDER BY file_path'),
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function rowsAtTheNewName(): iterable
    {
        yield 'the file of the row at the new name is gone' => [true];
        yield 'the file of the row at the new name is there' => [false];
    }

    /**
     * The case of lab/24 in the private verify/sidecar-rename-fixes-2026-12-04: Rename Files in
     * Media Manager ran a second time on an episode whose files had their old names again, and the
     * first run had left live rows at the standard names. When the file such a row lists is gone,
     * because the file at its path now is the moved one, the row is set aside as missing and the
     * moved sidecar's row follows it there, with no title, volume, entry, or item changed. When the
     * file at the new name is the one that row lists, both rows stay for the next library scan.
     */
    #[DataProvider('rowsAtTheNewName')]
    public function testARowAlreadyAtTheNewNameIsSetAsideOnlyWhenItsFileIsGone(bool $gone): void
    {
        $old = $this->folder . '/Goedam (2020) - S01E01 - Crack.edl';
        $new = $this->folder . '/Goedam (2020) - S01E01 - [HDTV-1080p][AAC 2.0][x265] - Crack.edl';
        $oldId = $this->seedFile($old, 'edit list');
        $staleId = $this->seedFile($new, null);
        if ($gone) {
            // The row the first run left lists a file of another time, which is gone.
            $this->exec('UPDATE media_files SET file_mtime = ' . (self::MTIME - 3600) . ' WHERE id = ' . $staleId);
        } else {
            // The row the first run left lists the file at the new name, whose size and time match it.
            $this->exec('UPDATE media_files SET file_size = 9 WHERE id = ' . $staleId);
        }
        $this->moveOnDisk($old, $new);
        $identity = $this->identityCounts();

        self::assertSame($gone, $this->libraryRows()->follow($old, $new) !== null);

        $rows = array_column($this->rows('SELECT id, deleted_reason FROM media_files ORDER BY id'), 'deleted_reason', 'id');
        $live = $this->rows("SELECT id, media_item_id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($new) . "'");
        self::assertCount(1, $live);
        if ($gone) {
            self::assertSame('missing', $rows[$staleId], 'the row whose file is gone is set aside as the scan sets aside a missing file');
            self::assertSame('renamed', $rows[$oldId]);
            self::assertCount(3, $rows, 'no row is hard deleted');
            self::assertNotSame($staleId, $live[0]['id']);
            self::assertSame(10, $live[0]['media_item_id'], 'the moved file keeps its item');
        } else {
            self::assertSame([$oldId => null, $staleId => null], $rows, 'nothing is written');
        }
        self::assertSame($identity, $this->identityCounts(), 'no title, volume, entry, or item changes');
    }

    /** @return list<array<string, mixed>> */
    private function identityCounts(): array
    {
        return $this->rows('SELECT (SELECT COUNT(*) FROM media_titles) AS titles, (SELECT COUNT(*) FROM media_volumes) AS volumes, (SELECT COUNT(*) FROM media_entries) AS entries, (SELECT COUNT(*) FROM media_items) AS items');
    }

    private function libraryRows(): StoppedMoveLibraryRows
    {
        $results = new ResultHandler($this->logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $mediaInfo = new MediaInfoRepository($this->main, $this->logger, $results, $this->factory, self::createStub(ScanExclusionPolicyFactory::class));
        $satellites = new MediaManagerSatelliteRepository($this->main, $this->logger, $this->factory, $cache, new MediaIdentityRepository($this->main, $this->logger, $this->factory), $results);
        $cleaner = new RegenerableFileDataCleaner($mediaInfo, $satellites, new MediaServerFileRepository($this->main, $this->factory, $this->logger), $results, $this->logger);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', 0]]);
        $files = new MediaFileRepository($this->main, $this->logger, $this->factory);
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('lineOfMovedFile')->willReturnCallback(static fn(\App\Library\Models\MediaFile $file): array => [$file->mediaItemId, null]);
        $lineage = new ProcessedFileLineageService(
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files),
            $this->logger,
            $cleaner,
            $results,
            self::createStub(EdgeHashReader::class),
            $registrar,
            self::createStub(TitlePathResolver::class),
            new MediaInfoHistory(new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger), $config),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
        );
        $releases = self::createStub(MediaFileReleaseRepository::class);
        $releases->method('carryOverAndMerge')->willReturn(Result::successWithInt(0, '', LogLevel::Debug));

        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($this->folder);
        $returning = new ReturningFiles(
            $files,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files),
            self::createStub(LiveFileRegistrar::class),
            (new \ReflectionClass(ReturnedTitle::class))->newInstanceWithoutConstructor(),
            $titlePaths,
            self::createStub(EdgeHashReader::class),
            \Tests\Support\FileTransferFactory::sameDevice(),
            $results,
            $this->logger,
            $this->transaction,
        );

        return new StoppedMoveLibraryRows($files, $lineage, $mediaInfo, $satellites, $releases, $cleaner, new LiveFileSnapshotRepository($this->main, $this->logger, $this->factory), $results, $this->logger, self::createStub(RenumberedFilesFollowUp::class), $returning);
    }

    /** Writes the file, when `$contents` is not null, and its live row, and gives the row's id. */
    private function seedFile(string $path, ?string $contents): int
    {
        if ($contents !== null) {
            file_put_contents($path, $contents);
            touch($path, self::MTIME);
        }
        $size = $contents === null ? 5 : strlen($contents);
        $this->exec(sprintf(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
            \SQLite3::escapeString($path),
            \SQLite3::escapeString(basename($path)),
            pathinfo($path, PATHINFO_EXTENSION),
            $size,
            self::MTIME,
        ));

        return (int) $this->db->querySingle('SELECT last_insert_rowid()');
    }

    private function moveOnDisk(string $from, string $to): void
    {
        self::assertTrue(rename($from, $to));
    }
}
