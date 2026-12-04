<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * One source of {@see HealthIssue}s.
 *
 * An implementation lives in the domain it inspects. The external-tool check sits next to
 * {@see \App\Core\Process\ToolLocator} and the schema check next to the migrator, rather
 * than in a `Health\Checks\` bucket that would reach into every domain to do its job.
 * {@see SystemHealthService} is the only thing that knows the full list, and the
 * composition root hands it that list.
 *
 * A check is cheap and never throws. It runs on the request path behind the topbar badge,
 * so it may stat files and may not spawn a process, open a socket, or run a query that
 * would hang the topbar. A bounded indexed aggregate against an already-open connection is
 * allowed, and a walk, a PATH probe or an uncached remote call is not. A check that cannot
 * determine an answer returns no issues, because reporting an undetermined answer as a
 * fault would make the health list the thing that needs debugging.
 */
interface HealthCheck
{
    /**
     * The faults this check can see right now, or an empty list when all is well.
     *
     * @return list<HealthIssue>
     */
    public function issues(): array;
}
