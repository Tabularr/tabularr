<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskRunFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private TaskRunFile $item;

    protected function setUp(): void
    {
        $this->item = new TaskRunFile('/media/movies/Film (2020)/Film.mkv');
    }

    // -------------------------------------------------------------------------
    // Construction & path parsing
    // -------------------------------------------------------------------------

    public function testGetRealPath(): void
    {
        $this->assertSame('/media/movies/Film (2020)/Film.mkv', $this->item->getRealPath());
    }

    public function testGetDirName(): void
    {
        $this->assertSame('/media/movies/Film (2020)', $this->item->getDirName());
    }

    public function testGetBaseName(): void
    {
        $this->assertSame('Film.mkv', $this->item->getBaseName());
    }

    public function testGetFileName(): void
    {
        $this->assertSame('Film', $this->item->getFileName());
    }

    /** A waiting copy a run edits is of the format its name gives before the waiting ending. */
    public function testAWaitingCopyIsOfTheFormatBeforeItsEnding(): void
    {
        $item = new TaskRunFile('/media/movies/Film (2020)/.tmp/.Film.a1b2c3d4.MKV.tabularr-part');

        self::assertSame('mkv', $item->getExtension());
        self::assertSame('.Film.a1b2c3d4', $item->getFileName());
    }

    public function testGetExtensionIsLowerCased(): void
    {
        $item = new TaskRunFile('/tmp/VIDEO.MKV');
        $this->assertSame('mkv', $item->getExtension());
    }

    // -------------------------------------------------------------------------
    // -------------------------------------------------------------------------
    // Path edge cases
    // -------------------------------------------------------------------------

    public function testFileWithNoExtension(): void
    {
        $item = new TaskRunFile('/tmp/noextension');
        // Should not throw. Extension just comes back empty or the full name
        /** @phpstan-ignore method.alreadyNarrowedType */
        $this->assertNotNull($item->getExtension());
        /** @phpstan-ignore method.alreadyNarrowedType */
        $this->assertNotNull($item->getFileName());
    }

    public function testFileWithMultipleDots(): void
    {
        $item = new TaskRunFile('/tmp/my.show.s01e01.mkv');
        $this->assertSame('mkv', $item->getExtension());
        $this->assertSame('my.show.s01e01', $item->getFileName());
    }

    public function testFileInRootDirectory(): void
    {
        $item = new TaskRunFile('/file.mkv');
        $this->assertSame('mkv', $item->getExtension());
        $this->assertSame('file', $item->getFileName());
    }

    public function testModifiedTimeUsesExactFilemtimeSeconds(): void
    {
        $path = $this->createTemporaryFile('media-item-mtime', 'media-item-mtime.tmp');
        $modifiedAt = 1_700_000_123;

        try {
            self::assertTrue(touch($path, $modifiedAt));
            clearstatcache(true, $path);

            $item = new TaskRunFile($path);

            self::assertSame($modifiedAt, $item->getModifiedTime());
        } finally {
            unlink($path);
        }
    }

    // -------------------------------------------------------------------------
    // DB identity. Null resolver guard (#3)
    // -------------------------------------------------------------------------

    public function testDbIdentityGettersReturnNullWhenNoResolverSet(): void
    {
        // Fresh item with no resolver. Must not throw
        $this->assertNull($this->item->getMediaFileId());
        $this->assertNull($this->item->getPrimaryMediaEntryId());
        $this->assertNull($this->item->getLibraryId());
        $this->assertNull($this->item->getTitlePath());
    }

    public function testLazyResolverIsCalledOnFirstAccess(): void
    {
        $called = 0;
        $this->item->setDbIdentityResolver(function () use (&$called) {
            $called++;
            return ['media_file_id' => 99, 'media_item_id' => 1, 'media_title_id' => 2,
                'library_id'    => 3, 'title_path' => '/x'];
        });

        $this->item->getMediaFileId();
        $this->item->getMediaFileId(); // second call must NOT re-invoke resolver

        $this->assertSame(1, $called);
        $this->assertSame(99, $this->item->getMediaFileId());
    }

    public function testLazyResolverReturningNullArrayLeavesGettersNull(): void
    {
        $this->item->setDbIdentityResolver(fn() => []);
        $this->assertNull($this->item->getMediaFileId());
    }

    // -------------------------------------------------------------------------
    // addTrashFile accumulation (#4)
    // -------------------------------------------------------------------------

    public function testAddTrashFileAccumulatesEntries(): void
    {
        $this->item->addTrashFile('original', 'film.mkv');
        $this->item->addTrashFile('extracted_subtitle', 'sub.srt');

        /** @var array<int, array{role: string, filename: string, track?: int|null}> $trash */
        $trash = $this->item->getItemDataValue('__trash_files');
        $this->assertCount(2, $trash);
        $this->assertSame('original', $trash[0]['role']);
        $this->assertSame('extracted_subtitle', $trash[1]['role']);
    }

    public function testAddTrashFileStoresFilenameAndTrack(): void
    {
        $this->item->addTrashFile('cleaned_subtitle', 'sub.clean.srt', 2);

        /** @var array<int, array{role: string, filename: string, track?: int|null}> $trash */
        /** @var array<int, array{role: string, filename: string, track?: int|null}> $trash */
        $trash = $this->item->getItemDataValue('__trash_files');
        $this->assertSame('sub.clean.srt', $trash[0]['filename']);
        /** @phpstan-ignore offsetAccess.notFound */
        $this->assertSame(2, $trash[0]['track']);
    }

    public function testAddTrashFileWithNullTrack(): void
    {
        $this->item->addTrashFile('original', 'film.mkv', null);

        /** @var array<int, array{role: string, filename: string, track?: int|null}> $trash */
        $trash = $this->item->getItemDataValue('__trash_files');
        /** @phpstan-ignore offsetAccess.notFound */
        $this->assertNull($trash[0]['track']);
    }

    public function testAddTrashFileDoesNotOverwritePreviousEntries(): void
    {
        $this->item->addTrashFile('original', 'film.mkv');
        $this->item->setItemDataValue('other_key', 'value');
        $this->item->addTrashFile('extracted_subtitle', 'sub.srt');

        /** @var array<int, array{role: string, filename: string, track?: int|null}> $_t */
        $_t = $this->item->getItemDataValue('__trash_files');
        $this->assertCount(2, $_t);
        $this->assertSame('value', $this->item->getItemDataValue('other_key'));
    }

    // -------------------------------------------------------------------------
    // Item data bag
    // -------------------------------------------------------------------------

    public function testGetItemDataValueReturnsDefaultWhenKeyMissing(): void
    {
        $this->assertNull($this->item->getItemDataValue('nonexistent'));
        $this->assertSame('fallback', $this->item->getItemDataValue('nonexistent', 'fallback'));
    }



    // -------------------------------------------------------------------------
    // Independent ItemState per instance (#6)
    // -------------------------------------------------------------------------


    /**
     * Only the copies of the file's tracks are taken back, past the ones kept before. A copy that names no
     * track is the file itself, which an install moved, and it is never deleted.
     */
    public function testOnlyCopiesOfTracksAreTakenBack(): void
    {
        $file = new TaskRunFile('/media/show.mkv');
        $file->addTrashFile('extracted_subtitle', 'earlier.srt', 2);
        $file->addTrashFile('extracted_subtitle', 'track.srt', 3);
        $file->addTrashFile('original', 'show.mkv');
        $file->addTrashFile('cleaned_subtitle', 'held.srt', 3);
        $asked = [];

        $file->takeBackTrackCopies(1, static function (string $entry) use (&$asked): bool {
            $asked[] = $entry;

            return $entry !== 'held.srt';
        });

        self::assertSame(['track.srt', 'held.srt'], $asked);
        $left = $file->getItemDataValue('__trash_files');
        self::assertIsArray($left);
        self::assertSame(['earlier.srt', 'show.mkv', 'held.srt'], array_column($left, 'filename'));
    }
}
