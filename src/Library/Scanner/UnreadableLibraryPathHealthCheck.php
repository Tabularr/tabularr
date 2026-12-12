<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reports the folders inside the library that the last scan could not open.
 *
 * It is the third surface of one contract: an incomplete scan never reads as a clean empty one
 * where the user looks. The scan survives a directory it cannot read rather than dying on it,
 * which is right because mixed ownership is the normal state of a NAS, and it is also what
 * makes the situation invisible. The other two surfaces are the run's closing sentence in
 * {@see ScanOutcomeSentence} and the run finishing at warning level in
 * {@see \App\Tasks\Execution\Models\TaskRunSummary}, and both are about one run and both
 * scroll away. This one stays until the fault is fixed, because the Status settings page is
 * where someone asks whether anything is wrong, and on a TrueNAS install with a library root
 * the app's uid could not enter its answer was that no problems were detected.
 *
 * It reads and never probes. These paths are library roots: network mounts, external disks and
 * shares whose server may be off. A check runs on the request path behind the topbar badge, so
 * it does not stat them, because a dead NFS mount answers late rather than false and a status
 * page that hangs the app is a worse fault than the one it reports. The scan wrote down what
 * it found through {@see UnreadableScanPathRepository} and this reads a row.
 *
 * That is also why nothing here needs dismissing. The next scan of the same scope rewrites the
 * record, so fixing the permissions and scanning clears the row, which makes it sticky rather
 * than dismissable, like the other conditions that stay true until someone changes something.
 */
final class UnreadableLibraryPathHealthCheck implements HealthCheck
{
    public const string KEY = 'library.unreadable_paths';

    public function __construct(
        private readonly UnreadableScanPathRepository $paths,
        private readonly ResultHandler                $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $pathsResult = $this->paths->listPaths()->log($this->resultHandler, __METHOD__);
        if ($pathsResult->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check whether the library folders can be read', 'the record of the library folders a scan could not read', 'a scan could not read a library folder')];
        }

        $recorded = array_keys($pathsResult->getValue());
        if ($recorded === []) {
            return [];
        }

        $count = count($recorded);
        $list = ListWords::firstAndMore($recorded);
        // Whether macOS refused the first folder under its privacy controls, asked now because
        // the row outlives the scan. One probe per render, so a share that stopped answering
        // since costs this page one wait rather than one per folder.
        // On the Windows service a local folder that refuses it has one fix, running Setup again.
        $serviceAdvice = ServiceFolderAdvice::forPaths($recorded, InstallShape::current());
        $advice = PathReachability::isPrivacyRefusal($recorded[0])
            ? PathReachability::privacyAdvice($recorded[0], $count)
            : ($serviceAdvice !== '' ? $serviceAdvice : sprintf(
                'Check ownership and permissions on %s. In a container, Tabularr also needs to be a'
                . ' member of the group that owns the files.',
                $count === 1 ? 'it' : 'them',
            ));

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : $count === 1
                    ? 'A library folder could not be read'
                    : $count . ' library folders could not be read',
                // Ownership and permissions rather than a diagnosis, because the app cannot
                // tell a wrong mode from a wrong uid from this side and both fixes are in the
                // same place. The container phrasing is named because chmod alone cannot fix
                // it: an unprivileged LXC or a Docker run needs the app's process added to the
                // media group. A Mac whose privacy controls refused every folder gets the
                // switch to turn on instead, because the mode bits there are already right.
                message    : sprintf(
                    'The last scan could not open %s, so nothing inside %s was indexed and'
                    . ' anything already indexed there was left untouched. %s The next scan'
                    . ' clears this on its own once it can read %s.',
                    $list,
                    $count === 1 ? 'it' : 'them',
                    $advice,
                    $count === 1 ? 'it' : 'them',
                ),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Review Library Paths',
            ),
        ];
    }
}
