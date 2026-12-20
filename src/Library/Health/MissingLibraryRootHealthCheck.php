<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Model\Library;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryRootWriteVerifier;
use Override;

/**
 * Reports the configured library paths that do not exist.
 *
 * A scan skips such a root with a warning and the watcher logs one, and both scroll away on
 * the Events page, so without this Status says nothing while a whole library goes unscanned.
 * A root whose share does not answer is UnreachableRootHealthCheck's, and this is the root
 * that answered that it is not there.
 *
 * On a Windows service install, a root whose whole drive is invisible is its own item, naming
 * each library, because that drive is a letter from the user's sign-in rather than a missing
 * folder, and the fix is a share path or the other install shape. docs/NETWORK_STORAGE.md
 * "The rule: a service has no drive letters" explains it.
 *
 * A root Windows keeps the app's account out of is also its own item, read only or not,
 * because PHP reports it as missing and the fix is a permission. On the Windows service that
 * fix is running Setup again, which {@see ServiceFolderAdvice} words.
 *
 * It reads and never stats. {@see \App\Library\Access\LibraryRootPresenceDuty} records
 * the Missing rows at runner start and every minute, so the item clears within a minute of
 * the folder appearing.
 */
final class MissingLibraryRootHealthCheck implements HealthCheck
{
    public const string KEY = 'library.missing_roots';

    /** The item for library paths on a drive letter the Windows service cannot see. */
    public const string SERVICE_DRIVE_KEY = 'library.service_drive_letters';

    /** The item for library paths Windows does not let the app open. */
    public const string REFUSED_KEY = 'library.refused_roots';

    /** The item for library paths that name no folder. */
    public const string BLANK_KEY = 'library.blank_paths';

