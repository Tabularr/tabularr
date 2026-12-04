<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Asks a subtitle manager to sync a subtitle it downloaded with the video's sound, and reads
 * whether that sync has ended.
 *
 * Bazarr runs ffsubsync for it, which reads the whole video's sound and takes about a minute on
 * an episode. Bazarr queues the sync and answers at once, from 1.5.4 on, and calls no webhook
 * after it, so a caller asks with {@see resync()} and then reads {@see progress()} until the
 * service has written its sync into its history or has no sync left to run.
 */
interface SubtitleResync extends ConnectionPort
{
    /**
     * Asks the service to sync the subtitle the lookup names.
     *
     * @return Result<SubtitleResyncTicket> what the service held before it was asked, which
     *         {@see progress()} compares against; a ticket whose outcome is not `Found` sent
     *         nothing, and a failure means the service did not answer or refused
     */
    public function resync(Connection $connection, SubtitleDownloadLookup $lookup): Result;

    /**
     * Whether the sync the ticket asked for has ended, and what it did.
     *
     * @return Result<SubtitleResyncProgress> a failure when the service did not answer
     */
    public function progress(Connection $connection, SubtitleDownloadLookup $lookup, SubtitleResyncTicket $ticket): Result;
}
