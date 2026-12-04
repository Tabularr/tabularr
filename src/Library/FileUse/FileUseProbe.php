<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * One independent way of answering whether something is writing to a file.
 *
 * The composition root orders probes by cost and {@see FileUseInspector} consults them in that
 * order, so a probe is cheap enough to run on every file of a library-sized batch or amortizes
 * its own cost behind a snapshot and a TTL. See {@see \App\Connections\Tdarr\TdarrQueueProbe}.
 *
 * A probe never throws and never blocks. It answers `Free`, `InUse`, or `Unknown` when its
 * source is unreachable.
 */
interface FileUseProbe
{
    /**
     * @param string $path Absolute path of an existing library file.
     */
    public function probe(string $path): FileUseVerdict;
}
