<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The files a scan walked and could not stat, each with what `lstat()` said about it, so a
 * dangling link warns once and again only when it changes.
 *
 * A scan of a folder forgets the rows under it that it did not report, so a link that was
 * fixed or removed warns again if it breaks again. Rows live in `runtime.db`, because the next
 * scan writes them again and losing them costs one repeated warning.
 */
class UnreadableFileRecord
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * What `lstat()` says about a path, which changes when a link is pointed elsewhere, touched
     * or replaced. A path `lstat()` cannot answer for either has the signature `gone`.
     */
    public static function signatureOf(string $path): string
    {
        $phpPath = WindowsLongPath::forPhp($path);
        $stat = @lstat($phpPath);
        if ($stat === false) {
            return 'gone';
        }

        $target = is_link($phpPath) ? @readlink($phpPath) : false;

        return sprintf(
            '%o:%d:%d%s',
            $stat['mode'],
            $stat['size'],
            $stat['mtime'],
            $target === false ? '' : ':' . $target,
        );
    }

    /**
     * Stores the path with this signature and says whether that was news: true when the path
     * was not recorded or was recorded with another signature, false when this exact state was
     * already reported.
     *
     * @return Result<bool>
     */
    public function remember(string $path, string $signature): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT signature FROM "runtime"."scan_unreadable_files" WHERE path = :path',
            [':path' => [$path, SQLITE3_TEXT]],
            'remember read',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if ($row !== null && RowCast::string($row['signature'] ?? null) === $signature) {
            return Result::successWithBool(false, 'Already reported.', LogLevel::Debug);
        }

        $written = $this->runner->execute(
            'INSERT INTO "runtime"."scan_unreadable_files" (path, signature, first_seen_at)
             VALUES (:path, :signature, :now)
             ON CONFLICT(path) DO UPDATE SET signature = excluded.signature, first_seen_at = excluded.first_seen_at',
            [
                ':path'      => [$path, SQLITE3_TEXT],
                ':signature' => [$signature, SQLITE3_TEXT],
                ':now'       => [DbClock::now(), SQLITE3_TEXT],
            ],
            'remember write',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithBool(true, 'Recorded.', LogLevel::Debug);
    }

    /**
     * Forgets every row under `$scopeRoots` that this run did not report again.
     *
     * A run that walked no folder, such as one scoped to files, forgets nothing, because it
     * has learned nothing about the rest of any folder.
     *
     * @param list<string> $scopeRoots The folders this run walked.
     * @param list<string> $reported   The paths this run could not stat.
     * @return Result<int> The number of rows forgotten.
     */
    public function forgetUnreported(array $scopeRoots, array $reported): Result
    {
        if ($scopeRoots === []) {
            return Result::successWithInt(0, 'No walked scope.', LogLevel::Debug);
        }

        $rows = $this->runner->fetchAll(
            'SELECT path FROM "runtime"."scan_unreadable_files"',
            [],
            'forgetUnreported read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $keep = array_fill_keys($reported, true);
        $forgotten = 0;
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path === '' || isset($keep[$path]) || !self::isWithin($path, $scopeRoots)) {
                continue;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."scan_unreadable_files" WHERE path = :path',
                [':path' => [$path, SQLITE3_TEXT]],
                'forgetUnreported delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $forgotten++;
        }

        return Result::successWithInt($forgotten, 'Forgot ' . CountFormatter::withNoun($forgotten, 'unreadable file row', 'unreadable file rows') . '.', LogLevel::Debug);
    }

    /** @param list<string> $roots */
    private static function isWithin(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                return true;
            }
        }

        return false;
    }
}
