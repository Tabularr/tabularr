<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Rename\SidecarFiles;

/**
 * The files that describe a video about to be split and no part of it, so they go to the trash
 * with the original as they are: each file named after it that is no subtitle, such as its NFO
 * file and its thumbnail, and each file in the Jellyfin `.trickplay` folder named exactly after
 * it. A subtitle file is cut with the parts instead, and a folder with any other name stays.
 *
 * Split Multi-Episode Files lists them when it cuts the file, and Accept lists them again before
 * the install, because a media manager or a media server may write one while the split waits.
 */
final class SplitCompanionFiles
{
    /**
     * The companion files of the video at `$videoPath`, from the names its folder holds, the files
     * named after it first in folder order and then the `.trickplay` folder's files.
     *
     * @param list<string> $folderNames The file names in the video's folder.
     * @return list<string>
     */
    public static function of(string $videoPath, array $folderNames): array
    {
        $others = [];
        foreach (SidecarFiles::sidecarNames(basename($videoPath), $folderNames) as $name) {
            if (FileTypeService::getCategory(strtolower(pathinfo($name, PATHINFO_EXTENSION))) !== FileTypeService::CATEGORY_SUBTITLE) {
                $others[] = PathNormalizer::join(dirname($videoPath), $name);
            }
        }

        return [...$others, ...SidecarFiles::trickplayFiles($videoPath)];
    }
}
