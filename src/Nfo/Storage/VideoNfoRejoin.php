<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;
use App\Nfo\Scan\NfoRole;

/**
 * Gives what the NFO file beside each of some videos says to the episodes the video stands on now,
 * after something put the video on other episodes without a change on disk, as the Sonarr sync and
 * the placement of a file named by its air date do. It opens no file, and a file that owes a read is
 * joined when it is read.
 */
class VideoNfoRejoin
{
    public function __construct(
        private readonly MediaFileRepository $files,
        private readonly NfoFileRepository $nfoFiles,
        private readonly NfoJoin $nfoJoin,
    ) {}

    /**
     * @param list<int> $fileIds The videos, all of the title in this folder.
     * @return Result<null>
     */
    public function rejoin(string $titlePath, array $fileIds): Result
    {
        $videos = $fileIds === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->files->findLiveFilePathsByIds($fileIds);
        if ($videos->isFailure()) {
            return Result::databaseFailure($videos->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $paths = array_values(array_map(NfoRole::pathNamedAfter(...), $videos->getValue()));
        $rows = $paths === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->nfoFiles->rowsInScope([], $paths);
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($rows->getValue() as $row) {
            if ($row->deleted || $row->owed || $row->role === null) {
                continue;
            }
            $joined = $this->nfoJoin->join($row->id, $row->path, $row->role, $titlePath);
            if ($joined->isFailure()) {
                return $joined;
            }
        }

        return Result::success('The NFO files speak of the episodes of their videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
