<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Deletes the shared strings no reference column holds any more.
 *
 * A row that changes its overview or a track that leaves the library leaves its old string
 * behind. {@see SharedStrings::sweep()} owns which columns count as references.
 */
class SharedStringSweeper
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> strings deleted */
    public function run(): Result
    {
        $swept = SharedStrings::sweep($this->runner);
        if ($swept->isFailure()) {
            return $swept;
        }

        $deleted = $swept->getValue();
        if ($deleted > 0) {
            $this->logger->info(
                'Deleted ' . CountFormatter::withNoun($deleted, 'unused shared string', 'unused shared strings') . '.',
                LogCategory::forClass(self::class),
            );
        }

        return Result::successWithInt($deleted, 'Shared strings swept.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
