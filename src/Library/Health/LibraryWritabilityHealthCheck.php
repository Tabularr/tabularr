<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Registry\LibraryRegistry;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use Override;

/**
 * Reports the library paths the last scan could read and could not write.
 *
 * It is the counterpart of {@see \App\Library\Scanner\UnreadableLibraryPathHealthCheck},
 * and it exists for the same reason: an install where the app's uid owns nothing under the
 * media folder scans perfectly, reports perfectly, and refuses every task that would change a
 * file, one task at a time, in a job log. This is that fault stated once, where someone asks
 * whether anything is wrong.
 *
 * It offers both fixes, because both are legitimate. A share the app was never meant to write
 * is a library the user marks read only, and a share it was meant to write is a permissions
 * problem. The app cannot tell them apart from this side, so the row does not guess.
 *
 * On a Linux package it names the account and the group that own each folder and gives
 * the two commands that put the service account in that group, because that is the whole fix
 * there. A container and a Windows install keep the general advice. Naming the owning account
 * stats the folder, which a health check may do.
 *
 * A path that takes new files and refuses their delete gets a row of its own. A share's
 * permission refuses it on every install, so the group advice does not fit it.
 *
 * It reads and never probes. These are library roots, and a check runs on the request path
 * behind the topbar badge. Saving the library path wrote the row.
 *
 * It is sticky and clears four ways: a save of the path that writes a writable verdict, the
 * recheck {@see \App\Library\Access\RefusedLibraryRecheckDuty} runs at start and every
 * 10 minutes, marking the path read only, which drops the row, or setting Library Access to
 * read only, which silences the whole check. None needs dismissing, because the row is true
 * until someone changes something.
 */
final class LibraryWritabilityHealthCheck implements HealthCheck
{
    public const string KEY = 'library.not_writable';

    /** The key of the row for library paths that take new files and refuse their delete. */
    public const string UNDELETABLE_KEY = 'library.not_deletable';

    public function __construct(
        private readonly DirectoryWriteProbeRepository $probes,
        private readonly LibraryRegistry               $libraryRegistry,
        private readonly FolderAccessAdvice            $folderAccessAdvice,
        private readonly ResultHandler                 $resultHandler,
        private readonly WritePolicy                   $writePolicy,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        if ($this->writePolicy->isReadOnly()) {
            // The app writes nothing into a library, so a refused write is not a fault.
            return [];
        }

        $recordsResult = $this->probes->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check whether the libraries can be written', 'the results of its write tests', 'it can write to the libraries')];
        }

        $reportable = $this->reportablePaths();
        $refused = [];
        $undeletable = [];
        foreach ($recordsResult->getValue() as $path => $record) {
            // A measured refusal about a library the app is still meant to write, and nothing
            // else. Never probed means allowed, a skipped probe is not a measurement, and a
            // missing directory is MissingLibraryRootHealthCheck's rather than this one.
            // A folder Windows does not let the app open at all is MissingLibraryRootHealthCheck's
            // refused item, because a scan cannot read it either.
            if ($record->kind !== WriteProbeKind::Library
                || $record->status !== WriteProbeStatus::NotWritable
                || $record->detail === DirectoryWriteProbe::REFUSED_DETAIL
                || !isset($reportable[$path])) {
                continue;
            }

            if ($record->detail === DirectoryWriteProbe::UNDELETABLE_DETAIL) {
                $undeletable[] = $path;
            } else {
                $refused[] = $path;
            }
        }

        $issues = [];
        if ($refused !== []) {
            $issues[] = $this->refusedIssue($refused);
        }
        if ($undeletable !== []) {
            $issues[] = $this->undeletableIssue($undeletable);
        }

