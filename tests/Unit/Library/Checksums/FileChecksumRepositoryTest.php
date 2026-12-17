<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Checksums;

use App\Library\Checksums\ChecksumReading;
use App\Library\Checksums\FileChecksum;
use App\Library\Checksums\FileChecksumRepository;
use App\Library\Files\MediaFileRemovalRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A file's checksum is its own row's, or the newest one of an earlier version of the same file
 * that a newer version replaced, so a rename keeps it and a change finds the one it is compared
 * with, while another file's checksum and a version that left the library lend nothing.
 */
final class FileChecksumRepositoryTest extends LibraryMutationDatabaseTest
{
    private FileChecksumRepository $checksums;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checksums = new FileChecksumRepository($this->main, $this->factory, $this->logger);
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/tv/Show', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (2, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    }

    private function file(int $id, int $item, string $name, ?string $deletedReason = null): void
    {
        $deleted = $deletedReason === null ? 'NULL, NULL' : "'2026-02-01 00:00:00', '{$deletedReason}'";
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
            VALUES ({$id}, {$item}, '/tv/Show/{$name}', '{$name}', 'mkv', 100, 1700000000, '2026-01-01 00:00:00', {$deleted})");
    }

    private function record(int $id, string $checksum, int $size = 100): void
    {
        self::assertTrue($this->checksums->record($id, new ChecksumReading('xxh128', $checksum, $size, 1_700_000_000))->isSuccess());
    }

    private function checksumOf(int $id): ?FileChecksum
    {
        $found = $this->checksums->forFile($id);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return $found->getValue();
    }

    public function testAFileNoReadRecordedHasNoChecksum(): void
    {
        $this->file(10, 1, 'a.mkv');

        self::assertNull($this->checksumOf(10));
    }

    public function testARecordedChecksumKeepsTheSizeAndTimeOfItsRead(): void
    {
        $this->file(10, 1, 'a.mkv');
        $this->record(10, 'aaaa', 100);

        $checksum = $this->checksumOf(10);
        self::assertNotNull($checksum);
        self::assertSame([10, 'xxh128', 'aaaa', 100, 1_700_000_000, null], [$checksum->mediaFileId, $checksum->kind, $checksum->checksum, $checksum->fileSize, $checksum->fileMtime, $checksum->checkedAt]);
        self::assertTrue($checksum->describes(100, 1_700_000_000));
        self::assertFalse($checksum->describes(101, 1_700_000_000));
        self::assertFalse($checksum->describes(100, 1_700_000_001));
    }

    public function testARenamedFileFindsTheChecksumOfItsEarlierName(): void
    {
        $this->file(10, 1, 'a.mkv', 'renamed');
        $this->file(11, 1, 'b.mkv');
        $this->record(10, 'aaaa');

        self::assertSame([10, 'aaaa'], [$this->checksumOf(11)?->mediaFileId, $this->checksumOf(11)?->checksum]);
    }

    public function testTheNewestEarlierVersionLends(): void
    {
        $this->file(10, 1, 'a.mkv', 'changed');
        $this->file(11, 1, 'a.mkv', 'renamed');
        $this->file(12, 1, 'b.mkv');
        $this->record(10, 'old');
        $this->record(11, 'newer');

        self::assertSame('newer', $this->checksumOf(12)?->checksum);
    }

    public function testTheFilesOwnChecksumComesBeforeAnEarlierVersions(): void
    {
        $this->file(10, 1, 'a.mkv', 'changed');
        $this->file(11, 1, 'a.mkv');
        $this->record(10, 'old');
        $this->record(11, 'own');

        self::assertSame('own', $this->checksumOf(11)?->checksum);
    }

    public function testAnotherFileAndAVersionThatLeftTheLibraryLendNothing(): void
    {
        $this->file(10, 2, 'other.mkv');
        $this->file(11, 1, 'a.mkv', 'trashed');
        $this->file(12, 1, 'a.mkv');
        $this->record(10, 'other');
        $this->record(11, 'trashed');

        self::assertNull($this->checksumOf(12));
    }

    public function testALaterRowLendsNothingToAnEarlierOne(): void
    {
        $this->file(10, 1, 'a.mkv');
        $this->file(11, 1, 'b.mkv', 'renamed');
        $this->record(11, 'later');

        self::assertNull($this->checksumOf(10));
    }

    public function testRecordingAgainReplacesTheChecksumAndForgetsTheCheck(): void
    {
        $this->file(10, 1, 'a.mkv');
        $this->record(10, 'aaaa');
        self::assertTrue($this->checksums->markChecked(10)->isSuccess());
        self::assertNotNull($this->checksumOf(10)?->checkedAt);

        $this->record(10, 'bbbb', 200);

        $checksum = $this->checksumOf(10);
        self::assertSame(['bbbb', 200, null], [$checksum?->checksum, $checksum?->fileSize, $checksum?->checkedAt]);
        self::assertSame([['n' => 1]], $this->rows('SELECT COUNT(*) AS n FROM media_file_checksums'));
    }

    public function testAPurgeDeletesTheChecksumBeforeTheFilesRow(): void
    {
        $this->file(10, 1, 'a.mkv');
        $this->file(11, 1, 'b.mkv');
        $this->record(10, 'aaaa');
        $this->record(11, 'bbbb');
        // The main database runs with its foreign keys on, as MainDatabase opens it, so a
        // checksum left behind would refuse the delete of its file's row.
        $this->exec('PRAGMA foreign_keys = ON');

        $deleted = (new MediaFileRemovalRepository($this->main, $this->logger, $this->factory))->deleteFilesByIds([10]);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(1, $deleted->getValue());
        self::assertSame([['media_file_id' => 11]], $this->rows('SELECT media_file_id FROM media_file_checksums'));
    }
}
