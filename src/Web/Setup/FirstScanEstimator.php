<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Registry\LibraryRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\UnscannedFileCounter;

/**
 * The First Scan step's figures: the libraries whose first scan has not finished, and the
 * files the media servers count in their folders, {@see UnscannedFileCounter}. With no media
 * server to ask, each folder's files are counted as the Libraries step counted them, through
 * {@see SetupFolderCheck}, so the step shows the count the person saw a step before. The folders
 * share the time one folder of the Libraries step may take, because the step counts them as its
 * page loads, and a folder that time does not reach is left out of the count.
 */
final readonly class FirstScanEstimator
{
    public function __construct(
        private LibraryFirstScans    $firstScans,
        private LibraryRegistry      $libraryRegistry,
        private UnscannedFileCounter $counter,
        private ResultHandler        $resultHandler,
        private SetupFolderCheck     $folderCheck,
        private MonotonicClock       $clock,
    ) {}

    /**
     * The libraries with a folder that has not finished its first scan, which Start Scan
     * scans, each with those folders. A work folder is never one, because no scan fills it.
     *
     * @return Result<array<int, list<string>>> library id to its unscanned folders, normalized
     */
    public function newLibraries(): Result
    {
        $unstamped = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);
        if ($unstamped->isFailure()) {
            return $unstamped;
        }
        $libraries = [];
        foreach ($unstamped->getValue() as $row) {
            $path = PathNormalizer::normalize($row['path']);
            if ($row['library_id'] > 0 && $path !== '') {
                $libraries[$row['library_id']][] = $path;
            }
        }

        return Result::successWithArray($libraries, 'New libraries read.', LogLevel::Debug);
    }

    /** What the first scan of the new libraries covers, counted by the media servers. */
    public function estimate(): FirstScanEstimate
    {
        $read = $this->newLibraries();
        $libraries = $read->isSuccess() ? $read->getValue() : [];
        $folders = $libraries === [] ? [] : array_values(array_unique(array_merge(...array_values($libraries))));
        $count = $this->counter->count($folders);
        if ($count->asked === [] && $folders !== []) {
            return $this->countedOnDisk(count($libraries), $folders, $read->isSuccess());
        }

        return new FirstScanEstimate(
            count($libraries),
            count($folders),
            count($count->countedFolders),
            $count->files,
            $count->sources,
            $count->asked,
            $this->libraryRegistry->getLibraries() !== [],
            $read->isSuccess(),
        );
    }

    /**
     * The estimate with each folder's files counted on disk, as the Libraries step counts them,
     * within the {@see SetupFolderCheck::COUNT_SECONDS} that one folder of that step may take. A
     * folder that is missing, silent, or refused, or that the time does not reach, is left out of
     * the count.
     *
     * @param list<string> $folders
     */
    private function countedOnDisk(int $libraries, array $folders, bool $readable): FirstScanEstimate
    {
        $counted = 0;
        $files = 0;
        $complete = true;
        $until = $this->clock->now() + SetupFolderCheck::COUNT_SECONDS;
        foreach ($folders as $folder) {
            $left = $until - $this->clock->now();
            if ($left <= 0) {
                break;
            }
            $check = $this->folderCheck->check($folder, false, $left);
            // A count that ran out of time before it found a file counted nothing, so the folder
            // is left out rather than shown as "more than 0".
            if ($check->state !== FolderState::Found || $check->refusal !== '' || (!$check->complete && $check->files === 0)) {
                continue;
            }
            $counted++;
            $files += $check->files;
            $complete = $complete && $check->complete;
        }

        return new FirstScanEstimate($libraries, count($folders), $counted, $files, [], [], true, $readable, true, $complete);
    }
}
