<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Asks whether paths answer, for a caller that asks again on every pass of a loop and must
 * never wait on a path that does not answer.
 *
 * It is the long-lived counterpart of {@see PathAnswerProbe}. A question about a path stays
 * open across calls until the path answers, so a path whose storage is silent is never asked
 * about twice at once, and the questions cannot pile up over a long silence. A path that has
 * answered is asked afresh on the next call, so an answer is never older than one pass.
 *
 * An answer is any answer, as with {@see PathAnswerProbe}. What it was is left to the
 * caller's own call once the path has answered.
 */
interface PathAnswerPoller
{
    /**
     * The paths that have not answered, each with the seconds since it was first asked, and
     * the paths left unchecked because their child did not start in time.
     *
     * The call waits up to `$waitSeconds` for the questions it opens, counted from when each
     * was asked, and not at all for a question an earlier call left open.
     *
     * @param list<string> $paths
     */
    public function silentPaths(array $paths, float $waitSeconds): PathSilences;

    /** Ends every question still open. It is safe to call when none is, and safe twice. */
    public function close(): void;
}
