<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\ListWords;
use Override;

/**
 * Reports the storage roots the app has stopped checking on disk because they answer late.
 *
 * Without it a share that is off is invisible in the interface. Its rows still render, they
 * render as present, and the only trace is a line in the log, so the user reads a table that
 * looks correct about files nothing has looked at.
 *
 * It reads and never probes. {@see UnreachableRootGuard} already paid the timeout that
 * marked the root, and a check runs on the request path behind the topbar badge, so a status
 * page that stats a dead mount is a worse fault than the one it reports. This is the same
 * rule {@see \App\Library\Scanner\UnreadableLibraryPathHealthCheck} states.
 *
 * The guard's marks are per process, so with two FrankenPHP workers this reflects whichever
 * worker served the request. A root that only one worker has met is reported half the time,
 * which is a delay in noticing rather than a wrong answer, because the next page that meets
 * it in the other worker marks it there too.
 *
 * Nothing here is dismissable. The mark expires on its own once the root answers quickly
 * again, so the row clears without anyone acting on it.
 */
final class UnreachableRootHealthCheck implements HealthCheck
{
    public const string KEY = 'storage.unreachable_roots';

    public function __construct(
        private readonly UnreachableRootGuard $guard,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $roots = array_keys($this->guard->markedRoots());
        if ($roots === []) {
            return [];
        }

        $count = count($roots);
        $list = ListWords::firstAndMore($roots);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : $count === 1
                    ? 'A storage location is not responding'
                    : $count . ' storage locations are not responding',
                message    : sprintf(
                    'Files under %s are listed from the database without checking the disk,'
                    . ' so a file that has been deleted or moved there still shows as'
                    . ' present. Check that the server is on and the share is mounted. This'
                    . ' clears on its own once %s responds again.',
                    $list,
                    $count === 1 ? 'it' : 'they',
                ),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Review library paths',
            ),
        ];
    }
}
