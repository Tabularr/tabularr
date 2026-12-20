<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\EmptiedTitleHandover;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use App\Nfo\Scan\NfoReadPass;

/**
 * Walks again, inside a running scan, the folders that changed while it ran.
 *
 * A first scan of a large library runs for most of a day, and the watcher queues every change
 * it sees meanwhile as a watch scan, which waits behind the running one. On the first
 * production scan a change made in its first hour waited 20 hours. Media info also reaches
 * some files hours after the walk indexed them, and a media manager has replaced a few by then.
 *
 * So after its media info pass a full scan reads the queued watch scans' folders inside its
 * scope, adds the folders of files that were gone before their media info was read, and
 * reconciles them in its own process. What that walk changes joins this scan's state, so the
 * rest of the scan enriches, merges and announces it. Then it takes the folders it walked out
 * of the watch scans, and a watch scan left with none ends. See docs/LIBRARY_SCAN_CONTRACT.md.
 */
final readonly class ScanChangeAbsorber
{
    public function __construct(
        private QueuedWatchScans            $queuedWatchScans,
        private ScanScopeResolver           $scanScopeResolver,
        private LibraryRootWait             $libraryRootWait,
        private ScannedFilePipeline         $scannedFilePipeline,
        private CompanionItemReclaimer      $companionItemReclaimer,
        private ScanProgressReporterFactory $scanProgressReporterFactory,
        private LoggerInterface             $logger,
        private ResultHandler               $resultHandler,
        private ?NfoReadPass                $nfoReadPass = null,
        private ?EmptiedTitleHandover       $emptiedTitleHandover = null,
    ) {}

    /**
     * Walks the changed folders and takes what the walk changed into `$state`, and returns the
     * files it queued for media info that `$state` had not queued.
     *
     * The queued watch scans keep their folders until the walk has returned. Only then are the
     * folders it walked taken out of them, so a folder it left out or could not open, a cancel
     * and a crash all leave the watch scan queued to walk it.
     *
     * While it walks, `$progress`, the scan's own reporter, shows a Changed Folders row whose
     * count moves with the files the walk compares and then with the NFO files it reads, and a
     * scan with no changed folder shows none.
     *
     * @param list<string> $scopeRoots The scan's folders, or none for a scan of every library.
     * @return list<int>
     */
    public function absorb(ScanState $state, array $scopeRoots, RowUpdatePublisher $publisher, int $jobId, ?ScanProgressReporter $progress = null): array
    {
        $goneFolders = $state->takeGoneFolders();
        $readResult = $this->queuedWatchScans->foldersWithin($scopeRoots, $jobId)
            ->log($this->resultHandler, __METHOD__);
        $read = $readResult->isFailure() ? null : $readResult->getValue();
        $queuedFolders = $read === null ? [] : $read->folders;
        $folders = self::outermost([...$queuedFolders, ...$goneFolders]);
        if ($folders === []) {
            return [];
        }

        $walking = sprintf('walking %s that changed during the scan', CountFormatter::withNoun(count($folders), 'folder', 'folders'));
        $this->logger->verbose(sprintf(
            '%s: %s the watcher queued and %s whose files were gone before their media info was read.',
            ucfirst($walking),
            CountFormatter::format(count(array_filter(
                $folders,
                static fn(string $folder): bool => self::holdsAny($folder, $queuedFolders),
            ))) ?: 'none',
            self::countOrNone(count(array_filter(
                $folders,
                static fn(string $folder): bool => self::holdsAny($folder, $goneFolders),
            ))),
        ), LogChannel::LIBRARY_SCAN);
        $row = $this->scanProgressReporterFactory->changedFolders($progress ?? $this->scanProgressReporterFactory->inert());
        $row->begin($walking);

        $rootWait = $this->libraryRootWait->awaitRoots($folders, new NullScanProgressListener());
        $scope = $this->scanScopeResolver->resolveFolders($folders, $rootWait['givenUp'], $rootWait['marked'])->withWatchedFiles($read === null ? [] : $read->files);
        if ($scope->directories === [] && $scope->files === []) {
            $this->logger->verbose(sprintf(
                'None of the %s that changed during the scan could be opened. %s',
                CountFormatter::withNoun(count($folders), 'folder', 'folders'),
                self::whereTheyWait($queuedFolders, $goneFolders),
            ), LogChannel::LIBRARY_SCAN);
            $row->end('', sprintf('could not open the %s, which wait for their own scans', CountFormatter::withNoun(count($folders), 'folder', 'folders')));

            return [];
        }

        // The scan's own NFO pass has tried every file owed before now, so the walk's read takes
        // only the files this walk finds new or changed, and a file that could not be read is
        // left to the next scan rather than opened twice in this one.
        $walkBegan = DbClock::now();
        [$delta] = $this->scannedFilePipeline->reconcile(
            $publisher,
            $row->walk(),
            $scope,
            // Nobody asked for these folders, whoever started the scan.
            start: ScanStart::Automatic,
            scanStartedAt: $state->scanStartedAt(),
        );
        $this->companionItemReclaimer->reclaim($delta->getChangedTitlePaths())
            ->log($this->resultHandler, __METHOD__);
        $unread = [
            ...$scope->silentShares,
            ...$delta->stats()->getUnreadableDirectories(),
            ...$delta->stats()->getRootsLostDuringScan(),
        ];
        $nfoRead = 0;
        if ($this->nfoReadPass !== null) {
            $row->readingNfo();
            $nfoResult = $this->nfoReadPass->run($scope->directories, $scope->files, $delta->getChangedTitlePaths(), array_values($unread), $row, $walkBegan)
                ->log($this->resultHandler, __METHOD__);
            $nfoRead = $nfoResult->isFailure() ? 0 : $nfoResult->getValue();
        }
        $walkedFiles = $delta->getTotalScanned();
        // Recorded before the walk's own counts join, because a file gone during this walk
        // is not covered by it.
        if ($goneFolders !== []) {
            $state->stats()->recordMediaInfoGoneRewalked();
        }
        $newPending = $state->takeInChangesFrom($delta);
        // The scan handed over the matches of the titles its own relinks emptied before this
        // walk, so the titles this walk's relinks emptied are handed over now, before the
        // connections read the new titles. See EmptiedTitleHandover.
        $this->emptiedTitleHandover?->handOverOwed(DbClock::now(), fn(string $titlePath): bool => $this->scannedFilePipeline->leavesToARun($titlePath, $state))
            ->log($this->resultHandler, __METHOD__);

        $walked = self::walkedFolders($folders, $scope, $delta);
        $walkedQueued = array_values(array_filter(
            $queuedFolders,
            static fn(string $folder): bool => self::insideAny(PathNormalizer::normalize($folder), $walked),
        ));
        if ($read !== null && $walkedQueued !== []) {
            $this->queuedWatchScans->takeWalked($read, $walked, $jobId)
                ->log($this->resultHandler, __METHOD__);
        }
        $state->stats()->addAbsorbedWatchFolders(count($walkedQueued));

        $unwalked = array_values(array_filter(
            $folders,
            static fn(string $folder): bool => !in_array($folder, $walked, true),
        ));
        $row->end(
            implode(', ', array_filter([
                CountFormatter::withNoun(count($walked), 'folder', 'folders'),
                CountFormatter::withNoun($walkedFiles, 'file', 'files'),
                $nfoRead > 0 ? CountFormatter::withNoun($nfoRead, 'NFO file', 'NFO files') : '',
            ])),
            $unwalked === [] ? '' : sprintf('could not open %s, which %s for %s own scan', CountFormatter::withNoun(count($unwalked), 'folder', 'folders'), count($unwalked) === 1 ? 'waits' : 'wait', count($unwalked) === 1 ? 'its' : 'their'),
        );

        $this->logger->verbose(sprintf(
            'Walked %s that changed during the scan, %s from the watcher and %s whose files were gone '
            . 'before their media info was read. %s changed, and %s queued for media info. The walk of %s took %s, '
            . 'and the read of %s %s.',
            CountFormatter::withNoun(count($walked), 'folder', 'folders'),
            CountFormatter::format(count($walkedQueued)),
            CountFormatter::format(count(array_filter(
                $goneFolders,
                static fn(string $folder): bool => self::insideAny(PathNormalizer::normalize($folder), $walked),
            ))),
            CountFormatter::withNoun(count($delta->getChangedTitlePaths()), 'title', 'titles'),
            CountFormatter::withNoun(count($newPending), 'file', 'files'),
            CountFormatter::withNoun($walkedFiles, 'file', 'files'),
            self::seconds($row->walkSeconds()),
            CountFormatter::withNoun($nfoRead, 'NFO file', 'NFO files'),
            self::seconds($row->nfoSeconds()),
        ), LogChannel::LIBRARY_SCAN);
        if ($unwalked !== []) {
            $this->logger->verbose(sprintf(
                '%s could not be opened: %s. %s',
                CountFormatter::withNoun(count($unwalked), 'folder', 'folders'),
                ListWords::firstAndMore($unwalked),
                self::whereTheyWait(
                    array_values(array_filter($queuedFolders, static fn(string $folder): bool => !in_array($folder, $walkedQueued, true))),
                    array_values(array_filter($goneFolders, static fn(string $folder): bool => !self::insideAny(PathNormalizer::normalize($folder), $walked))),
                ),
            ), LogChannel::LIBRARY_SCAN);
        }

        return $newPending;
    }

    /**
     * The folders the walk covered whole: each one the scope kept that holds no folder or file
     * the walk could not open and lies on no share lost during it.
     *
     * @param list<string> $folders Outermost and normalized.
     * @return list<string>
     */
    private static function walkedFolders(array $folders, ScanScope $scope, ScanState $delta): array
    {
        $missed = [];
        foreach ($scope->unavailableDirectories as $unavailable) {
            $missed[] = PathNormalizer::normalize($unavailable->path);
        }
        foreach ([...$delta->stats()->getUnreadableDirectories(), ...$delta->stats()->getRootsLostDuringScan(), ...$delta->getUnreadableFilePaths()] as $path) {
            $missed[] = PathNormalizer::normalize($path);
        }

        return array_values(array_filter($folders, static function (string $folder) use ($missed): bool {
            foreach ($missed as $path) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path) || PathNormalizer::isAncestorOrEqualOnDisk($path, $folder)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Where the folders a walk did not cover wait: a watcher's in its queued watch scan, and a
     * gone file's for the next scan of its folder.
     *
     * @param list<string> $queued
     * @param list<string> $gone
     */
    private static function whereTheyWait(array $queued, array $gone): string
    {
        $parts = [];
        if ($queued !== []) {
            $parts[] = sprintf('The watcher\'s %s %s queued for %s watch scan', CountFormatter::withNoun(count($queued), 'folder', 'folders'), count($queued) === 1 ? 'stays' : 'stay', count($queued) === 1 ? 'its' : 'their');
        }
        if ($gone !== []) {
            $parts[] = sprintf('%s of files gone before media info %s for the next scan', CountFormatter::withNoun(count($gone), 'folder', 'folders'), count($gone) === 1 ? 'waits' : 'wait');
        }

        return implode(', and ', $parts) . '.';
    }

    /** Seconds as the log line says them, as in `4.2 seconds`. */
    private static function seconds(float $seconds): string
    {
        return DurationFormatter::measuredWords($seconds);
    }

    private static function countOrNone(int $count): string
    {
        return $count === 0 ? 'none' : CountFormatter::format($count);
    }

    /**
     * Whether the outermost folder holds one of `$folders`, so it was walked because of them.
     *
     * @param list<string> $folders
     */
    private static function holdsAny(string $outermost, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($outermost, PathNormalizer::normalize($folder))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $folders */
    private static function insideAny(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The folders with every one inside another dropped, because walking the outer one covers it.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private static function outermost(array $folders): array
    {
        $kept = [];
        foreach (array_values(array_unique(array_filter(array_map(PathNormalizer::normalize(...), $folders)))) as $folder) {
            foreach ($kept as $index => $keptFolder) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($keptFolder, $folder)) {
                    continue 2;
                }
                if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $keptFolder)) {
                    unset($kept[$index]);
                }
            }
            $kept[] = $folder;
        }

        return array_values($kept);
    }
}
