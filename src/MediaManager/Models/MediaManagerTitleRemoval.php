<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One title's removal from its media manager, resolved before any of its files moves.
 *
 * {@see \App\MediaManager\MediaManagerTitleRemover::plan()} returns it, and
 * {@see \App\MediaManager\MediaManagerTitleRemover::remove()} sends it. Only the adapter that
 * planned it reads what else it carries, so a caller routes it by {@see type()}.
 */
interface MediaManagerTitleRemoval
{
    /** The connection type whose media manager holds the title. */
    public function type(): string;

    /** The title's folder path. */
    public function titlePath(): string;

    /** The product name a log line or a file report uses, as `Lidarr`. */
    public function serviceName(): string;
}
