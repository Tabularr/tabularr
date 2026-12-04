<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Release;

use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFactsParser;
use Tests\Support\Web\ControllerDatabaseTest;

/** A file that is live again has its release details, whatever deleted its row. */
final class RevivedFileReleaseFactsTest extends ControllerDatabaseTest
{
    private const string NAME = 'Show.S01E01.1080p.WEB-DL.H264-NTb.mkv';
    private const string NOW = '2026-11-24 10:00:00';

    /** Delete Path, add it back, and one scan. */
    public function testAScanFillsAFileItRevives(): void
    {
        $path = $this->seedRelease();
        $deleted = $this->service(LibraryPathDeletionCleaner::class)
            ->softDeleteFilesForRemovedPath($this->libraryPath, self::NOW, DeleteReason::LIBRARY_PATH_DELETED);
        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(0, $this->facts());

        self::assertSame(90, $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($path, 4096, 1700000000, 'hash')->getValue());

        self::assertSame(1080, $this->facts());
    }

    public function testARestoreFromTheTrashFillsTheFile(): void
    {
        $this->seedRelease();
        $this->db->exec('DELETE FROM media_file_releases');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-24 09:00:00', deleted_reason = 'trashed' WHERE id = 90");

        $restored = $this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(90, self::NOW);

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(1080, $this->facts());
    }

    /** Facts that stayed, edited ones included, are not read from the name again. */
    public function testFactsThatStayedAreKept(): void
    {
        $path = $this->seedRelease();
        $edited = (new ReleaseFactsParser())->parse(self::NAME)->withChanged(['resolution' => 720]);
        $saved = $this->service(MediaFileReleaseRepository::class)->saveEdited([['media_file_id' => 90, 'facts' => $edited, 'parsed_from' => self::NAME]], self::NOW);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-24 09:00:00', deleted_reason = 'missing' WHERE id = 90");

        self::assertSame(90, $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($path, 4096, 1700000000, 'hash')->getValue());

        self::assertSame(720, $this->facts());
    }

    /** Delete Path keeps what a person edited, and the path added back has it again. */
    public function testARemovedPathKeepsTheEditsForItsReturn(): void
    {
        $path = $this->seedRelease();
        $edited = (new ReleaseFactsParser())->parse(self::NAME)->withChanged(['resolution' => 720]);
        self::assertTrue($this->service(MediaFileReleaseRepository::class)->saveEdited([['media_file_id' => 90, 'facts' => $edited, 'parsed_from' => self::NAME]], self::NOW)->isSuccess());

        self::assertTrue($this->service(LibraryPathDeletionCleaner::class)->softDeleteFilesForRemovedPath($this->libraryPath, self::NOW, DeleteReason::LIBRARY_PATH_DELETED)->isSuccess());

        self::assertSame(720, $this->facts());
        self::assertSame(90, $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($path, 4096, 1700000000, 'hash')->getValue());
        self::assertSame(720, $this->facts());
    }

    private function seedRelease(): string
    {
        $path = $this->libraryPath . '/Example/' . self::NAME;
        $this->seedFile(90, 1, $path);
        $this->db->exec("UPDATE media_files SET library_id = 1, file_size = 4096, file_mtime = 1700000000, edge_hash = CAST('hash' AS BLOB) WHERE id = 90");
        $stored = $this->service(MediaFileReleaseRepository::class)->parseAndStoreNew(90, self::NAME, self::NOW);
        self::assertTrue($stored->isSuccess(), $stored->getMessage());
        self::assertSame(1080, $this->facts());

        return $path;
    }

    /** The stored resolution of the file, or 0 when it has no facts. */
    private function facts(): int
    {
        return (int) $this->db->querySingle('SELECT resolution FROM media_file_releases WHERE media_file_id = 90');
    }
}
