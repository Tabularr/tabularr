<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\OwedTrashMovesOfFile;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Models\MediaFile;
use App\Library\Restore\RestoredNfoFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A restored video puts back each NFO file Move to Trash took with it to a path where nothing
 * stands, and leaves in the trash one whose path another file took, and every other copy.
 */
final class RestoredNfoFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function copy(int $id, string $originalPath, string $trashPath): TrashCopy
    {
        return new TrashCopy($id, 7, $originalPath, null, 3, 'cb0081ea', TrashCopyRole::TRASHED_WITH, $trashPath, $originalPath, null, null, 10, '2026-12-16 10:00:00');
    }

    private static function video(int $id, string $path): MediaFile
    {
        return new MediaFile($id, 1, 1, $path, basename($path), 'mkv', 10, null, 0, null, null, '2026-12-16 10:00:00');
    }

    /** @param list<TrashCopy> $copies */
    private function nfoFiles(array $copies, ?TrashCopyRepository $repository = null, ?OwedTrashMovesOfFile $owed = null, ?MediaFileLifecycleRepository $lifecycle = null): RestoredNfoFiles
    {
        if ($lifecycle === null) {
            $lifecycle = self::createStub(MediaFileLifecycleRepository::class);
            $lifecycle->method('restoreTrashedWithAt')->willReturn(Result::successWithInt(0));
        }
        if ($repository === null) {
            $repository = self::createStub(TrashCopyRepository::class);
            $repository->method('trashedWith')->willReturn(Result::successWithArray($copies));
            $repository->method('delete')->willReturn(Result::successWithInt(1));
        }
        $locations = self::createStub(TrashLocations::class);
        $locations->method('resolveEntry')->willReturnCallback(static fn(string $entry): ?string => is_file($entry) ? $entry : null);
        $logger = self::createStub(LoggerInterface::class);

        return new RestoredNfoFiles($repository, $locations, FileTransferFactory::sameDevice(), new ResultHandler($logger), $logger, $owed ?? self::createStub(OwedTrashMovesOfFile::class), $lifecycle);
    }

    public function testTheNfoFilesTrashedWithAVideoComeBackWhereNothingStands(): void
    {
        $folder = $this->createTemporaryDirectory('restored-nfo-files');
        mkdir($folder . '/film');
        mkdir($folder . '/trash');
        file_put_contents($folder . '/film/Sintel (2010).nfo', 'a newer file');
        foreach (['movie.nfo', 'Sintel (2010).nfo', 'poster.jpg'] as $name) {
            file_put_contents($folder . '/trash/' . $name . '.trashed', 'trashed ' . $name);
        }
        $nfoFiles = $this->nfoFiles([
            self::copy(1, $folder . '/film/movie.nfo', $folder . '/trash/movie.nfo.trashed'),
            self::copy(2, $folder . '/film/Sintel (2010).nfo', $folder . '/trash/Sintel (2010).nfo.trashed'),
            self::copy(3, $folder . '/film/poster.jpg', $folder . '/trash/poster.jpg.trashed'),
        ]);

        $back = $nfoFiles->putBackWith(self::video(7, $folder . '/film/Sintel (2010).mkv'));

        self::assertSame([$folder . '/film/movie.nfo'], $back);
        self::assertSame('trashed movie.nfo', file_get_contents($folder . '/film/movie.nfo'));
        self::assertSame('a newer file', file_get_contents($folder . '/film/Sintel (2010).nfo'), 'A file at the path is never replaced.');
        self::assertFileExists($folder . '/trash/Sintel (2010).nfo.trashed');
        self::assertFileDoesNotExist($folder . '/film/poster.jpg', 'Only NFO files come back with the video.');
    }

    /**
     * On a library that lists NFO files each NFO file that comes back is listed again at once, and
     * one that stays in the trash is not.
     */
    public function testEachNfoFileThatComesBackIsListedAgain(): void
    {
        $folder = $this->createTemporaryDirectory('restored-listed-nfo');
        mkdir($folder . '/film');
        mkdir($folder . '/trash');
        file_put_contents($folder . '/film/Sintel (2010).nfo', 'a newer file');
        file_put_contents($folder . '/trash/movie.nfo.trashed', 'movie');
        file_put_contents($folder . '/trash/Sintel (2010).nfo.trashed', 'named');
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('restoreTrashedWithAt')->with($folder . '/film/movie.nfo')->willReturn(Result::successWithInt(9));

        $back = $this->nfoFiles([
            self::copy(1, $folder . '/film/movie.nfo', $folder . '/trash/movie.nfo.trashed'),
            self::copy(2, $folder . '/film/Sintel (2010).nfo', $folder . '/trash/Sintel (2010).nfo.trashed'),
        ], lifecycle: $lifecycle)->putBackWith(self::video(7, $folder . '/film/Sintel (2010).mkv'));

        self::assertSame([$folder . '/film/movie.nfo'], $back);
    }

    /** A track of an album Delete Title deleted puts back the album.nfo trashed with it. */
    public function testATrackPutsBackItsAlbumNfo(): void
    {
        $folder = $this->createTemporaryDirectory('restored-album-nfo');
        mkdir($folder . '/album');
        mkdir($folder . '/trash');
        file_put_contents($folder . '/trash/album.nfo.trashed', 'album');
        $nfoFiles = $this->nfoFiles([self::copy(1, $folder . '/album/album.nfo', $folder . '/trash/album.nfo.trashed')]);

        self::assertSame([$folder . '/album/album.nfo'], $nfoFiles->putBackWith(self::video(7, $folder . '/album/01 - Track.flac')));
    }

    /**
     * A restore made in the seconds before Record Trash Moves records the NFO files that went with
     * the video records the owed moves of that video first, so the NFO files come back with it.
     */
    public function testARestoreRecordsTheOwedMovesOfItsFileBeforeItLooksForItsNfoFiles(): void
    {
        $folder = $this->createTemporaryDirectory('restored-owed-nfo');
        mkdir($folder . '/film');
        mkdir($folder . '/trash');
        file_put_contents($folder . '/trash/movie.nfo.trashed', 'trashed');
        $owed = new class implements OwedTrashMovesOfFile {
            /** @var list<int> */
            public array $recorded = [];

            #[\Override]
            public function record(int $mediaFileId): void
            {
                $this->recorded[] = $mediaFileId;
            }
        };
        $copy = self::copy(1, $folder . '/film/movie.nfo', $folder . '/trash/movie.nfo.trashed');
        $repository = self::createStub(TrashCopyRepository::class);
        $repository->method('trashedWith')->willReturnCallback(static fn(): Result => Result::successWithArray($owed->recorded === [] ? [] : [$copy]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));

        $back = $this->nfoFiles([], $repository, $owed)->putBackWith(self::video(7, $folder . '/film/Sintel (2010).mkv'));

        self::assertSame([7], $owed->recorded);
        self::assertSame([$folder . '/film/movie.nfo'], $back);
    }

    public function testASubtitleTakesNoNfoFileBack(): void
    {
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('trashedWith');

        self::assertSame([], $this->nfoFiles([], $copies)->putBackWith(self::video(7, '/media/Film/Film.en.srt')));
    }
}
