<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\MetadataProviderDetailPurge;

/**
 * Deletes the keywords, companies, ratings, and official lists that no title links any more, for
 * Optimize Databases, which runs every week.
 *
 * A fetch replaces only its own title's links, so a keyword or a company that a later answer no
 * longer names stays in its lookup table with no link. Delete Provider Details and a connection's
 * purge sweep them as well, but a connection that keeps Detailed runs neither, so without this
 * the unlinked rows would gather for as long as the connection keeps Detailed. Each lookup table
 * is one delete, which is a transaction of its own, so a stop between two leaves the others for
 * the next run, and a run that finds nothing deletes nothing.
 */
class MetadataProviderLookupSweep
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> The lookup rows deleted. */
    public function run(): Result
    {
        $deleted = 0;
        foreach (MetadataProviderDetailPurge::unlinkedLookupDeletes() as $delete) {
            $done = $this->runner->execute(
                /* sql-identifier: the table and column names are MetadataProviderDetailLinkRows::LINK_TABLES literals */
                $delete,
                [],
                'unlinked provider lookup rows delete',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $deleted += $done->getValue();
        }

        return Result::successWithInt($deleted, sprintf('%d unlinked provider lookup rows deleted.', $deleted), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
