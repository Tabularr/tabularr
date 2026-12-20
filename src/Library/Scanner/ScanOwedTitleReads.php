<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanScope;

/**
 * The titles that changed outside a library scan in a way the media managers and the media
 * servers have not read, owed to the next Library Scan over them, which enters them in its
 * changed-title ledger so every source reads them as it reads a title the scan changed. See
 * {@see ScanOwedTitleReadRepository} and docs/LIBRARY_SCAN_CONTRACT.md "Read MediaInfo in
 * Library Scans".
 *
 * Every method logs its own failure, because a lost row costs a Scan & Update and a failed
 * write must not stop the task or the scan that carries it.
 */
class ScanOwedTitleReads
{
    public function __construct(
        private readonly ScanOwedTitleReadRepository $repository,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Owes the next Library Scan a read of each title among `$titleIds`, for files of
     * `$fileCategory`, the `FileTypeService` category the ledger takes.
     *
     * @param list<int> $titleIds
     */
    public function owe(array $titleIds, string $fileCategory): void
    {
        if ($titleIds !== []) {
            $this->repository->owe($titleIds, $fileCategory, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Enters in the scan's ledger each owed title inside the scan's folders, every one when the
     * scan covers every library, and returns what it took, which the scan hands to
     * {@see settle()} once it finished.
     */
    public function takeInto(ScanState $state, ScanScope $scope): ScanOwedTitleTake
    {
        // The number is read before the rows, so a row written between the two reads is kept.
        $lastWrite = $this->repository->lastWrite()->log($this->resultHandler, __METHOD__);
        $takenSeq = $lastWrite->isSuccess() ? $lastWrite->getValue() : 0;
        $owed = $this->repository->all()->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure() || $owed->getValue() === []) {
            return new ScanOwedTitleTake([], $takenSeq);
        }
        $everything = $scope->coversEveryLibrary || $scope->givenNoPaths;
        $folders = array_map(PathNormalizer::normalize(...), [...$scope->directories, ...$scope->files]);
        $taken = [];
        foreach ($owed->getValue() as $titlePath => $fileCategory) {
            if ($everything || self::insideAny(PathNormalizer::normalize($titlePath), $folders)) {
                $state->noteChangedTitlePath($titlePath, $fileCategory);
                $taken[] = $titlePath;
            }
        }
        if ($taken !== []) {
            $this->logger->verbose(sprintf(
                NameMark::fromStars('Reading %s from the media managers and the media servers, because *Read Missing MediaInfo* changed them after the scan that found them.'),
                CountFormatter::withNoun(count($taken), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }

        return new ScanOwedTitleTake($taken, $takenSeq);
    }

    /** Ends the rows a finished scan read, and keeps each one written again since it read them. */
    public function settle(ScanOwedTitleTake $take): void
    {
        if ($take->titlePaths !== []) {
            $this->repository->settle($take->titlePaths, $take->takenSeq)->log($this->resultHandler, __METHOD__);
        }
    }

    /** @param list<string> $folders */
    private static function insideAny(string $titlePath, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::pathsOverlap($titlePath, $folder)) {
                return true;
            }
        }

        return false;
    }
}
