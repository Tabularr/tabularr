<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Rejects a subtitle a subtitle manager downloaded: the service deletes the file, records the
 * subtitle so no later search downloads it again, and searches for another one.
 *
 * Bazarr calls this blacklisting, and its History page offers it on every download. A delete
 * made in Tabularr alone leaves the subtitle wanted in the service, so its next search can
 * download the same file again, which is why the person's Delete and Blacklist goes through the
 * service. A later direct connection to a subtitle provider can answer the same port, which is
 * why it is named for what it does and not for the service.
 */
interface SubtitleRejection extends ConnectionPort
{
    /**
     * Rejects the subtitle the lookup names, as the service recorded its download.
     *
     * @return Result<SubtitleDownloadOutcome> `Found` when the service rejected it, `NotListed`
     *         when its history holds no download of the subtitle, and `OtherIds` when it holds the
     *         download under other ids than Tabularr holds for the video, in which case nothing is
     *         sent; a failure when the service did not answer or refused
     */
    public function reject(Connection $connection, SubtitleDownloadLookup $lookup): Result;
}
