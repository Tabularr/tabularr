<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\FileClass;
use App\Library\Scanner\FileClassification;
use App\Library\Scanner\ScannedFile;
use PHPUnit\Framework\TestCase;

final class FileClassificationTest extends TestCase
{
    public function testUnreadable(): void
    {
        $fc = FileClassification::unreadable();
        self::assertSame(FileClass::Unreadable, $fc->class);
        self::assertNull($fc->scannedFile);
        self::assertNull($fc->matchedLive);
        self::assertNull($fc->restoredId);
    }

    public function testFastPath(): void
    {
        $fc = FileClassification::fastPath();
        self::assertSame(FileClass::FastPath, $fc->class);
        self::assertNull($fc->scannedFile);
    }

    public function testRestored(): void
    {
        $sf = new ScannedFile(
            filePath     : '/media/test.mkv',
            fileSize     : 1000,
            fileMtime    : 1234567890,
            filename     : 'test.mkv',
            fileExtension: 'mkv',
            titlePath    : '/media',
        );
        $fc = FileClassification::restored($sf, 42);

        self::assertSame(FileClass::Restored, $fc->class);
        self::assertSame($sf, $fc->scannedFile);
        self::assertSame(42, $fc->restoredId);
        self::assertNull($fc->matchedLive);
    }

    public function testRenamed(): void
    {
        $sf = new ScannedFile('/media/new.mkv', 2000, 1234567891, 'new.mkv', 'mkv', '/media');
        $matched = ['media_file_id' => 10, 'file_path' => '/media/old.mkv'];
        $fc = FileClassification::renamed($sf, $matched);

        self::assertSame(FileClass::Renamed, $fc->class);
        self::assertSame($sf, $fc->scannedFile);
        self::assertSame($matched, $fc->matchedLive);
        self::assertNull($fc->restoredId);
    }

    public function testMoved(): void
    {
        $sf = new ScannedFile('/newpath/file.mkv', 3000, 1, 'file.mkv', 'mkv', '/newpath');
        $matched = ['media_file_id' => 20, 'file_path' => '/oldpath/file.mkv', 'edge_hash' => 'abc123'];
        $fc = FileClassification::moved($sf, $matched);

        self::assertSame(FileClass::Moved, $fc->class);
        self::assertSame($sf, $fc->scannedFile);
        self::assertSame('abc123', $fc->matchedLive['edge_hash'] ?? null);
    }

    public function testNewFile(): void
    {
        $sf = new ScannedFile('/media/new.mkv', 5000, 1, 'new.mkv', 'mkv', '/media');
        $fc = FileClassification::newFile($sf);

        self::assertSame(FileClass::New, $fc->class);
        self::assertSame($sf, $fc->scannedFile);
        self::assertNull($fc->matchedLive);
        self::assertNull($fc->restoredId);
    }
}
