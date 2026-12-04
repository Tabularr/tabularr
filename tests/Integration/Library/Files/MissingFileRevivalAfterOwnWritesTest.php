<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A file that went missing and is back unchanged gets its own row back, whatever Tabularr wrote
 * about it before, and only a file that a task replaced with another file does not.
 */
final class MissingFileRevivalAfterOwnWritesTest extends ControllerDatabaseTest
{
    /**
     * An event that names the file as its own new file says Tabularr placed it or edited it in
     * place, so it replaced nothing, and the row is revived as that of any other file is.
     */
    #[DataProvider('eventsThatNameTheFileItself')]
    public function testAFileTabularrPlacedOrEditedInPlaceIsRevivedWhenItIsBack(string $kind): void
    {
        $path = $this->missingFile(90);
        $recorded = $this->service(MediaFileEventRepository::class)->record(90, 90, null, 'upload-files', $kind);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());

        self::assertSame(90, $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($path, 4096, 1700000000, 'hash')->getValue());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = 90 AND deleted_at IS NULL'));
    }

    /** @return iterable<string, array{string}> */
    public static function eventsThatNameTheFileItself(): iterable
    {
        yield 'a file a task placed, such as an upload or a part of a split' => [MediaFileEventRepository::KIND_ADDED];
        yield 'a file a task edited in place' => ['processed'];
    }

    /** A file that a task replaced with another file stays replaced when a file of its fingerprint shows up at its path. */
    public function testAFileATaskReplacedWithAnotherFileIsNotRevived(): void
    {
        $path = $this->missingFile(90);
        $this->seedFile(91, 1, $this->libraryPath . '/Example/Show.S01E01.mp4');
        $recorded = $this->service(MediaFileEventRepository::class)->record(90, 91, null, 'convert', 'processed');
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());

        self::assertNull($this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($path, 4096, 1700000000, 'hash')->getValue());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = 90 AND deleted_at IS NULL'));
    }

    /** A file with a known size, time, and hash whose row a scan marked missing. */
    private function missingFile(int $id): string
    {
        $path = $this->libraryPath . '/Example/Show.S01E01.mkv';
        $this->seedFile($id, 1, $path);
        $this->db->exec("UPDATE media_files SET library_id = 1, file_size = 4096, file_mtime = 1700000000, edge_hash = CAST('hash' AS BLOB),
                                deleted_at = '2026-11-24 09:00:00', deleted_reason = 'missing' WHERE id = {$id}");

        return $path;
    }
}
