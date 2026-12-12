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
 * allowed, and a walk, a PATH probe or an uncached remote call is not.
 *
 * A check whose own read fails, such as a query that errors or a record that cannot be read,
 * returns the one muted row {@see HealthIssue::notChecked()} builds, which says what Tabularr
 * could not check, and never an empty list, because an empty list from every check is what
 * Settings, Status reads as "No problems detected." A check returns no issues only when it
 * read its source and found nothing, or when it has nothing to look at, such as a check of the
 * connections while none is set up. The row is muted rather than a warning, because the fault
 * it cannot rule out may not be there, and a failed read is already an Events row.
 */
interface HealthCheck
{
    /**
     * The faults this check can see right now, the muted row of {@see HealthIssue::notChecked()}
     * when it could not read what it looks at, or an empty list when it read it and all is well.
     *
     * @return list<HealthIssue>
     */
    public function issues(): array;
}