    public function __construct(
        private readonly DirectoryWriteProbeRepository $probes,
        private readonly LibraryRegistry               $libraryRegistry,
        private readonly ResultHandler                 $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $blank = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            if ($library->refusedPaths !== []) {
                $blank[] = $library->id;
            }
        }
        $blankIssues = $blank === [] ? [] : [$this->blankIssue($blank)];
        $recordsResult = $this->probes->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return [...$blankIssues, HealthIssue::notChecked(self::KEY, 'Could not check whether the library folders are there', 'the results of its write tests', 'a library folder is missing')];
        }

        $owners = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->path !== '') {
                    $owners[PathNormalizer::normalize($libraryPath->path)] = $library->name !== '' ? $library->name : $library->id;
                }
            }
        }

        $service = InstallShape::current() === InstallShape::Service;
        $missing = [];
        $invisible = [];
        $refused = [];
        foreach ($recordsResult->getValue() as $path => $record) {
            if ($record->kind === WriteProbeKind::Library
                && $record->detail === DirectoryWriteProbe::REFUSED_DETAIL
                && isset($owners[$path])) {
                $refused[] = $path;
                continue;
            }
            if ($record->kind !== WriteProbeKind::Library
                || $record->status !== WriteProbeStatus::Missing
                || !isset($owners[$path])) {
                continue;
            }
            if ($service && $record->detail === LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL) {
                $invisible[] = [$owners[$path], PathNormalizer::forDisplay($path)];
            } else {
                $missing[] = PathNormalizer::forDisplay($path);
            }
        }

        $issues = $blankIssues;
        if ($missing !== []) {
            $issues[] = $this->missingIssue($missing);
        }
        if ($invisible !== []) {
            $issues[] = $this->serviceDriveIssue($invisible);
        }
        if ($refused !== []) {
            $issues[] = $this->refusedIssue($refused);
        }

        return $issues;
    }

    /** @param non-empty-list<string> $libraryIds */
    private function blankIssue(array $libraryIds): HealthIssue
    {
        $count = count($libraryIds);

        return new HealthIssue(
            key        : self::BLANK_KEY,
            severity   : HealthSeverity::Warning,
            title      : $count === 1 ? 'A library path names no folder' : CountFormatter::format($count) . ' libraries have a path that names no folder',
            message    : Library::blankPathRefusal(ListWords::firstAndMore($libraryIds)) . '. Scans skip '
                . ($count === 1 ? 'it' : 'those paths') . ', and what Tabularr indexed stays as it was. Correct the path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.',
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }

    /** @param non-empty-list<string> $missing */
    private function missingIssue(array $missing): HealthIssue
    {
        $count = count($missing);
        $list = ListWords::firstAndMore($missing);

        return new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Warning,
            title      : $count === 1 ? 'A library folder does not exist' : CountFormatter::format($count) . ' library folders do not exist',
            message    : sprintf(
                '%s %s not exist, so scans skip %s and what Tabularr indexed from %s stays as it was.'
                . ' Mount the share or correct the path in ' . NameMark::of(SettingsPath::Libraries->value) . '. This clears within'
                . ' a minute of the folder appearing.',
                $list,
                $count === 1 ? 'does' : 'do',
                $count === 1 ? 'it' : 'them',
                $count === 1 ? 'it' : 'them',
            ),
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }

    /**
     * The library folders Windows does not let the app open.
     *
     * @param non-empty-list<string> $refused Normalized paths.
     */
    private function refusedIssue(array $refused): HealthIssue
    {
        $count = count($refused);
        $advice = ServiceFolderAdvice::forPaths($refused, InstallShape::current());

        return new HealthIssue(
            key        : self::REFUSED_KEY,
            severity   : HealthSeverity::Warning,
            title      : $count === 1
                ? 'Windows does not let Tabularr open a library folder'
                : 'Windows does not let Tabularr open ' . CountFormatter::format($count) . ' library folders',
            message    : sprintf(
                'Windows refuses Tabularr at %s or a folder above %s, so scans skip %s and what'
                . ' Tabularr indexed from %s stays as it was. %s This clears within a minute of Tabularr'
                . ' being let in.',
                ListWords::firstAndMore(array_map(PathNormalizer::forDisplay(...), $refused)),
                $count === 1 ? 'it' : 'them',
                $count === 1 ? 'it' : 'them',
                $count === 1 ? 'it' : 'them',
                $advice !== '' ? $advice : 'Give the account Tabularr runs as access to '
                    . ($count === 1 ? 'it' : 'them') . ' in the Security tab of the folder\'s properties.',
            ),
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }

    /**
     * The libraries a Windows service cannot see, each named with its path.
     *
     * @param non-empty-list<array{string, string}> $invisible Library name and displayed path.
     */
    private function serviceDriveIssue(array $invisible): HealthIssue
    {
        $libraries = count(array_unique(array_column($invisible, 0)));
        $paths = count($invisible);
        $list = ListWords::firstAndMore(array_map(
            static fn(array $entry): string => $entry[0] . ' at ' . $entry[1],
            $invisible,
        ));

        return new HealthIssue(
            key        : self::SERVICE_DRIVE_KEY,
            severity   : HealthSeverity::Warning,
            title      : $libraries === 1
                ? 'The Windows service cannot see a library'
                : 'The Windows service cannot see ' . CountFormatter::format($libraries) . ' libraries',
            message    : sprintf(
                '%s %s to your Windows sign-in, such as a mapped network drive, and the Windows'
                . ' service runs outside it, so scans skip %s. Change each path to the share itself in'
                . ' ' . NameMark::of(SettingsPath::Libraries->value) . ', such as \\\\server\\share\\Movies, or run Setup again and'
                . ' choose %s.',
                $list,
                $paths === 1 ? 'is on a drive letter that belongs' : 'are on drive letters that belong',
                $paths === 1 ? 'it' : 'them',
                NameMark::of(PathReachability::ACCOUNT_CHOICE),
            ),
            actionUrl  : '/settings/libraries',
            actionLabel: 'Review Library Paths',
        );
    }
}
