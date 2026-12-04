<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;

/**
 * Asks the filesystem about a list of paths without letting a path that does not answer hold
 * the caller inside a system call.
 *
 * A stat on a hard NFS mount whose server has gone waits in the kernel until the server
 * answers, and a process waiting there cannot log, update its job or notice anything. The
 * asking therefore happens where a silent path can hold it, and the caller keeps control: it
 * hears about each silence and decides whether to keep waiting. Measured on Debian 13 with
 * the share cut on 2026-10-10: a scan worker sat in `lstat` for 15.5 min before its first
 * log line.
 *
 * An answer is any answer, a directory, a missing path or an error such as a stale handle.
 * What the answer was is left to the caller's own call once the path has answered, because
 * a path that answered once answers again at once.
 */
interface PathAnswerProbe
{
    /**
     * Asks about each path in turn and says which had not answered when the asking stopped.
     *
     * `$onSilence` is called once the path being asked has been silent for `$patienceSeconds`,
     * and again each time another `$patienceSeconds` pass, with that path and how long it has
     * been silent. Returning true keeps waiting and false stops asking. A path not yet asked
     * when the asking stops is unanswered as well, because nothing is known about it.
     *
     * The patience counts once the child has started, and the child has `$startSeconds` to
     * start. One that has not started by then leaves every path unchecked. A web request
     * passes its patience, so it waits at most twice its patience.
     *
     * @param list<string> $paths
     * @param \Closure(string, float): bool $onSilence
     */
    public function await(
        array    $paths,
        float    $patienceSeconds,
        \Closure $onSilence,
        float    $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ): PathAnswers;
}
