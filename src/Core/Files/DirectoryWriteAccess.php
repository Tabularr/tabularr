<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The one question a feature asks before it uses a directory the app owns.
 *
 * It is the read half of {@see DirectoryWriteProbeRepository}, which implements it, split out
 * for the reason {@see WritePolicy} is split from the authority that decides it: the player,
 * the backup task, trash and the output temp path each want an answer and none of them wants
 * a database. Depending on the question keeps the refusal sites testable without a store, and
 * keeps them from reaching for {@see DirectoryWriteProbe} and probing on the request path.
 */
interface DirectoryWriteAccess
{
    /**
     * The recorded reason this directory cannot be written, or null when it can be.
     *
     * Null is the answer for every case that is not a measured refusal, including a directory
     * nothing has ever probed. An empty string is still a refusal, and means the probe
     * recorded no reason of its own.
     */
    public function notWritableDetail(string $path): ?string;
}
