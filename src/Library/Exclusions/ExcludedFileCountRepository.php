<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Counts the indexed files a change of the indexing rules takes out of the library.
 *
 * It counts in SQL, because the in-memory policy asks about one path at a time and a library
 * holds hundreds of thousands.
 */
class ExcludedFileCountRepository
{
    public function __construct(
        private readonly MainDatabase        $mainDatabase,
        private readonly SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * The live files of the configured libraries that `$proposed` covers, how many of them
     * `$current` does not, and all of them. Files the current rules cover may still be live,
     * because no scan has run since their save.
     *
     * @return Result<array{excluded: int, added: int, total: int}>
     */
    public function counts(ScanExclusionPolicy $proposed, ScanExclusionPolicy $current): Result
    {
        $allocator = new SqlPlaceholderAllocator('x');
        $keptBefore = self::kept($current, $allocator);
        $keptAfter = self::kept($proposed, $allocator);

        /* sql-identifier: both predicates are built by ExclusionScopeSql over bound values */
        $row = $this->sqliteRunnerFactory->createStatementRunner($this->mainDatabase->getDb(), $this->logger)->fetchOne(
            "SELECT COUNT(*) AS total, SUM(excluded) AS excluded, SUM(excluded AND kept_before) AS added
               FROM (SELECT NOT {$keptAfter->sql} AS excluded, {$keptBefore->sql} AS kept_before
                       FROM media_files mf
                       JOIN libraries l ON l.id = mf.library_id AND l.deleted_at IS NULL AND l.kind = 'library'
                      WHERE mf.deleted_at IS NULL)",
            [...$keptBefore->bindings, ...$keptAfter->bindings],
            'counts',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $counts = $row->getValue() ?? [];

        /** @var Result<array{excluded: int, added: int, total: int}> $result */
        $result = Result::successWithArray(
            ['excluded' => RowCast::int($counts['excluded'] ?? 0), 'added' => RowCast::int($counts['added'] ?? 0), 'total' => RowCast::int($counts['total'] ?? 0)],
            'Counted the files the rules exclude.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    private static function kept(ScanExclusionPolicy $policy, SqlPlaceholderAllocator $allocator): \App\Core\Database\SqlFragment
    {
        return ExclusionScopeSql::covers($policy->indexOnlyExtensions(), $policy->ignoreExtensions(), $policy->ignoreGlobs(), $allocator);
    }
}
