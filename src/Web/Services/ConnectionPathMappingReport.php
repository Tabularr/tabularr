<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\LibraryPathSpelling;
use App\Config\Model\PathMapper;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\LocalDirectoryProbe;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;

/**
 * Answers "do these mappings actually work?" from the settings page, before a scan.
 *
 * The candidate mechanism, {@see PathMapper::toLocalCandidates()}, is correct but
 * invisible. A rule that translates nothing looks like a rule that translates everything,
 * and the consequence, blank quality, edition and release-group columns across the whole
 * library, surfaces days later and nowhere near this dialog. The investigation into 1025
 * unmatched files took a full scan, the logs and a live API comparison to reach a
 * conclusion this report gives in one click.
 *
 * It checks the two directions a rule can be wrong.
 *
 *  - The remote half is checked against the folders the service reports. See
 *    {@see ConnectionRootFolderProbe}. A prefix matching no reported folder never fires.
 *  - The local half is checked against `media_files`, and then, only where the index came
 *    back empty, against the filesystem.
 *
 * The index alone cannot answer the question. One source of evidence gives one verdict,
 * files or no files, which collapses two opposite situations into one line. A Sonarr
 * reporting nineteen series folders to an app whose libraries are all movie folders
 * resolves 0 of 19, while the same rules on the same dialog translate 942 files for
 * Radarr. Nothing is wrong there: the folders are not indexed here. Saying so in the
 * vocabulary of failure cannot be fixed by wording, because the missing thing is evidence.
 *
 * So a translated path the index knows nothing about is put to the disk through
 * {@see LocalDirectoryProbe}, which yields the middle verdict.
 *
 * | index | disk | what it means |
 * |-------|------|---------------|
 * | files | any  | the rule works, and this app holds the files |
 * | none  | yes  | the rule is right, and nothing under it is in a library here |
 * | none  | no   | the rule translates to a path this machine does not have |
 *
 * Only the third row is a fault, and it is the only one the reader is asked to act on.
 * Where the disk refuses a path, {@see LocalDirectoryProbe::unreachableReason()} says why.
 * A drive that is not visible to this process is a different repair from a folder that is
 * not there, and on a service install it is the likely one.
 *
 * Probing is skipped wherever the index answered, because a count above zero proves the
 * path, and every probe is memoised for the duration of one report. Nineteen roots against
 * three rules share their prefixes, and a stat on a dead network mount costs a timeout
 * each. The memo is not kept on this object, because the container outlives a request under
 * worker mode and a share coming back has to be observable.
 *
 * Counting uses {@see MediaFileScopeRepository::countLiveFilesByPathPrefix()}, a half-open range
 * on the `file_path` b-tree rather than a `LIKE`, which is the difference between an index
 * seek and a full scan of a several-million-row table. The range is case-sensitive, so every
 * local path is first given the configured spelling of the library path holding it, which is
 * the spelling `media_files` stores. A rule typed `Z:/TV` then counts a library stored as
 * `z:/tv` on Windows.
 *
 * Not `final`, for the same reason {@see ConnectionRootFolderProbe} and
 * {@see \App\Core\Utils\LocalDirectoryProbe} are not: the controller above it has to be
 * testable without a database and a filesystem behind it, and building a real report needs
 * both.
 */
