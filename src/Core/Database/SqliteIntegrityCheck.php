<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Runs SQLite's `PRAGMA quick_check` on a database file, opened read-only on a connection of its own.
 *
 * `quick_check` reads every page and checks the b-trees, without the index-to-table
 * comparison `integrity_check` adds. It took 8 seconds on a 5 GB library, so it runs in
 * Optimize Databases and on a new backup, never on a request. It is not final, so a backup
 * test can stand in a failed check for a copy that real damage would refuse to make.
 *
 * Each file gets its own connection, for two reasons. SQLite stops the check with
 * "malformed" when it cannot read past a damaged leaf page, and that answer names no file,
 * so on the connection of tabularr.db, where runtime.db is attached, it could be either.
 * And a worker lands each error line in runtime.events through that shared connection,
 * which clears the connection's last error before the check reads it, so the answer read
 * as a check that could not run. On its own connection nothing else runs, so the answer is
 * that file's damage.
 */
class SqliteIntegrityCheck
{
    /** How many of SQLite's problem lines a failure message carries. */
    private const int REPORTED_PROBLEMS = 5;

    /** SQLite's primary result codes that mean the bytes on disk are wrong, "malformed" and "not a database". */
    private const array DAMAGE_CODES = [11, 26];

    public function __construct(
        private readonly SqliteRunnerFactory $runnerFactory,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * SQLite's problem lines for the database `$db` opened, empty when it is sound.
     *
     * `$db` is a connection of the check's own, so the last error it holds after a failed
     * check is the check's. A failure means the check could not run, such as on a locked
     * file, which is not a finding of damage. A check that SQLite stops as malformed or as
     * not a database is a finding, with SQLite's message as its one line.
     *
     * @return Result<list<string>>
     */
    private function findDamage(SqliteConnection $db, string $name): Result
    {
        $rows = $this->runnerFactory->createStatementRunner($db, $this->logger)->fetchAll(
            'PRAGMA main.quick_check(' . self::REPORTED_PROBLEMS . ')',
            [],
            'SqliteIntegrityCheck quick_check',
        );
        if ($rows->isFailure() && in_array($db->lastErrorCode() & 0xFF, self::DAMAGE_CODES, true)) {
            return Result::successWithArray([$db->lastErrorMsg()], 'SQLite stopped the check of ' . LogText::name($name) . ' as damaged.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($rows->isFailure()) {
            return Result::databaseFailure(sprintf(
                'The integrity check of %s could not run: %s',
                LogText::name($name),
                $rows->getMessage(),
            ))->withCategory(LogCategory::forClass(self::class))->withCause($rows);
        }

        $problems = [];
        foreach ($rows->getValue() as $row) {
            $first = array_values($row)[0] ?? null;
            // A row may start with a "*** in database main ***" header line, which names
            // nothing the caller does not already know.
            foreach (explode("\n", is_scalar($first) ? (string) $first : '') as $line) {
                $line = trim($line);
                if ($line !== '' && $line !== 'ok' && !str_starts_with($line, '*** ')) {
                    $problems[] = $line;
                }
            }
        }

        return Result::successWithArray($problems, 'Checked ' . LogText::name($name) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Checks the database file at `$path`, opened read-only.
     *
     * @return Result<null>
     */
    public function checkFile(string $path): Result
    {
        $found = $this->findDamageInFile($path);
        if ($found->isFailure()) {
            return $found;
        }

        $problems = $found->getValue();
        if ($problems !== []) {
            return Result::databaseFailure(sprintf(
                'The integrity check found damage in the main database: %s',
                implode('; ', $problems),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The main database passed the integrity check.', LogLevel::Verbose)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * SQLite's problem lines for the file at `$path`, opened read-only, empty when it is sound.
     *
     * A failure means the file could not be opened or checked, which is not a finding of damage.
     * Optimize Databases calls it once for tabularr.db and once for runtime.db, so a failure in
     * one file leaves the check of the other to run.
     *
     * @return Result<list<string>>
     */
    public function findDamageInFile(string $path): Result
    {
        try {
            $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        } catch (\Exception $e) {
            return Result::databaseFailure('Could not open ' . LogText::path($path) . ' to check it: ' . $e->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            return $this->findDamage($db, basename($path));
        } finally {
            $db->close();
        }
    }
}
