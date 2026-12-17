<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads whether a media manager keeps a series' episodes in a folder for each season, which Sonarr
 * calls Use Season Folders and holds for each series on its own.
 *
 * {@see MediaManagerSeasonFolderSources} holds one service per type that has the setting, and Move
 * Episodes into Season Folders asks it before it moves an episode of a series the media manager
 * holds, so a series the media manager keeps in one folder stays as it is.
 */
interface MediaManagerSeasonFolderSource extends ConnectionPort
{
    /**
     * Whether the media manager keeps the episodes of the series at a title folder in season
     * folders. A no-op says the media manager does not hold the series, and a failure says that it
     * did not answer or answered no setting.
     *
     * @return Result<bool>
     */
    public function usesSeasonFolders(string $titlePath): Result;
}
