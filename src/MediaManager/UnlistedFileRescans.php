<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Keeps a title owed a read when a scan changed one of its files and the media manager's read
 * of the title did not list it, and asks the media manager to rescan it where the user allows.
 *
 * A file renamed or added outside the app and outside the media manager is unknown to Sonarr,
 * Radarr or Lidarr until it rescans the folder, which none does on its own for hours. The scan
 * reads the title within seconds of the change and matches nothing. Under every Scan Requests
 * setting the title stays in {@see MediaManagerOwedReadRepository}, so a later plain scan reads
 * it again on a backoff with a plain read that sends no command.
 *
 * Only a connection set to All Changes is asked to rescan, because that choice is the user's
 * consent to the app sending it rescans. A title is asked again only after a later read still
 * misses the file, and never after a rescan finished. The rescan is queued as
 * {@see \App\Tasks\User\Manage\AskConnectionsToRescan}, which waits for each and then reads the
 * titles again, in runs of {@see SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP} titles
 * chained until every title has been asked. A connection whose titles to ask need more than one
 * run and pass {@see SettingsRegistry::MEDIAMANAGER_UNLISTED_LIBRARY_RESCAN_PERCENT} of the
 * titles it holds gets one rescan of its whole library instead, where its type can rescan one,
 * and the owed reads read the titles after it.
 *
 * With `tasks.default_check_file_use` on, the whole library is not rescanned while the
 * connection runs a move or a title to ask holds a file in use, because the media manager would
 * record the files a copy is still writing. The titles are asked in the chained runs instead,
 * and each run holds a title in use until it settles.
 */
