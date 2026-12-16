<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopyRepository;
use App\Library\Models\MediaFile;
use App\Library\Rename\SidecarFiles;

/**
 * The NFO files a restore of a video puts back, which Move to Trash took to the trash with the
 * video as {@see \App\Library\Cleanup\VideoNfoFiles} decides and recorded as copies of it.
 *
 * An NFO file goes back only to a path where nothing stands, because a file there is newer than
 * the one in the trash, and one that stays is still listed in the trash and can be restored there.
 */
class RestoredNfoFiles
{
    public function __construct(
        private readonly TrashCopyRepository $copies,
        private readonly BackupCopyRestorer  $restorer,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * Puts back the NFO files trashed with the video `$version`, whose restore has just put it back.
     *
     * @return list<string> The paths of the NFO files put back.
     */
    public function putBackWith(MediaFile $version, TrashFolder $trashFolder): array
    {
        if (!SidecarFiles::isVideo($version->filename)) {
            return [];
        }
        $found = $this->copies->trashedWith($version->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return [];
        }
        $restored = [];
        foreach ($found->getValue() as $copy) {
            $path = $copy->originalPath ?? '';
            if (!NfoWriteGate::names($path)) {
                continue;
            }
            if (file_exists(WindowsLongPath::forPhp($path))) {
                $this->logger->info(LogText::path($path) . ' stays in the trash, because another file stands at its path.', LogCategory::forClass(self::class));
                continue;
            }
            $back = $this->restorer->restore($copy, $copy->jobId, $copy->taskKey, $trashFolder)->log($this->resultHandler, __METHOD__);
            if ($back->isSuccess()) {
                $restored[] = $path;
            }
        }

        return $restored;
    }
}
