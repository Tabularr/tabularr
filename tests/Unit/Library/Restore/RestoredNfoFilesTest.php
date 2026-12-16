<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Models\MediaFile;
use App\Library\Restore\BackupCopyRestorer;
use App\Library\Restore\RestoredNfoFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A restored video puts back each NFO file Move to Trash took with it to a path where nothing
 * stands, and leaves in the trash one whose path another file took, and every other copy.
 */
final class RestoredNfoFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function copy(int $id, string $originalPath): TrashCopy
    {
        return new TrashCopy($id, 7, $originalPath, null, 3, 'cb0081ea', TrashCopyRole::TRASHED, '/trash/' . basename($originalPath) . '.trashed', $originalPath, null, null, 10, '2026-12-16 10:00:00');
    }

    private static function video(int $id, string $path): MediaFile
    {
        return new MediaFile($id, 1, 1, $path, basename($path), 'mkv', 10, null, 0, null, null, '2026-12-16 10:00:00');
    }

    public function testTheNfoFilesTrashedWithAVideoComeBackWhereNothingStands(): void
    {
        $folder = $this->createTemporaryDirectory('restored-nfo-files');
        file_put_contents($folder . '/Sintel (2010).nfo', 'a newer file');
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('trashedWith')->willReturn(Result::successWithArray([
            self::copy(1, $folder . '/movie.nfo'),
            self::copy(2, $folder . '/Sintel (2010).nfo'),
            self::copy(3, $folder . '/poster.jpg'),
        ]));
        $restored = [];
        $restorer = $this->createMock(BackupCopyRestorer::class);
        $restorer->expects(self::once())->method('restore')->willReturnCallback(static function (TrashCopy $copy) use (&$restored): Result {
            $restored[] = $copy->id;

            return Result::successWithArray(['restored_path' => $copy->originalPath, 'displaced_path' => null]);
        });
        $nfoFiles = new RestoredNfoFiles($copies, $restorer, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        $back = $nfoFiles->putBackWith(self::video(7, $folder . '/Sintel (2010).mkv'), TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([$folder . '/movie.nfo'], $back);
        self::assertSame([1], $restored);
    }

    public function testASubtitleTakesNoNfoFileBack(): void
    {
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('trashedWith');
        $nfoFiles = new RestoredNfoFiles($copies, self::createStub(BackupCopyRestorer::class), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        self::assertSame([], $nfoFiles->putBackWith(self::video(7, '/media/Film/Film.en.srt'), TrashFolder::of('FileRestoreSystemTask')));
    }
}
