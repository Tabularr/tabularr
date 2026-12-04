<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/** The two signals that place a folder's titles. See docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions". */
enum TitleFolderSignal: string
{
    /** A Sonarr, Radarr or Lidarr root folder directly under the library path. */
    case RootFolder = 'root_folder';

    /** A folder without an id tag holding a subfolder with one. */
    case FolderIds = 'folder_ids';
}
