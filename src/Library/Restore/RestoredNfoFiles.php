<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TitleNfoFiles;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\OwedTrashMovesOfFile;
use App\Library\Files\TrashCopyRepository;
use App\Library\Models\MediaFile;

/**
 * The NFO files a restore of a video or an audio file puts back, which Move to Trash took to the
 * trash with a video as {@see \App\Library\Cleanup\VideoNfoFiles} decides, or Delete Title with
 * a title's file as {@see \App\Library\Cleanup\TitleNfoFiles} decides, each recorded as a copy
 * of the file.
 *
 * An NFO file goes back only to a path where nothing stands, because a file there is newer than
 * the one in the trash, and one that stays is still listed in the trash and can be restored there.
 * It moves each copy itself, as {@see BackupCopyRestorer::restore()} does, because that restorer
 * restores versions through {@see FileRestoreService}, which calls this class. It first records
 * the owed moves of the file it restores, because the NFO files of a run that was stopped before
 * it recorded them become copies only when Record Trash Moves records them, a few seconds after
 * that run ends. That holds on a
 * library that lists NFO files too, where each NFO file's own row left the library with it, so
 * the row of each NFO file that comes back is listed again.
 */
class RestoredNfoFiles
{
    public function __construct(
        private readonly TrashCopyRepository $copies,
        private readonly TrashLocations      $locations,
        private readonly FileTransfer        $fileTransfer,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface     $logger,
        private readonly OwedTrashMovesOfFile $owedMoves,
        private readonly MediaFileLifecycleRepository $lifecycle,
    ) {}

    /**
     * Puts back the NFO files trashed with the file `$version`, whose restore has just put it back.
     *
     * @return list<string> The paths of the NFO files put back.
     */
    public function putBackWith(MediaFile $version): array
    {
        if (!TitleNfoFiles::isMedia($version->filename)) {
            return [];
        }
        $this->owedMoves->record($version->id);
        $found = $this->copies->trashedWith($version->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return [];
        }
        $restored = [];
        foreach ($found->getValue() as $copy) {
            $path = $copy->originalPath ?? '';
            if (!NfoWriteGate::names($path) || LongNamePolicy::exactNameRefusal($path) !== '') {
                continue;
            }
            if (file_exists(WindowsLongPath::forPhp($path))) {
                $this->logger->info(LogText::path($path) . ' stays in the trash, because another file stands at its path.', LogCategory::forClass(self::class));
                continue;
            }
            $source = $this->locations->resolveEntry($copy->trashPath);
            if ($source === null) {
                continue;
            }
            $moved = $this->fileTransfer->move($source, $path, new TransferOptions(preserveMtime: true, label: 'restore'))->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                continue;
            }
            $this->copies->delete([$copy->id])->log($this->resultHandler, __METHOD__);
            $this->lifecycle->restoreTrashedWithAt($path)->log($this->resultHandler, __METHOD__);
            $restored[] = $path;
        }

        return $restored;
    }
}