final class UnlistedFileRescans
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository $satelliteRepository,
        private readonly MediaManagerOwedReadRepository  $owedReads,
        private readonly ConnectionRegistry              $connectionRegistry,
        private readonly MediaManagerTitleRescans        $rescans,
        private readonly MediaManagerLibraryRescans      $libraryRescans,
        private readonly MediaManagerRescanRequest       $rescanRequest,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
        private readonly Config                          $config,
    ) {}

    /**
     * Owes a read of each title of `$changedFileIds` that a media manager of `$types` holds and
     * lists no file row for, asks for the rescans that are due, and returns how many titles it
     * asked about.
     *
     * `$progress` counts the changed files checked, which the lookup reads in one statement.
     *
     * @param list<int> $changedFileIds
     * @param list<string> $types the media manager types whose read this scan ran
     */
    public function request(array $changedFileIds, array $types, WorkProgressListener $progress = new NullWorkProgress()): int
    {
        $types = array_values(array_intersect($this->rescans->types(), $types));
        if ($types === []) {
            return 0;
        }

        if ($changedFileIds !== []) {
            $progress->advance(0, count($changedFileIds));
            $found = $this->satelliteRepository->findTitlesWithUnlistedFiles($changedFileIds, $types)->log($this->resultHandler, __METHOD__);
            $progress->advance(count($changedFileIds), count($changedFileIds));
            if ($found->isSuccess() && $found->getValue() !== []) {
                $this->owedReads->noteUnlisted(array_values(array_unique(array_column($found->getValue(), 'title_path'))))
                    ->log($this->resultHandler, __METHOD__);
            }
        }

        $byConnection = $this->dueByConnection($types);
        if ($byConnection === []) {
            return 0;
        }

        $held = $this->owedReads->heldTitleCounts(array_keys($byConnection))->log($this->resultHandler, __METHOD__);
        $heldCounts = $held->isSuccess() ? $held->getValue() : [];
        $titlePaths = [];
        $libraryAsked = 0;
        foreach ($byConnection as $connectionId => [$connection, $paths]) {
            if ($this->rescanLibraryInstead($connection, $paths, $heldCounts[$connectionId] ?? 0)) {
                $libraryAsked += count($paths);
                continue;
            }
            foreach ($paths as $path) {
                $titlePaths[$path] = true;
            }
        }

        return $libraryAsked + $this->queueTitleRescans(array_map(strval(...), array_keys($titlePaths)));
    }

    /**
     * The owed titles due a rescan, grouped by the connection to ask, on connections set to All
     * Changes.
     *
     * @param list<string> $types
     * @return array<int, array{Connection, list<string>}>
     */
    private function dueByConnection(array $types): array
    {
        $due = $this->owedReads->dueRescans($types)->log($this->resultHandler, __METHOD__);
        if ($due->isFailure()) {
            return [];
        }

        $byConnection = [];
        foreach ($due->getValue() as $row) {
            $connection = $this->connectionRegistry->getConnection($row['config_key']);
            if ($connection === null || !$connection->enabled || $connection->scanRequests !== ScanRequests::All) {
                continue;
            }
            $byConnection[$row['connection_id']] ??= [$connection, []];
            $byConnection[$row['connection_id']][1][] = $row['title_path'];
        }

        return $byConnection;
    }

    /**
     * Sends one rescan of the connection's whole library when its titles to ask need more than
     * one run and pass the share, and records the titles rescanned once the connection accepts
     * it.
     *
     * @param list<string> $titlePaths
     */
    private function rescanLibraryInstead(Connection $connection, array $titlePaths, int $heldTitles): bool
    {
        $libraryRescan = $this->libraryRescans->forType($connection->type);
        if ($libraryRescan === null || count($titlePaths) <= SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP
            || count($titlePaths) * 100 <= $heldTitles * SettingsRegistry::MEDIAMANAGER_UNLISTED_LIBRARY_RESCAN_PERCENT) {
            return false;
        }
        $wait = $this->libraryRescanWait($connection, $libraryRescan, $titlePaths);
        if ($wait !== null) {
            $this->logger->verbose(sprintf(
                'Asked %s to rescan each of %s titles rather than its whole library, because %s.',
                LogText::name($connection->name),
                CountFormatter::format(count($titlePaths)),
                $wait,
            ), LogCategory::forClass(self::class));

            return false;
        }

        $sent = $libraryRescan->rescanLibrary($connection)->log($this->resultHandler, __METHOD__);
        if (!$sent->isSuccess()) {
            return false;
        }
        $this->owedReads->markRescanned($titlePaths)->log($this->resultHandler, __METHOD__);
        $this->logger->verbose(sprintf(
            'Asked %s to rescan its whole library, because %s of the %s titles it holds have a changed file it did not list. The next scans read them again.',
            LogText::name($connection->name),
            CountFormatter::format(count($titlePaths)),
            CountFormatter::format($heldTitles),
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Why the whole library must not be rescanned now, or null when it may be. Its command queue
     * is read first, because one request answers for every title it holds, and the titles to ask
     * are walked only when no move runs. A queue that cannot be read holds the rescan back too.
     *
     * @param list<string> $titlePaths
     */
    private function libraryRescanWait(Connection $connection, MediaManagerLibraryRescan $libraryRescan, array $titlePaths): ?string
    {
        if (!$this->config->settingBool('tasks.default_check_file_use')) {
            return null;
        }

        $move = $libraryRescan->runningMove($connection)->log($this->resultHandler, __METHOD__);
        if (!$move->isSuccess()) {
            return 'its command queue could not be read';
        }
        if ($move->getValue() !== '') {
            return 'it is running ' . $move->getValue();
        }

        foreach ($titlePaths as $titlePath) {
            $busy = $this->rescanRequest->firstInUse($titlePath);
            if ($busy !== null) {
                return $busy . ' is in use';
            }
        }

        return null;
    }

    /**
     * Queues a rescan of each title in chained runs and records each run's titles asked.
     *
     * @param list<string> $titlePaths
     */
    private function queueTitleRescans(array $titlePaths): int
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $asked = [];
        foreach (array_chunk($titlePaths, $cap) as $batch) {
            $queued = $this->rescanRequest->queueRescan($batch)->log($this->resultHandler, __METHOD__);
            if ($queued->isFailure()) {
                break;
            }
            $this->owedReads->markAsked($batch)->log($this->resultHandler, __METHOD__);
            $asked = array_merge($asked, $batch);
        }
        if ($asked === []) {
            return 0;
        }

        $this->logger->verbose(sprintf(
            'Asked for a rescan of %s title(s) whose changed file a media manager did not list, %d per run: %s.',
            CountFormatter::format(count($asked)),
            $cap,
            implode(', ', $asked),
        ), LogCategory::forClass(self::class));

        return count($asked);
    }
}
