<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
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
 * chained until every title has been asked. Each run holds a title whose file is in use until it
 * settles.
 *
 * A scan never asks a media manager to rescan its whole library, however many titles it owes,
 * because Sonarr, Radarr, and Lidarr then read every title they hold where a few changed. Only
 * the Rescan All item of a connection's menu on the Connections page, whose name says so, sends
 * that.
 */
final class UnlistedFileRescans
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository $satelliteRepository,
        private readonly MediaManagerOwedReadRepository  $owedReads,
        private readonly ConnectionRegistry              $connectionRegistry,
        private readonly MediaManagerTitleRescans        $rescans,
        private readonly MediaManagerRescanRequest       $rescanRequest,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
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

        $titlePaths = [];
        foreach ($byConnection as [, $paths]) {
            foreach ($paths as $path) {
                $titlePaths[$path] = true;
            }
        }

        return $this->queueTitleRescans(array_map(strval(...), array_keys($titlePaths)));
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
            'Asked for a rescan of %s whose changed file a media manager did not list, %d per run: %s.',
            CountFormatter::withNoun(count($asked), 'title', 'titles'),
            $cap,
            implode(', ', $asked),
        ), LogCategory::forClass(self::class));

        return count($asked);
    }
}
