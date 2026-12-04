<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Nfo\Scan\NfoReadingPaths;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;

/**
 * Deletes what is stored of NFO files no library path reads any more, and of files gone for
 * {@see GONE_DAYS}, and merges the titles they spoke for, so no canonical value stays that only they
 * gave.
 *
 * A file Tabularr wrote keeps its row, which says so to a merge and to the next writer, until somebody
 * else changes the file. Nothing is deleted while the configuration names no library, because one that cannot be read names none, or while
 * it holds a library path that names no folder.
 */
class NfoRowSweeper
{
    public const int GONE_DAYS = 30;

    private const int PAGE = 5_000;

    public function __construct(
        private readonly NfoFileRepository $files,
        private readonly NfoJoin $join,
        private readonly MediaTitleOwedMerges $owedMerges,
        private readonly LibraryRegistry $libraries,
        private readonly NfoIdChanges $idChanges,
        private readonly MediaWriteTransaction $transaction,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return Result<int> rows deleted */
    public function run(): Result
    {
        $libraries = $this->libraries->getLibraries();
        if ($libraries === [] || $this->libraries->refusesAPath()) {
            return $this->done(0);
        }

        $paths = new NfoReadingPaths($libraries);
        $goneBefore = (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))
            ->modify('-' . self::GONE_DAYS . ' days')
            ->format(DbClock::FORMAT);
        $deleted = 0;
        $changed = false;
        $afterId = 0;
        do {
            $page = $this->files->pageAfter($afterId, self::PAGE);
            if ($page->isFailure()) {
                return $page;
            }
            $rows = $page->getValue();
            $delete = [];
            foreach ($rows as $row) {
                $afterId = $row['id'];
                $isRead = $paths->reads($row['path']);
                // What is recorded of a file Tabularr wrote stays.
                $sweeps = !$row['written'] || $row['changed'];
                if ($sweeps && (!$isRead || ($row['deleted_at'] !== null && $row['deleted_at'] < $goneBefore))) {
                    $delete[] = $row['id'];
                }
            }
            $swept = $delete === []
                ? Result::successWithInt(0, '', LogLevel::Debug)
                : $this->transaction->run(fn(): Result => $this->idChanges->around($delete, function () use ($delete): Result {
                    $lost = $this->files->markGone($delete, DbClock::now());
                    if ($lost->isFailure()) {
                        return $lost;
                    }
                    $chosen = $this->join->chooseWinnersAfter($lost->getValue());

                    return $chosen->isFailure() ? $chosen : $this->files->delete($delete);
                }));
            if (!$swept instanceof Result || $swept->isFailure()) {
                return $swept ?? Result::databaseFailure('The NFO rows could not be swept.')->withCategory(LogCategory::forClass(self::class));
            }
            $deleted += $swept->getValue();
            $changed = $changed || $delete !== [];
        } while (count($rows) === self::PAGE);

        if ($deleted > 0) {
            $this->logger->info(
                'Deleted what was stored of ' . CountFormatter::withNoun($deleted, 'NFO file', 'NFO files') . ' no library reads any more.',
                LogCategory::forClass(self::class),
            );
        }

        // A merge that failed or a run that stopped leaves the debt to the next scan.
        $merged = $changed ? $this->owedMerges->repay() : $this->done(0);

        return $merged->isFailure() ? $merged : $this->done($deleted);
    }

    /** @return Result<int> */
    private function done(int $deleted): Result
    {
        return Result::successWithInt($deleted, 'NFO rows swept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