class ConnectionPathMappingReport
{
    public function __construct(
        private readonly ConnectionRegistry       $connectionRegistry,
        private readonly ConnectionRootFolderProbe $rootFolderProbe,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly LocalDirectoryProbe      $directoryProbe,
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @return Result<array{
     *     rules: list<array{remote: string, local: string, files: int, matches_a_reported_folder: bool, on_disk: bool, unreachable: string}>,
     *     roots: list<array{remote: string, candidates: list<array{local: string, files: int, on_disk: bool}>, files: int, on_disk: bool}>,
     *     roots_available: bool,
     *     roots_error: string,
     *     total_matched: int
     * }>
     */
    public function forConnection(string $configKey): Result
    {
        $connection = $this->connectionRegistry->getConnection($configKey);
        if ($connection === null) {
            return Result::invalidArgumentFailure(
                'Unknown connection: ' . $configKey,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $libraryPaths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $libraryPaths[] = $libraryPath->path;
            }
        }
        $mapper = (new PathMapper($connection->pathMappings, $libraryPaths))->withRefusalLog($this->resultHandler, __METHOD__);

        $rootsResult = $this->rootFolderProbe->rootsFor($connection);
        $rootsAvailable = $rootsResult->isSuccess();
        $reportedRoots = $rootsAvailable ? $rootsResult->getValue() : [];

        // There is one memo per report. See the class docblock for why it may not live on
        // `$this`.
        /** @var array<string, bool> $onDisk */
        $onDisk = [];
        // Its counterpart for the explanations, which stat the mount root rather than the
        // path: several dead rules under one unreachable share otherwise pay that share's
        // timeout once each, and a dead SMB mount is where those seconds are longest.
        /** @var array<string, string> $reasons */
        $reasons = [];

        $roots = [];
        /** @var array<string, int> $countedByPrefix */
        $countedByPrefix = [];
        foreach ($reportedRoots as $root) {
            $candidates = [];
            $rootFiles = 0;
            $rootOnDisk = false;
            foreach ($mapper->toLocalCandidates($root) as $candidate) {
                $files = $this->countUnder($candidate);
                // Files prove the path; only an empty answer is worth a stat.
                $exists = $files > 0 || $this->existsOnDisk($candidate, $onDisk);
                $candidates[] = ['local' => $candidate, 'files' => $files, 'on_disk' => $exists];
                $rootFiles += $files;
                $rootOnDisk = $rootOnDisk || $exists;
                $countedByPrefix[PathMapper::normalizePrefix($candidate)] = $files;
            }
            $roots[] = [
                'remote'     => $root,
                'candidates' => $candidates,
                'files'      => $rootFiles,
                // Any route to this folder that exists here makes the folder reachable,
                // and a library split across three mounts is served by whichever one holds
                // it.
                'on_disk'    => $rootOnDisk,
            ];
        }
        $totalMatched = $this->sumWithoutNesting($countedByPrefix);

        $rules = [];
        foreach ($connection->pathMappings as $mapping) {
            $files = $this->countUnder(LibraryPathSpelling::respellUnderRoots($libraryPaths, $mapping['local']) ?? $mapping['local']);
            $exists = $files > 0 || $this->existsOnDisk($mapping['local'], $onDisk);
            $rules[] = [
                'remote'                    => $mapping['remote'],
                'local'                     => $mapping['local'],
                'files'                     => $files,
                // Only meaningful when discovery worked; the editor reads
                // `roots_available` before showing this as a problem.
                'matches_a_reported_folder' => $this->coversAnyRoot($mapping['remote'], $reportedRoots),
                'on_disk'                   => $exists,
                // Carried on the rules and not on every root: the explanation is about the
                // local prefix, so nineteen roots under one bad mount would repeat one
                // sentence nineteen times.
                'unreachable'               => $exists ? '' : $this->unreachableReason($mapping['local'], $reasons),
            ];
        }

        return Result::successWithArray([
            'rules'           => $rules,
            'roots'           => $roots,
            'roots_available' => $rootsAvailable,
            'roots_error'     => $rootsAvailable ? '' : ReaderMessage::of($rootsResult),
            'total_matched'   => $totalMatched,
        ], 'Report built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a translated local path opens as a directory, asked at most once per path
     * per report.
     *
     * @param array<string, bool> $memo
     */
    private function existsOnDisk(string $localPath, array &$memo): bool
    {
        $key = PathMapper::normalizePrefix($localPath);
        if ($key === '') {
            return false;
        }

        // Asked first, a share from a child, so a silent share reads as absent at once and the
        // probe below runs only on storage that has just answered.
        return $memo[$key] ??= $this->rootGuard->directoryExists(preg_match('#^[A-Za-z]:$#', $key) === 1 ? $key . '/' : $key) !== null
            && $this->directoryProbe->exists($key);
    }

    /**
     * The headline file count, counting no file twice.
     *
     * Every count here is a subtree total, and the subtrees are not disjoint. A media
     * server may report nested locations, such as `/media` as one section's folder and
     * `/media/movies` as another's, and a connection may have two rules translating one
     * reported folder to nested local prefixes. Summing every count reports files under the
     * deeper prefix once for it and again for each ancestor, which is how a headline
     * exceeds the size of the library it describes. A prefix contained in another prefix
     * already counted contributes nothing of its own.
     *
     * @param array<string, int> $countedByPrefix normalized prefix => files beneath it
     */
    private function sumWithoutNesting(array $countedByPrefix): int
    {
        $total = 0;
        foreach ($countedByPrefix as $prefix => $files) {
            $nested = false;
            foreach (array_keys($countedByPrefix) as $other) {
                if ($other !== $prefix && $other !== '' && str_starts_with($prefix, $other . '/')) {
                    $nested = true;
                    break;
                }
            }
            if (!$nested) {
                $total += $files;
            }
        }

        return $total;
    }

    /**
     * Why a local prefix could not be reached, asked at most once per prefix per report.
     *
     * @param array<string, string> $memo
     */
    private function unreachableReason(string $localPath, array &$memo): string
    {
        $key = PathMapper::normalizePrefix($localPath);
        if ($key === '') {
            return '';
        }

        return $memo[$key] ??= $this->rootGuard->isMarked($key)
            ? PathReachability::silentMessage($key, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS)
            : $this->directoryProbe->unreachableReason($key);
    }

    /**
     * Live indexed files under a local prefix, or 0 when the count fails.
     *
     * A failed count reads as "nothing here", which is the safe direction: the report
     * would rather understate a working rule than claim files exist behind a query that
     * did not run.
     */
    private function countUnder(string $localPrefix): int
    {
        $result = $this->mediaFileScopeRepository->countLiveFilesByPathPrefix(PathMapper::normalizePrefix($localPrefix));

        return $result->isSuccess() ? $result->getValue() : 0;
    }

    /**
     * Whether a rule's remote prefix relates to any folder the service reported.
     *
     * Either direction counts. A rule can name a parent of a reported folder
     * (`/media` against a reported `/media/movies`), which is the normal way to map a
     * whole tree with one rule, or it can name a folder inside one (`/media/movies/4k`
     * under a reported `/media/movies`), which is how someone splits a single remote
     * tree across two local mounts. Only a prefix unrelated to every reported folder is
     * a prefix that can never fire. A Windows folder compares in any letter case, as the
     * mapper matches it.
     *
     * @param list<string> $roots
     */
    private function coversAnyRoot(string $remotePrefix, array $roots): bool
    {
        $needle = PathMapper::normalizePrefix($remotePrefix);
        if ($needle === '') {
            return false;
        }

        foreach ($roots as $root) {
            $candidate = PathMapper::normalizePrefix($root);
            if ($candidate !== ''
                && (PathNormalizer::isUnderRemoteRoot($candidate, $needle)
                    || PathNormalizer::isUnderRemoteRoot($needle, $candidate))) {
                return true;
            }
        }

        return false;
    }
}
