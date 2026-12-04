<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Registry\LibraryRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\UnscannedFileCounter;

/**
 * The First Scan step's figures: the libraries whose first scan has not finished, and the
 * files the media servers count in their folders, {@see UnscannedFileCounter}.
 */
final readonly class FirstScanEstimator
{
    public function __construct(
        private LibraryFirstScans    $firstScans,
        private LibraryRegistry      $libraryRegistry,
        private UnscannedFileCounter $counter,
        private ResultHandler        $resultHandler,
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
}
