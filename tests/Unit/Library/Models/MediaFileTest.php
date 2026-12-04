<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\MediaFile;
use PHPUnit\Framework\TestCase;

final class MediaFileTest extends TestCase
{
    public function testFromRowWithNormalRow(): void
    {
        $row = [
            'id'             => 15,
            'media_item_id'  => 100,
            'library_id'     => 3,
            'file_path'      => '/media/tv/Breaking Bad/Season 1/Breaking Bad S01E01.mkv',
            'filename'       => 'Breaking Bad S01E01.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 2147483648,
            'edge_hash'      => null,
            'file_mtime'     => 1700000000,
            'deleted_at'     => null,
            'deleted_reason' => null,
            'created_at'     => '2025-01-01 00:00:00',
        ];

        $file = MediaFile::fromRow($row);

        $this->assertSame(15, $file->id);
        $this->assertSame(100, $file->mediaItemId);
        $this->assertSame(3, $file->libraryId);
        $this->assertSame('/media/tv/Breaking Bad/Season 1/Breaking Bad S01E01.mkv', $file->filePath);
        $this->assertSame('Breaking Bad S01E01.mkv', $file->filename);
        $this->assertSame('mkv', $file->fileExtension);
        $this->assertSame(2147483648, $file->fileSize);
        $this->assertNull($file->edgeHash);
        $this->assertSame(1700000000, $file->fileMtime);
        $this->assertNull($file->deletedAt);
        $this->assertNull($file->deletedReason);
        $this->assertSame('2025-01-01 00:00:00', $file->createdAt);
    }

    public function testFromRowWithDeletedFile(): void
    {
        $row = [
            'id'             => 16,
            'media_item_id'  => 100,
            'library_id'     => null,
            'file_path'      => '/media/deleted/OldShow.mkv',
            'filename'       => 'OldShow.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 0,
            'edge_hash'      => null,
            'file_mtime'     => 1699999999,
            'deleted_at'     => '2025-06-01 12:00:00',
            'deleted_reason' => 'User deleted the file',
            'created_at'     => '2025-01-01 00:00:00',
        ];

        $file = MediaFile::fromRow($row);

        $this->assertSame(16, $file->id);
        $this->assertNull($file->libraryId);
        $this->assertSame(0, $file->fileSize);
        $this->assertSame('2025-06-01 12:00:00', $file->deletedAt);
        $this->assertSame('User deleted the file', $file->deletedReason);
    }

    public function testFromRowWithNullLibraryId(): void
    {
        $row = [
            'id'             => 17,
            'media_item_id'  => 101,
            'library_id'     => null,
            'file_path'      => '/media/movies/Movie.mp4',
            'filename'       => 'Movie.mp4',
            'file_extension' => 'mp4',
            'file_size'      => 500000000,
            'edge_hash'      => 'abcdef1234567890',
            'file_mtime'     => 1700000000,
            'deleted_at'     => null,
            'deleted_reason' => null,
            'created_at'     => '2025-01-01',
        ];

        $file = MediaFile::fromRow($row);

        $this->assertNull($file->libraryId);
        $this->assertSame('abcdef1234567890', $file->edgeHash);
    }

    public function testFromRowWithStringCoercion(): void
    {
        $row = [
            'id'             => '25',
            'media_item_id'  => '200',
            'library_id'     => '5',
            'file_path'      => '/media/tv/Show/Show S01E01.mkv',
            'filename'       => 'Show S01E01.mkv',
            'file_extension' => 'mkv',
            'file_size'      => '1048576',
            'edge_hash'      => null,
            'file_mtime'     => '1700000000',
            'deleted_at'     => null,
            'deleted_reason' => null,
            'created_at'     => '2025-01-01',
        ];

        $file = MediaFile::fromRow($row);

        $this->assertSame(25, $file->id);
        $this->assertSame(200, $file->mediaItemId);
        $this->assertSame(5, $file->libraryId);
        $this->assertSame(1048576, $file->fileSize);
        $this->assertSame(1700000000, $file->fileMtime);
    }

    public function testFromRowWithEmptyDeletedReason(): void
    {
        $row = [
            'id'             => 26,
            'media_item_id'  => 100,
            'library_id'     => null,
            'file_path'      => '/media/deleted/EmptyReason.mkv',
            'filename'       => 'EmptyReason.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 1,
            'edge_hash'      => null,
            'file_mtime'     => 1700000000,
            'deleted_at'     => '2025-06-01 12:00:00',
            'deleted_reason' => '',
            'created_at'     => '2025-01-01',
        ];

        $file = MediaFile::fromRow($row);

        $this->assertNull($file->deletedReason);
    }
}
