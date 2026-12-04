<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Scanner\ScannedFile;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;

final class ScannedFileTest extends TestCase
{
    private function createFile(): ScannedFile
    {
        return new ScannedFile(
            filePath     : '/media/shows/Show/Season 01/Show S01E01.mkv',
            fileSize     : 1073741824,
            fileMtime    : 1700000000,
            filename     : 'Show S01E01.mkv',
            fileExtension: 'mkv',
            titlePath    : '/media/shows/Show',
        );
    }

    public function testConstructAndReadBasicProperties(): void
    {
        $sf = $this->createFile();

        self::assertSame('/media/shows/Show/Season 01/Show S01E01.mkv', $sf->filePath);
        self::assertSame(1073741824, $sf->fileSize);
        self::assertSame(1700000000, $sf->fileMtime);
        self::assertSame('Show S01E01.mkv', $sf->filename);
        self::assertSame('mkv', $sf->fileExtension);
        self::assertSame('/media/shows/Show', $sf->titlePath);
        self::assertNull($sf->edgeHash);
        self::assertNull($sf->titleMetadata);
        self::assertNull($sf->mediaKind);
        self::assertNull($sf->volumeNumber);
        self::assertSame([], $sf->entryNumbers);
        self::assertSame([], $sf->absoluteNumbers);
        self::assertNull($sf->now);
    }

    public function testWithEdgeHash(): void
    {
        $sf = $this->createFile();
        $updated = $sf->withEdgeHash('abc123hash');

        self::assertNull($sf->edgeHash);
        self::assertSame('abc123hash', $updated->edgeHash);
        self::assertSame($sf->filePath, $updated->filePath);
        self::assertSame($sf->fileSize, $updated->fileSize);
        self::assertSame($sf->filename, $updated->filename);
    }

    public function testWithEdgeHashNull(): void
    {
        $sf = $this->createFile()->withEdgeHash('temp');
        $cleared = $sf->withEdgeHash(null);

        self::assertSame('temp', $sf->edgeHash);
        self::assertNull($cleared->edgeHash);
    }

    public function testWithParsedMetadata(): void
    {
        $sf = $this->createFile();
        $meta = new TitleMetadata(
            titlePath  : '/media/shows/Show',
            title      : 'Show',
            releaseYear: 2020,
            tvdbId     : 12345,
            tmdbId     : null,
        );

        $updated = $sf->withParsedMetadata($meta, MediaKind::Series, 1, [1], '2024-01-01 00:00:00', [0, 101]);

        self::assertNull($sf->titleMetadata);
        self::assertNull($sf->volumeNumber);
        self::assertSame($meta, $updated->titleMetadata);
        self::assertSame(MediaKind::Series, $updated->mediaKind);
        self::assertSame(1, $updated->volumeNumber);
        self::assertSame([1], $updated->entryNumbers);
        self::assertSame([101], $updated->absoluteNumbers);
        self::assertSame('2024-01-01 00:00:00', $updated->now);
    }

    public function testFullPipeline(): void
    {
        $sf = $this->createFile();
        $sf = $sf->withEdgeHash('hash123');

        $meta = new TitleMetadata('/media/shows/Show', 'Show', 2020, 12345, null);
        $sf = $sf->withParsedMetadata($meta, MediaKind::Series, 2, [5, 6], '2024-06-01');

        self::assertSame('hash123', $sf->edgeHash);
        self::assertSame($meta, $sf->titleMetadata);
        self::assertSame(MediaKind::Series, $sf->mediaKind);
        self::assertSame(2, $sf->volumeNumber);
        self::assertSame([5, 6], $sf->entryNumbers);
        self::assertSame('2024-06-01', $sf->now);
        self::assertSame('/media/shows/Show/Season 01/Show S01E01.mkv', $sf->filePath);
    }
}
