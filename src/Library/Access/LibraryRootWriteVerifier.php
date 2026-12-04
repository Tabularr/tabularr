<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;

/**
 * Writes into a library root and records what happened, which is what {@see LibraryWriteAccess}
 * later reads.
 *
 * It is the library half of the write verification the boot performs on the app's own
 * directories. A library root is a share whose server may be off, so it is never probed at
 * boot and never on the request path. It is probed when a path is saved on the Libraries
 * page, which is one deliberate action and allowed to be slow.
 * {@see \App\Core\Files\DirectoryWriteProbeRepository} holds the answer and everything
 * downstream reads a row.
 *
 * {@see recheckRefused()} probes again the roots whose last probe was refused, for
 * {@see RefusedLibraryRecheckDuty}. A refused probe creates no file, so it changes nothing in
 * the library and wakes no watcher.
 *
 * A scan never probes. A scan only reads, and the probe's file is a change in the library
 * root that every watcher on it sees. This app's watcher enqueued another scan for it, and a
 * Plex autoscan rescanned the section, so each scan caused the next, every few seconds.
 *
 * It probes the configured library path that owns the saved path rather than the path
 * itself. That is the granularity every reader works at:
 * {@see \App\Library\Access\LibraryWriteAccess} decides per library path, the Libraries
 * page marks a library path that cannot be written, and the health row offers "mark this
 * library read only", which is a per-path setting.
 *
 * A root marked read only is not probed and its row is dropped, and so is every root while
 * Library Access is read only. A user who chose read only has nothing to fix, and a row would
 * report a fault about a directory nobody intends to write. A read-only root that does not
 * exist keeps a Missing row, because a folder that is not there is a fault whatever its
 * access. {@see recheckRefused()} idles while Library Access is read only, and
 * {@see verifyEveryRoot()} probes every root once when it turns to Read and Write.
 *
 * {@see recheckPresence()} records every configured root that does not exist, for
 * {@see LibraryRootPresenceDuty}, which is what MissingLibraryRootHealthCheck reads.
 *
 * Each probe goes through {@see UnreachableRootGuard}, so a share that has already answered
 * too slowly costs no timeout here. A skipped root is recorded as
 * {@see \App\Core\Files\WriteProbeStatus::Unknown} with the guard's reason, which replaces an
 * older verdict, so nothing reports a refusal the storage did not repeat.
 */
class LibraryRootWriteVerifier
{
    /** What a skipped probe records, since the guard's own reason is about the storage root. */
    private const string SKIPPED_DETAIL = 'The storage root answered too slowly to be worth probing, so it was not checked.';

    /** What a missing root records, since no probe ran. */
    private const string MISSING_DETAIL = 'The folder does not exist.';

    /**
     * What a missing root records when the whole drive it is on does not open here.
     * MissingLibraryRootHealthCheck reads it to tell a service's invisible drive letter from a
     * missing folder without a stat of its own.
     */
    public const string DRIVE_INVISIBLE_DETAIL = 'The drive this folder is on is not visible to Tabularr.';

    public function __construct(
        private readonly DirectoryWriteProbe           $directoryWriteProbe,
        private readonly DirectoryWriteProbeRepository $probes,
        private readonly LibraryRegistry               $libraryRegistry,
        private readonly UnreachableRootGuard          $unreachableRootGuard,
        private readonly LoggerInterface               $logger,
        private readonly ResultHandler                 $resultHandler,
        private readonly PathAnswerPoller              $pathAnswerPoller,
        private readonly WritePolicy                   $writePolicy,
    ) {}

    /**
     * Probes the library roots behind `$walkedRoots` and records a verdict for each.
     *
     * It returns nothing and never fails the save. A library that could not be probed, or a
     * verdict that could not be stored, leaves the save untouched, and a missing row reads as
     * writable everywhere.
     *
     * @param list<string> $walkedRoots The paths the caller touched. A path no configured
     *        library owns is ignored, because nothing reads a row about it.
     */
    public function verify(array $walkedRoots): void
    {
        $this->verifyRoots($this->libraryRootsFor($walkedRoots), $this->writePolicy->isReadOnly());
    }