        return $issues;
    }

    /**
     * The row for library paths that refuse a delete and take new files. The advice is the
     * same on every install, because the share's own permission is what refuses.
     *
     * @param non-empty-list<string> $paths
     */
    private function undeletableIssue(array $paths): HealthIssue
    {
        $count = count($paths);
        $list = ListWords::namedAndMore(array_map(PathNormalizer::forDisplay(...), array_slice($paths, 0, ListWords::LISTED)), $count);
        $advice = ServiceFolderAdvice::forPaths($paths, InstallShape::current(), refusesDelete: true);

        return new HealthIssue(
            key        : self::UNDELETABLE_KEY,
            severity   : HealthSeverity::Warning,
            title      : $count === 1
                ? 'Tabularr cannot delete files in a library'
                : 'Tabularr cannot delete files in ' . $count . ' libraries',
            message    : sprintf(
                'Tabularr can add files to %s but not delete them, so tasks that replace, move, or'
                . ' delete files there will not run. %s Mark the library read only in ' . SettingsPath::Libraries->value
                . ' if Tabularr should not write to it. The test files Tabularr could not'
                . ' remove start with .write-probe- and are safe to delete. Tabularr checks again when'
                . ' it starts and every 10 minutes.',
                $list,
                $advice !== ''
                    ? $advice
                    : 'Give the account Tabularr uses there permission to delete files, such as Modify'
                        . ' on a Windows share.',
            ),
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }

    /**
     * The row for library paths a write refused outright.
     *
     * @param non-empty-list<string> $refused
     */
    private function refusedIssue(array $refused): HealthIssue
    {
        $count = count($refused);
        $listed = array_slice($refused, 0, ListWords::LISTED);
        $list = ListWords::namedAndMore(array_map($this->describe(...), $listed), $count);

        return new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Warning,
            title      : $count === 1
                ? 'A library cannot be written'
                : $count . ' libraries cannot be written',
            message    : $this->folderAccessAdvice->isLinuxPackage()
                ? $this->packageMessage($list, $listed)
                : $this->serviceMessage($list, $refused) ?? sprintf(
                    'Tabularr cannot write to %s, so tasks that change files there will not run.'
                    . ' Mark the library read only in ' . SettingsPath::Libraries->value . ' if that is what you'
                    . ' want, or check ownership and permissions. In a container, Tabularr also'
                    . ' needs to be a member of the group that owns the files. Tabularr checks'
                    . ' again when it starts and every 10 minutes.',
                    $list,
                ),
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }

    /**
     * The message on the Windows service when a refused path is a local folder, whose fix is
     * running Setup again, or null to keep the general advice.
     *
     * @param list<string> $paths
     */
    private function serviceMessage(string $list, array $paths): ?string
    {
        $advice = ServiceFolderAdvice::forPaths($paths, InstallShape::current());
        if ($advice === '') {
            return null;
        }

        return sprintf(
            'Tabularr cannot write to %s, so tasks that change files there will not run. %s Mark the'
            . ' library read only in ' . SettingsPath::Libraries->value . ' if Tabularr should not write to it. Tabularr'
            . ' checks again when it starts and every 10 minutes.',
            $list,
            $advice,
        );
    }

    /** A refused path as the message shows it, with its owner and group on a Linux package. */
    private function describe(string $path): string
    {
        $display = PathNormalizer::forDisplay($path);
        if (!$this->folderAccessAdvice->isLinuxPackage()) {
            return $display;
        }

        $owner = $this->folderAccessAdvice->ownerAndGroup($path);

        return $owner === '' ? $display : $display . ' (owned by ' . $owner . ')';
    }

    /**
     * The message on a Linux package: the commands that join the folders' groups, or what
     * is left to fix when the service already holds them.
     *
     * @param list<string> $paths
     */
    private function packageMessage(string $list, array $paths): string
    {
        $message = sprintf('Tabularr cannot write to %s, so tasks that change files there will not run.', $list);
        $joinAdvice = $this->folderAccessAdvice->joinCommands($this->folderAccessAdvice->groupsToJoin($paths));
        $message .= $joinAdvice !== ''
            ? ' ' . $joinAdvice . ' This warning clears once Tabularr restarts and can write there.'
            : ' Tabularr already belongs to the group that owns it, so that group needs write access.'
                . ' This warning clears within 10 minutes of the fix.';

        return $message . ' Mark the library read only in ' . SettingsPath::Libraries->value . ' if Tabularr should not write to it.';
    }

    /**
     * The configured library paths this check may report on, keyed for lookup.
     *
     * The configuration decides, not the record, for two reasons. A path removed from the
     * configuration leaves its row behind, and a row is not a reason to keep warning about
     * storage the app was told to forget. A path marked read only anywhere but the path dialog
     * keeps its row until the path is next saved there, and the setting is the newer fact, so honoring
     * it here is what makes the row clear the moment the user picks one of the two fixes the
     * message offers.
     *
     * @return array<string, true>
     */
    private function reportablePaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if (!$libraryPath->readOnly && $libraryPath->path !== '') {
                    $paths[PathNormalizer::normalize($libraryPath->path)] = true;
                }
            }
        }

        return $paths;
    }
}
