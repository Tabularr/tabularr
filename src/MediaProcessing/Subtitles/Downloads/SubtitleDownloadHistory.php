<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads what a subtitle manager recorded when it downloaded a subtitle: the provider it came
 * from, its score, and what about the video it matched.
 *
 * A subtitle manager such as Bazarr keeps a history of each download. A later direct
 * connection to a subtitle provider can answer the same question, which is why the port is
 * named for what it reads and not for the service that answers it.
 */
interface SubtitleDownloadHistory extends ConnectionPort
{
    /**
     * The download that wrote each of the subtitles these lookups name, as the service recorded
     * it, by the key of its lookup. One call answers a whole pass, so the service reads what is the
     * same for every subtitle of the pass once. A subtitle the service stopped answering before it
     * reached is left out of the answer, and is asked about again in a later pass, and so is a
     * subtitle the pass did not reach before `$deadline`, after which it starts no further request.
     *
     * @param array<int, SubtitleDownloadLookup> $lookups
     * @return Result<array<int, SubtitleDownloadAnswer>> a failure when the service did not answer at all
     */
    public function downloadsOf(Connection $connection, array $lookups, ?SubtitleReadDeadline $deadline = null): Result;
}
