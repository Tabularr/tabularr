<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\ValueObjects\ScanGates;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Response;

/**
 * Launches library and folder scans for the UI's scan controls and for `/api/v1`, so a scan
 * started from either behaves the same.
 */
final class LibraryScanService
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly LibraryAffinityRefresh $libraryAffinityRefresh,
        private readonly TaskHandler       $taskHandler,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly TaskRegistry      $taskRegistry,
    ) {}

    /**
     * Recomputes library affinities when a library path moved, resolves active paths and
     * launches a scan task. It returns a JSON Response the controller forwards directly.
     *
     * @param list<int>|null $libraryIds the libraries whose paths one task scans, and null
     *        means every library
     * @param string|null $scopedPath When given, scan this directory instead of the
     *        library's paths. The caller has resolved it from a library_paths row. See
     *        LibraryMaintenanceController::resolveActionScope(). It is used as it arrives,
     *        and the affinity recompute and the response shape stay shared with the
     *        library-wide path.
     */
    public function queueScansForPaths(?array $libraryIds, ?ScanGates $gates = null, ?string $scopedPath = null): Response
    {
        $paths = $this->scopePaths($libraryIds, $scopedPath);
        if ($paths->isFailure()) {
            $this->logger->notice('queueScansForPaths refused the scope: ' . $paths->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($paths)], $paths->isInvalidArgumentFailure() ? 400 : 500);
        }

        return $this->buildResponse($paths->getValue(), $this->launch($paths->getValue(), $gates, self::triggerSourceFor($libraryIds)));
    }

    /**
     * Launches one scan of the libraries, or of `$scopedPath` alone, as
     * {@see queueScansForPaths()} does, and answers the queued job. An invalid-argument
     * failure says the scope has no path or the task engine refused the launch, and a no-op
     * says a scan already holds those paths.
     *
     * @param list<int>|null $libraryIds
     * @return Result<ScanLaunch>
     */
    public function launchForLibraries(?array $libraryIds, ?ScanGates $gates, ?string $scopedPath, ?string $triggerSource = null): Result
    {
        $paths = $this->scopePaths($libraryIds, $scopedPath);
        if ($paths->isFailure()) {
            return $paths;
        }

        return $this->launch($paths->getValue(), $gates, $triggerSource ?? self::triggerSourceFor($libraryIds));
    }

    /**
     * Launches one scan of the named folders, the context menu's Scan Folders and a title's
     * rescan. The folders are used as given, trimmed and without blanks, and a list with no
     * folder is an invalid-argument failure, because the task reads no target as its whole
     * scope.
     *
     * @param list<string> $paths
     * @param array<int, string> $decidedTitles The titles a person's decision on Metadata Matches queued the scan for, each with its folder, keyed by title id, whose media servers the scan asks to refresh each title once it ends.
     * @return Result<ScanLaunch>
     */
    public function launchForFolders(array $paths, ScanGates $gates, string $triggerSource, array $decidedTitles = []): Result
    {
        $paths = array_values(array_unique(array_filter(array_map(trim(...), $paths), static fn(string $path): bool => $path !== '')));
        if ($paths === []) {
            return Result::invalidArgumentFailure('No folder paths provided.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug(sprintf(
            'launchForFolders gates=%s paths=%s',
            LogText::name($gates->presetName()),
            CountFormatter::format(count($paths)),
        ), LogCategory::forClass(self::class));

        return $this->launch($paths, $gates, $triggerSource, $decidedTitles);
    }

    /**
     * Recomputes library affinities when a library path moved and resolves the paths one scan
     * covers.
     *
     * @param list<int>|null $libraryIds
     * @return Result<list<string>>
     */
    private function scopePaths(?array $libraryIds, ?string $scopedPath): Result
    {
        // Release the PHP session lock BEFORE the affinity recompute, not after.
        //
        // TaskHandler::launch() also does this, and its release comes too late to protect
        // anything here, because this method does its heaviest work on the way to that
        // call. PHP's files session handler holds an exclusive lock from session_start(),
        // which WebKernel::handle() performs for every request before routing, until the
        // session is closed. So for as long as this method runs, every other request
        // carrying the same PHPSESSID, page navigations, the scan-button poll and HTMX
        // partials, sits blocked in session_start(). Clicking "Scan Libraries" then freezes
        // the whole app for that browser until the response is sent, which is why the
        // freeze appears to lift when the spawned worker logs its first line: that is when
        // this request ends.
        //
        // Nothing below writes to $_SESSION, so closing here is safe; reads still work.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $affinityResult = $this->libraryAffinityRefresh->recomputeIfPathsMoved();
        $this->resultHandler->log($affinityResult, __METHOD__);
        if ($affinityResult->isFailure()) {
            return $affinityResult;
        }

        $scopedTrimmed = $scopedPath !== null ? trim($scopedPath) : '';
        $pathsTrimmed = $scopedTrimmed !== ''
            ? Result::successWithArray([$scopedTrimmed])
            : $this->resolveTrimmedPaths($libraryIds);
        if ($pathsTrimmed->isFailure()) {
            $this->logger->notice('resolveTrimmedPaths refused the scope: ' . $pathsTrimmed->getMessage(), LogCategory::forClass(self::class));
            return $pathsTrimmed;
        }

        $this->logger->debug(sprintf(
            'scopePaths libraryIds=%s path=%s paths=%s',
            self::describeLibraries($libraryIds),
            $scopedTrimmed !== '' ? $scopedTrimmed : 'ALL',
            CountFormatter::format(count($pathsTrimmed->getValue())),
        ), LogCategory::forClass(self::class));

        return $pathsTrimmed;
    }

    /** @param list<int>|null $libraryIds */
    private static function triggerSourceFor(?array $libraryIds): string
    {
        return $libraryIds === null ? 'scan-all' : 'manual';
    }

    /** @param list<int>|null $libraryIds */
    private static function describeLibraries(?array $libraryIds): string
    {
        return $libraryIds !== null ? implode(',', $libraryIds) : 'ALL';
    }

    /**
     * The libraries' active paths, trimmed, without blanks and repeats. An empty scope is an
     * invalid-argument failure.
     *
     * @param list<int>|null $libraryIds
     * @return Result<list<string>>
     */
    private function resolveTrimmedPaths(?array $libraryIds): Result
    {
        $pathsResult = $this->libraryRepository->listActivePaths($libraryIds);
        $this->resultHandler->log($pathsResult, __METHOD__);
        if ($pathsResult->isFailure()) {
            $this->logger->warning('listActivePaths failed: ' . $pathsResult->getMessage(), LogCategory::forClass(self::class));
            return $pathsResult;
        }

        $paths = $pathsResult->getValue();
        if ($paths === []) {
            $this->logger->notice('No active paths for libraryIds=' . self::describeLibraries($libraryIds), LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure('No library paths configured for scan.', LogLevel::Notice);
        }

        $trimmed = array_values(array_unique(array_filter(
            array_map(static fn($p) => trim(Cast::toString($p)), $paths),
            static fn($p) => $p !== '',
        )));
        if ($trimmed === []) {
            $this->logger->notice('All paths filtered out for libraryIds=' . self::describeLibraries($libraryIds), LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure('No valid library paths after filtering.', LogLevel::Notice);
        }

        return Result::successWithArray($trimmed);
    }

    /**
     * Launches the scan task over the paths. A null `$gates` launches a plain scan and names
     * no preset in the payload.
     *
     * @param list<string> $pathsTrimmed
     * @param array<int, string> $decidedTitles
     * @return Result<ScanLaunch>
     */
    private function launch(array $pathsTrimmed, ?ScanGates $gates, string $triggerSource, array $decidedTitles = []): Result
    {
        $gatesString = $gates !== null ? $gates->presetName() : 'scan';
        $payload = [
            'task_key'        => $this->taskRegistry->scanKeyFor($gatesString),
            'target_paths'   => $pathsTrimmed,
            'trigger_source' => $triggerSource,
        ];
        if ($gates !== null) {
            $payload['scan_gates'] = $gatesString;
        }
        if ($decidedTitles !== []) {
            $payload[TaskJob::DECIDED_TITLES_OPTION] = TaskJob::decidedTitlesOption($decidedTitles);
        }
        $this->logger->debug('launch payload: ' . Json::encodeDisplayValue($payload), LogCategory::forClass(self::class));
        $launchResult = $this->taskHandler->launch($payload);
        $this->resultHandler->log($launchResult->asAnswer(), __METHOD__);
        if ($launchResult->isFailureOrNoOp()) {
            return $launchResult;
        }

        /** @var array{job_id?: int, deduplicated?: bool, queued_only?: bool, joined?: bool} $jobData */
        $jobData = $launchResult->getValue();

        return Result::successWithObject(new ScanLaunch(
            Cast::toInt($jobData['job_id'] ?? 0),
            Cast::toBool($jobData['deduplicated'] ?? false),
            Cast::toBool($jobData['queued_only'] ?? false),
            $pathsTrimmed,
            $this->taskRegistry->labelFor($this->taskRegistry->scanKeyFor($gatesString)),
            Cast::toBool($jobData['joined'] ?? false),
        ), 'Scan queued.', LogLevel::Debug);
    }

    /**
     * The JSON answer of a library scan press, with the triggers that refresh the scan
     * controls.
     *
     * @param list<string> $pathsTrimmed
     * @param Result<ScanLaunch> $launchResult
     */
    private function buildResponse(array $pathsTrimmed, Result $launchResult): Response
    {
        if ($launchResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never
            // trips phpstan's ImpossibleCheckType analysis of isFailure().
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                $this->logger->notice('The scan launch failed: ' . $launchResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($launchResult)], 500);
            }
            $this->logger->info('A scan is already running for these paths.', LogCategory::forClass(self::class));
            return JsonResponseHeader::apply(Response::json([
                'ok'    => false,
                'error' => 'Scan already running for these paths.',
                'data'  => ['queued' => [], 'scanned_paths' => $pathsTrimmed],
            ], 409), ['refresh-scan-button' => 'body'], $this->logger);
        }

        $launch = $launchResult->getValue();
        $jobId = $launch->jobId;

        // There are three outcomes and three sentences, and they are not interchangeable.
        // "Queued" means this press added work and "already queued" means it did not, and
        // saying the first for the second is how a user presses a button repeatedly
        // believing nothing is happening. The scan controls stay enabled while a scan runs
        // so actions can be lined up, so the answer to a press says which of the three it
        // got.
        $deduplicated = $launch->deduplicated;
        $queuedOnly = $launch->queuedOnly;
        $pathCount = count($pathsTrimmed);
        $folders = CountFormatter::withNoun($pathCount, 'folder', 'folders');

        if ($deduplicated) {
            $message = 'This scan is already queued as job #' . $jobId . ', so nothing was added.';
        } elseif ($launch->joined) {
            $message = 'Added ' . $folders . ' to the scan already queued as job #' . $jobId . '.';
        } elseif ($queuedOnly) {
            $message = 'Queued a scan of ' . $folders . ' behind the running scan.';
        } else {
            $message = 'Queued a scan of ' . $folders . '.';
        }

        return JsonResponseHeader::apply(Response::json([
            'ok'      => true,
            'message' => $message,
            'data'    => [
                'queued'              => [
                    [
                        'paths'  => $pathsTrimmed,
                        'job_id' => $jobId,
                    ],
                ],
                'queued_count'        => $deduplicated ? 0 : 1,
                'scanned_paths_count' => $pathCount,
                'deduplicated'        => $deduplicated,
                'queued_only'         => $queuedOnly,
            ],
        ]), ['refresh-scan-button' => 'body', 'refresh' => '#sidebar-scan-activity'], $this->logger);
    }
}
