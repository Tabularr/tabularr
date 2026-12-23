<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableSearchCandidates;
use App\Web\Query\SearchQueryParser;

/**
 * Tells whether the Media table's search finds few files, which decides how a page of its rows
 * is read, see {@see MediaQueryState::$searchFindsFewFiles}.
 *
 * A page of a word few names hold starts from the files the search may find: on a library of
 * more than 500,000 files `batman`, held by 833 names, took 0.10 s that way against 0.73 s walking the
 * table's order, because the walk read every file to fill a page. A page of a word most names
 * hold walks the table's order: `x265`, held by most names, took 0.065 s that way against 1.1 s
 * reading and ordering every file it finds. So the index of the file names is asked how many names
 * hold each word, stopping at {@see FEW_FILES}, and the search finds few files when one of its
 * words, its year, or an id it names is held by fewer. The question costs 5 ms at most, because
 * the index stops counting there.
 *
 * Not final, because the tests of the Media table's repository double it.
 */
readonly class SearchFileEstimate
{
    /**
     * The fewest names that make a word too common for a page to start from the files the search
     * may find. Measured on the library of more than 500,000 files, a page of a word held by up to a tenth of the
     * names took 0.10 to 0.17 s from them against 0.55 to 0.95 s walking the order, a word held by
     * 406,000 took 0.67 s either way, and words held by 314,000 and 710,000 took 1.1 s from them
     * against 0.08 and 0.12 s walking the order.
     */
    public const int FEW_FILES = 100_000;

    private SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        private ResultHandler $resultHandler,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** Whether the search of `$state` finds few files. A state with no search finds every file. */
    public function findsFewFiles(MediaQueryState $state): bool
    {
        if ($state->q === '') {
            return false;
        }
        $parsed = (new SearchQueryParser())->parse($state->q);
        if ($parsed->hasIdOperator()) {
            return true;
        }
        foreach (MediaTableSearchCandidates::nameQueries($parsed, $state->q) as $queries) {
            $names = 0;
            foreach ($queries as $query) {
                $names += $this->namesHolding($query);
            }
            if ($names < self::FEW_FILES) {
                return true;
            }
        }

        return false;
    }

    /** How many names the index finds for `$query`, up to {@see FEW_FILES}. A read that fails answers that many. */
    private function namesHolding(string $query): int
    {
        $count = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM (SELECT 1 FROM fts5_search_file_names WHERE fts5_search_file_names MATCH :query LIMIT ' . self::FEW_FILES . ')',
            [':query' => [$query, SQLITE3_TEXT]],
            'searchNamesHolding',
            LogCategory::forClass(self::class),
        );
        if ($count->isFailure()) {
            $count->log($this->resultHandler, __METHOD__);

            return self::FEW_FILES;
        }

        return $count->getValue();
    }
}