    /**
     * Probes every configured library root once and records a verdict for each, for the save
     * that turns Library Access to Read and Write.
     *
     * The caller has just stored that answer, so the general setting is not asked here. The
     * Config this request booted with still holds the old value until the next request.
     */
    public function verifyEveryRoot(): void
    {
        $roots = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->path !== '') {
                    $roots[$libraryPath->path] = $libraryPath->readOnly;
                }
            }
        }

        $this->verifyRoots($roots, appReadOnly: false);
    }

    /**
     * Probes each root the app may write and records a verdict, and records only whether a
     * root it may not write exists.
     *
     * @param array<string, bool> $roots Library path to whether it is marked read only.
     */
    private function verifyRoots(array $roots, bool $appReadOnly): void
    {
        foreach ($roots as $root => $readOnly) {
            $root = (string) $root;
            if ($readOnly || $appReadOnly) {
                // Nothing to write, but a read-only root that does not exist is still a fault.
                // A share is asked from a child, and one that gives no answer is left as it was.
                $exists = $this->unreachableRootGuard->directoryExists($root);
                if ($exists === null) {
                    continue;
                }
                if ($exists) {
                    $this->probes->forget($root)->log($this->resultHandler, __METHOD__);
                } else {
                    $verdict = $this->missing($root);
                    if ($verdict->status === WriteProbeStatus::NotWritable) {
                        $this->warnRefused($root, $verdict);
                    }
                    $this->probes->record($root, WriteProbeKind::Library, $verdict)
                        ->log($this->resultHandler, __METHOD__);
                }
                continue;
            }

            $this->probes->record($root, WriteProbeKind::Library, $this->probeOf($root))
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Probes again each configured library root whose last probe was refused, and records
     * what it finds.
     *
     * It is how the row clears once the account joins the folder's group and the service
     * restarts, without the user saving a path that has not changed. A root that is still
     * refused is recorded again without a second warning, and one that became writable is one
     * info line.
     *
     * A root whose share does not answer is left for the next recheck, and so is one whose
     * asking child did not start or answered only after an earlier recheck stopped waiting.
     * This runs in the background runner, and a write into a silent hard NFS mount would hold
     * the runner in the kernel.
     */
    public function recheckRefused(): void
    {
        if ($this->writePolicy->isReadOnly()) {
            // The app writes nothing into a library, so a refusal is not a fault to clear.
            // Turning Library Access to Read and Write probes every root at once.
            return;
        }

        $recordsResult = $this->probes->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return;
        }

        $refused = [];
        foreach ($recordsResult->getValue() as $path => $record) {
            if ($record->kind === WriteProbeKind::Library && $record->status === WriteProbeStatus::NotWritable) {
                $refused[] = $path;
            }
        }

        $roots = $this->libraryRootsFor($refused);
        $silences = $this->pathAnswerPoller->silentPaths(
            array_map('strval', array_keys(array_filter($roots, static fn(bool $readOnly): bool => !$readOnly))),
            SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        );
        $records = $recordsResult->getValue();
        foreach ($roots as $root => $readOnly) {
            if ($readOnly) {
                // A read-only root Windows refuses keeps its row, which the presence recheck
                // owns, because a scan cannot open it either.
                if (($records[PathNormalizer::normalize($root)] ?? null)?->detail !== DirectoryWriteProbe::REFUSED_DETAIL) {
                    $this->probes->forget($root)->log($this->resultHandler, __METHOD__);
                }
                continue;
            }
            $answer = $silences->answerOf($root);
            if ($answer !== PathAnswer::Answered || $silences->answeredLate($root)) {
                $this->logger->debug('Left the write probe of ' . $root . ' for the next recheck, because ' . match (true) {
                    $answer === PathAnswer::Silent => 'it does not answer.',
                    $answer === PathAnswer::Unchecked => 'the process that asks about it did not start.',
                    default => 'it answered only after an earlier recheck stopped waiting.',
                }, LogCategory::forClass(self::class));
                continue;
            }

            $result = $this->probeOf($root, warnWhenRefused: false);
            if ($result->isWritable()) {
                $this->logger->info('Tabularr can write to the library path ' . $root . ' now.', LogCategory::forClass(self::class));
            }
            $this->probes->record($root, WriteProbeKind::Library, $result)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Records each configured library root that does not exist as Missing, read-only ones
     * included, and drops that record once the folder exists again, for
     * {@see LibraryRootPresenceDuty}.
     *
     * It asks only whether the folder is there and writes nothing into the library. A root whose
     * share does not answer is left alone, because UnreachableRootHealthCheck already reports
     * it and a stat of a silent hard NFS mount would hold the runner in the kernel. A root whose
     * asking child did not start is left for the next pass, and so is one that answered only
     * after an earlier pass stopped waiting. A Linux CIFS client that has marked its server down
     * fails each stat after 10.24 s, which ends the child as an answer would, and a stat here
     * of each root on that share held the runner for 4 minutes with 23 of them, measured on
     * Debian 13 on 2026-12-03.
     */
    public function recheckPresence(): void
    {
        $recordsResult = $this->probes->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return;
        }
        $records = $recordsResult->getValue();

        $roots = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->path !== '') {
                    $roots[$libraryPath->path] = true;
                }
            }
        }
        $roots = array_map('strval', array_keys($roots));
        $silences = $this->pathAnswerPoller->silentPaths($roots, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);

        foreach ($roots as $root) {
            // A late answer may be a stat that failed after a long wait, and the stat below
            // would wait as long again in the runner, so the root waits for the next pass.
            if ($silences->answerOf($root) !== PathAnswer::Answered || $silences->answeredLate($root)) {
                continue;
            }

            $record = $records[PathNormalizer::normalize($root)] ?? null;
            $wasMissing = $record?->status === WriteProbeStatus::Missing;
            $wasRefused = $record?->detail === DirectoryWriteProbe::REFUSED_DETAIL;
            clearstatcache(true, $root);
            if (is_dir($root)) {
                if ($wasMissing) {
                    $this->logger->info('The library path ' . $root . ' exists again.', LogCategory::forClass(self::class));
                    $this->probes->forget($root)->log($this->resultHandler, __METHOD__);
                } elseif ($wasRefused) {
                    $this->logger->info('Tabularr can open the library path ' . $root . ' now.', LogCategory::forClass(self::class));
                    $this->probes->forget($root)->log($this->resultHandler, __METHOD__);
                }
                continue;
            }

            $verdict = $this->missing($root);
            if ($verdict->status === WriteProbeStatus::NotWritable) {
                // Once per state, because this runs every minute and the Status item is what stays.
                if (!$wasRefused) {
                    $this->warnRefused($root, $verdict);
                }
                $this->probes->record($root, WriteProbeKind::Library, $verdict)
                    ->log($this->resultHandler, __METHOD__);
                continue;
            }

            if (!$wasMissing) {
                // Notice, because a scan and the watcher each already put a warning on the
                // Events page for this root, and the Status item is what stays.
                $this->logger->notice(
                    'The library path ' . $root . ' does not exist, so scans skip it until it does.',
                    LogCategory::forClass(self::class),
                );
            }
            $this->probes->record($root, WriteProbeKind::Library, $verdict)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Drops the verdict for a path that has left the configuration.
     *
     * The readers already ignore a row no library owns, so this is housekeeping rather than
     * correctness: without it the table keeps a row per path the user has ever removed.
     */
    public function forget(string $path): void
    {
        $this->probes->forget($path)->log($this->resultHandler, __METHOD__);
    }

    /** The Events line for a root Windows keeps this account out of, which a scan cannot open. */
    private function warnRefused(string $root, WriteProbeResult $verdict): void
    {
        $this->logger->warning(self::withServiceAdvice(
            'Tabularr cannot open the library path ' . $root . ': ' . $verdict->detail . ', so scans skip it.',
            $root,
            $verdict,
        ), LogCategory::forClass(self::class));
    }

    /**
     * A refusal line with the Windows service's fix added, when the root is a local folder that
     * Windows keeps the service's account out of.
     */
    private static function withServiceAdvice(string $line, string $root, WriteProbeResult $result): string
    {
        if ($result->status === WriteProbeStatus::Writable) {
            return $line;
        }
        $advice = ServiceFolderAdvice::forPath($root, InstallShape::current(), $result->refusesDelete());

        return $advice === '' ? $line : $line . ' ' . $advice;
    }

    /**
     * The verdict for a root that does not open: refused when Windows keeps this account out
     * of it, else Missing, saying whether its drive is there.
     */
    private function missing(string $root): WriteProbeResult
    {
        if ($this->directoryWriteProbe->refusesAccess($root)) {
            return WriteProbeResult::notWritable(DirectoryWriteProbe::REFUSED_DETAIL, 0);
        }

        return WriteProbeResult::missing(
            PathReachability::invisibleDrive($root) === null ? self::MISSING_DETAIL : self::DRIVE_INVISIBLE_DETAIL,
            0,
        );
    }

    /**
     * What a write into `$root` found, or the skip the guard asked for.
     *
     * The elapsed time is handed back to the guard whichever way the probe ended, because a
     * probe that took nine seconds to be refused is exactly as expensive as one that took
     * nine seconds to succeed, and the next caller needs to know.
     */
    private function probeOf(string $root, bool $warnWhenRefused = true): WriteProbeResult
    {
        // Asked first, a share from a child, so the write below runs only on storage that has
        // just answered.
        if ($this->unreachableRootGuard->directoryExists($root) === null) {
            $this->logger->debug(
                'Skipped the write probe of ' . $root . ' because its storage root is not answering.',
                LogCategory::forClass(self::class),
            );

            return WriteProbeResult::unknown(self::SKIPPED_DETAIL);
        }

        $result = $this->directoryWriteProbe->probe($root);
        $this->unreachableRootGuard->recordProbe($root, $result->durationMs);

        if (!$result->isWritable() && $warnWhenRefused) {
            // The line survives the row, the way the boot probe's does. A headless scan on a
            // broken share leaves the log, and the row it would read is in a database a
            // reader may not have open.
            $this->logger->warning(self::withServiceAdvice($result->refusesDelete() ? sprintf(
                'Tabularr can add files to the library path %s but not delete them, so tasks that'
                . ' replace, move, or delete files there will not run.',
                $root,
            ) : sprintf(
                'Tabularr tried to write a test file into the library path %s and could not%s',
                $root,
                $result->detail === '' ? '.' : ': ' . $result->detail . '.',
            ), $root, $result), LogCategory::forClass(self::class));
        }

        return $result;
    }

    /**
     * The configured library paths behind the walked roots, each mapped to its own access.
     *
     * Several walked roots under one library collapse to one entry, so a targeted scan of
     * three folders in one library probes once.
     *
     * @param list<string> $walkedRoots
     * @return array<string, bool> Library path to whether it is marked read only.
     */
    private function libraryRootsFor(array $walkedRoots): array
    {
        $roots = [];
        foreach ($walkedRoots as $walked) {
            $walked = trim($walked);
            if ($walked === '') {
                continue;
            }

            $libraryPath = $this->libraryRegistry->findLibraryPathForPath($walked);
            if ($libraryPath === null || $libraryPath->path === '') {
                continue;
            }

            $roots[$libraryPath->path] = $libraryPath->readOnly;
        }

        return $roots;
    }
}
