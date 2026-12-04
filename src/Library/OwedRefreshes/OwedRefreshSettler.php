<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanGates;

/**
 * Removes from each owed refresh the libraries a finished run covered.
 *
 * A run covers a library when it walked every path of that library, so a run narrowed to a
 * folder inside a library settles nothing, and a scan of every library settles every one.
 * A row with no library left is deleted. It runs after the scan has finished and reads the
 * small `notices` table, and the library list only when a row is due, so it adds no work to
 * the scan. See docs/LIBRARY_SCAN_CONTRACT.md.
 */
class OwedRefreshSettler
{
    public function __construct(
        private readonly OwedRefreshReader $reader,
        private readonly OwedRefreshCatalog $catalog,
        private readonly NoticeRepository  $notices,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
    ) {}

    /**
     * Settles every row whose preset `$gates` covers, for the libraries `$walkedPaths` covered.
     *
     * @param list<string> $walkedPaths the directories the scan walked
     */
    public function settleScan(ScanGates $gates, array $walkedPaths): void
    {
        $this->settle(
            static fn(OwedRefresh $refresh): bool => $refresh->preset !== OwedRefresh::REREAD_NAMES
                && $gates->covers(ScanGates::fromString($refresh->preset)),
            $walkedPaths,
        );
    }

    /**
     * Settles every Re-read Names row, for the libraries `$walkedPaths` covered.
     *
     * @param list<string> $walkedPaths the directories whose names were read again
     */
    public function settleRereadNames(array $walkedPaths): void
    {
        $this->settle(
            static fn(OwedRefresh $refresh): bool => $refresh->preset === OwedRefresh::REREAD_NAMES,
            $walkedPaths,
        );
    }

    /**
     * Best effort. A failed read or write leaves the row owed for the next covering run.
     *
     * @param \Closure(OwedRefresh): bool $isCovered
     * @param list<string> $walkedPaths
     */
    private function settle(\Closure $isCovered, array $walkedPaths): void
    {
        // A run that covers no declared preset, such as every plain scan, reads nothing.
        $coveredKeys = array_filter($this->catalog->byKey(), $isCovered);
        if ($walkedPaths === [] || $coveredKeys === []) {
            return;
        }

        $owedResult = $this->reader->owedLibraryIds()->log($this->resultHandler, __METHOD__);
        if ($owedResult->isFailure()) {
            return;
        }
        $due = array_intersect_key($owedResult->getValue(), $coveredKeys);
        if ($due === []) {
            return;
        }

        $librariesResult = $this->reader->liveLibraries()->log($this->resultHandler, __METHOD__);
        if ($librariesResult->isFailure()) {
            return;
        }
        $libraries = $librariesResult->getValue();
        $covered = self::coveredLibraryIds($libraries, $walkedPaths);

        foreach ($due as $key => $libraryIds) {
            $live = array_values(array_intersect($libraryIds, array_keys($libraries)));
            $settled = array_values(array_intersect($live, $covered));
            if ($settled === [] && $live === $libraryIds) {
                continue;
            }
            $remaining = array_values(array_diff($live, $settled));
            if ($remaining === []) {
                $this->notices->resolve(NoticeKind::Refresh, $key)->log($this->resultHandler, __METHOD__);
                $this->logger->verbose('Owed refresh ' . $key . ' is settled.', LogCategory::forClass(self::class));
                continue;
            }
            $this->notices->updatePayload(NoticeKind::Refresh, $key, OwedRefresh::encodeLibraryIds($remaining))
                ->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf(
                'Owed refresh %s is settled for %s libraries and owed by %s.',
                $key,
                CountFormatter::format(count($settled)),
                CountFormatter::format(count($remaining)),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * The libraries whose every path lies at or under one of `$walkedPaths`.
     *
     * @param array<int, array{name: string, paths: list<string>}> $libraries
     * @param list<string> $walkedPaths
     * @return list<int>
     */
    private static function coveredLibraryIds(array $libraries, array $walkedPaths): array
    {
        $covered = [];
        foreach ($libraries as $libraryId => $library) {
            foreach ($library['paths'] as $path) {
                if (!self::isWalked($path, $walkedPaths)) {
                    continue 2;
                }
            }
            $covered[] = $libraryId;
        }

        return $covered;
    }

    /** @param list<string> $walkedPaths */
    private static function isWalked(string $path, array $walkedPaths): bool
    {
        foreach ($walkedPaths as $walked) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($walked, $path)) {
                return true;
            }
        }

        return false;
    }
}
