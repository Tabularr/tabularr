<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Nfo\Scan\NfoReadingPaths;

/**
 * Whether NFO files are a metadata source of this install, which they are once a library path reads
 * them, or Tabularr wrote some. While neither is so, the merge joins nothing of them.
 */
class NfoSource
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        private readonly LibraryRegistry $libraries,
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    public function isRead(): bool
    {
        return new NfoReadingPaths($this->libraries->getLibraries())->any();
    }

    /**
     * Whether the database records that Tabularr wrote a file, or filled tags into one, which tells the
     * merge whether NFO values join it. It reads and writes no file. A read that fails answers yes,
     * because the merge then asks of each title.
     *
     * Each half reads the partial index of its own files, `idx_nfo_files_written` and
     * `idx_nfo_files_filled`, so the check reads no row when Tabularr wrote and filled none. One
     * condition joined by OR read every row of `nfo_files`, because SQLite answers an OR of two
     * partial indexes by reading the table.
     */
    public function isWritten(): bool
    {
        $any = $this->runner->exists(
            'SELECT 1 FROM nfo_files WHERE written_hash IS NOT NULL UNION ALL SELECT 1 FROM nfo_files WHERE filled_json IS NOT NULL',
            [],
            'nfoWrittenOrFilledCheck',
            LogCategory::forClass(self::class),
        );

        return $this->answered($any, 'Checked whether Tabularr wrote or filled any NFO file');
    }

    /**
     * Whether the database records that Tabularr filled tags into a file somebody else wrote. It reads
     * the partial index of the filled files, `idx_nfo_files_filled`. A read that fails answers yes.
     */
    public function isFilled(): bool
    {
        $any = $this->runner->exists('SELECT 1 FROM nfo_files WHERE filled_json IS NOT NULL', [], 'nfoFilledCheck', LogCategory::forClass(self::class));

        return $this->answered($any, 'Checked whether Tabularr filled tags into any NFO file');
    }

    /**
     * Logs what was checked with its answer, as in "Checked whether Tabularr filled tags into any NFO
     * file: no.", and returns the answer, which is yes when the read failed.
     *
     * @param Result<bool> $any
     */
    private function answered(Result $any, string $checked): bool
    {
        if ($any->isFailure()) {
            $any->log($this->resultHandler, __METHOD__);

            return true;
        }
        $answer = $any->getValue();
        Result::successWithBool($answer, $checked . ': ' . ($answer ? 'yes' : 'no') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);

        return $answer;
    }
}
