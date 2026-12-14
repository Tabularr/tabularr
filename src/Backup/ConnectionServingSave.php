<?php

declare(strict_types=1);

namespace App\Backup;

use App\Library\Libraries\ServedConnection;

/**
 * Brackets a save of connections and libraries, so a restore and a settings bundle import start
 * a connection unfilled on each library it starts serving, as a settings page save does, owe a
 * metadata provider the save turned on every title it holds no answer for, and date the files and
 * merge the titles of a connection the save turned on or off.
 *
 * The settings pages call the same two methods around their saves. The interface lives here
 * because `App\Backup` sits below `App\Web`, and `App\Web\Services\ConnectionFirstFill`
 * implements it. See docs/LIBRARY_SCAN_CONTRACT.md "A connection added after a library's first
 * scan".
 */
interface ConnectionServingSave
{
    /**
     * What each connection serves before the save, and each metadata provider that can answer,
     * for {@see afterSave()}, or null when it cannot be read.
     *
     * @return list<ServedConnection>|null
     */
    public function beforeSave(): ?array;

    /**
     * Starts each connection unfilled on the libraries the save made it serve, queues the Update
     * of each connection that served no library before, owes each metadata provider the save turned
     * on its unanswered titles and queues Get Latest from it, and queues the dating of the files and
     * the merge of the titles the save left waiting, as {@see queueConnectionUseRuns()} does.
     *
     * @param list<ServedConnection>|null $before
     * @return list<string> the names of the queued tasks
     */
    public function afterSave(?array $before): array;

    /**
     * Queues Rebuild File Added Dates when the files of a media server turned on or off wait for
     * their date, and then Rebuild Title Metadata over only the titles waiting for a merge, when any
     * is, for a save that compares no connection's libraries, such as a restore that brought no
     * settings.
     */
    public function queueConnectionUseRuns(): void;
}
