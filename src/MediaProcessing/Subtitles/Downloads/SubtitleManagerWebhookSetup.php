<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads and writes the one webhook a subtitle manager calls after it writes or deletes a
 * subtitle, which is how a Tabularr trigger learns of each download.
 *
 * Bazarr keeps a single address for it, so writing Tabularr's trigger there replaces whatever
 * address was set before, and the caller asks the person first when that address is not
 * Tabularr's.
 */
interface SubtitleManagerWebhookSetup extends ConnectionPort
{
    /**
     * The webhook the service holds now, or null when it calls none.
     *
     * @return Result<SubtitleManagerWebhook|null>
     */
    public function installed(Connection $connection): Result;

    /**
     * Saves the trigger's address and its token in the service and turns the webhook on.
     *
     * @return Result<null>
     */
    public function install(Connection $connection, string $url, #[\SensitiveParameter] string $token): Result;
}
