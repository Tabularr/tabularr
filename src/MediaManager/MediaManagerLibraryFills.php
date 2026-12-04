<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\LibraryScopeCoverage;
use App\Library\Scanner\ScanFence;
use App\MediaManager\Repositories\MediaManagerLibraryFillRepository;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;

/**
 * Records which libraries each media manager has been asked about, so a manager bound to a
 * library after its first scan still fills that library in the next plain scan.
 *
 * The scan that first finds a title asks its manager through the changed-title ledger. A
 * manager added, turned back on or newly bound to a path later has no row for the library, and
 * the next plain scan owes it a read of every title of the library it holds no title row for,
 * through {@see MediaManagerOwedReads}, before the media manager phases. The row is written once
 * the debt is, because the owed reads carry the fill from there: an answer retires each title,
 * and a scan that dies leaves the rest owed. See docs/LIBRARY_SCAN_CONTRACT.md "What answered
 * means".
 */
class MediaManagerLibraryFills
{
    public function __construct(
        private readonly MediaManagerLibraryFillRepository $repository,
        private readonly MediaManagerOwedReadRepository    $owedReads,
        private readonly LibraryRepository                 $libraryRepository,
        private readonly ResultHandler                     $resultHandler,
        private readonly LoggerInterface                   $logger,
    ) {}

    /**
     * Owes a read of the unanswered titles of each library a media manager serves and has not
     * been asked about, and records the library as asked. It first forgets the rows of the
     * managers that no longer serve their library. A dry run, `$take` false, writes nothing.
     *
     * A scan over selected paths takes up only the libraries whose every path its fence holds,
     * because the record of any other library stands for titles that scan does not read, so that
     * library waits for a scan that covers it, as docs/LIBRARY_SCAN_CONTRACT.md "A scan over
     * selected paths stays inside them" says.
     */
    public function oweFirstFills(bool $take, ScanFence $fence): void
    {
        if (!$take) {
            return;
        }
        $this->repository->forgetUnserved()->log($this->resultHandler, __METHOD__);
        $unfilled = $this->repository->unfilledLibraries()->log($this->resultHandler, __METHOD__);
        if ($unfilled->isFailure() || $unfilled->getValue() === []) {
            return;
        }
        $heldWhole = $this->librariesHeldWhole($fence);
        $recorded = [];
        $owed = 0;
        foreach ($unfilled->getValue() as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                if ($heldWhole !== null && !isset($heldWhole[$libraryId])) {
                    continue;
                }
                $paths = $this->repository->unansweredTitlePaths($libraryId, $connectionId)->log($this->resultHandler, __METHOD__);
                if ($paths->isFailure()) {
                    continue;
                }
                if ($paths->getValue() !== []
                    && $this->owedReads->owe($paths->getValue())->log($this->resultHandler, __METHOD__)->isFailure()) {
                    continue;
                }
                $owed += count($paths->getValue());
                $recorded[$connectionId][] = $libraryId;
            }
        }
        if ($recorded === []) {
            return;
        }
        $this->repository->record($recorded, DbClock::now())->log($this->resultHandler, __METHOD__);
        $this->logger->verbose(sprintf(
            '%s %s not asked about %s yet, so this scan owes a read of %s.',
            CountFormatter::withNoun(count($recorded), 'media manager', 'media managers'),
            count($recorded) === 1 ? 'was' : 'were',
            CountFormatter::withNoun(array_sum(array_map(count(...), $recorded)), 'library', 'libraries'),
            CountFormatter::withNoun($owed, 'title', 'titles'),
        ), LogCategory::forClass(self::class));
    }

    /**
     * The libraries whose every path the fence holds, as a set of ids, or null when the fence
     * holds every library. A record that cannot be read holds none.
     *
     * @return array<int, true>|null
     */
    private function librariesHeldWhole(ScanFence $fence): ?array
    {
        if ($fence->coversEveryLibrary()) {
            return null;
        }
        $libraries = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);

        return $libraries->isFailure() ? [] : LibraryScopeCoverage::covered($libraries->getValue(), $fence->paths());
    }

    /**
     * The libraries each enabled media manager serves, by connection id, with its config key and
     * type, and each library's config key by its id. Null when the record cannot be read.
     *
     * @return array<int, array{key: string, type: string, libraries: array<int, string>}>|null
     */
    public function served(): ?array
    {
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure()) {
            return null;
        }

        return $served->getValue();
    }

    /**
     * Forgets the rows of the pairs, so each manager's next plain scan asks about the library
     * again. A save that makes a manager serve a library calls it.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     */
    public function forget(array $libraryIdsByConnection): void
    {
        if ($libraryIdsByConnection !== []) {
            $this->repository->forget($libraryIdsByConnection)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Records as asked, with each manager of a type whose forced pass ran with no failed title,
     * every library it serves whose every path the fence holds, and every library it serves when
     * the fence holds every library. It is for Get Latest from Media Managers, which asks about
     * every title it covers.
     *
     * @param list<string> $cleanTypes
     */
    public function closeReadUnder(array $cleanTypes, ScanFence $fence): void
    {
        if ($cleanTypes === []) {
            return;
        }
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        $libraries = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure() || $libraries->isFailure()) {
            return;
        }
        $covered = LibraryScopeCoverage::covered($libraries->getValue(), $fence->paths());
        $clean = array_fill_keys($cleanTypes, true);
        $pairs = [];
        foreach ($served->getValue() as $connectionId => $manager) {
            if (!isset($clean[$manager['type']])) {
                continue;
            }
            $libraryIds = array_values(array_filter(
                array_keys($manager['libraries']),
                static fn(int $libraryId): bool => isset($covered[$libraryId]),
            ));
            if ($libraryIds !== []) {
                $pairs[$connectionId] = $libraryIds;
            }
        }
        if ($pairs !== []) {
            $this->repository->record($pairs, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }
}
