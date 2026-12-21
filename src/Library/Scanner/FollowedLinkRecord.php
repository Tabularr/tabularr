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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The linked folders a scan entered, each with the target the filesystem resolved it to.
 *
 * A scan replaces the rows under the folders it walked, so a removed link leaves the record on
 * the next scan of its folder. A link the walk could not open keeps its row, so the watcher
 * adds it back when its target returns, without a scan. Rows live in `runtime.db`, because
 * losing them costs the watcher its link roots until the next scan. See
 * docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is walked under one path".
 */
class FollowedLinkRecord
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
     * Replaces the rows under `$scopeRoots` with `$links`, writing only what changed.
     *
     * A run that walked no folder, such as one scoped to files, changes nothing, because it has
     * learned nothing about the links of any folder. A row at or below a path in `$keepUnder`
     * stays, because the walk could not see whether that link is still there.
     *
     * @param list<string>          $scopeRoots The folders this run walked.
     * @param array<string, string> $links      Each entered link's stored path, mapped to its target.
     * @param list<string>          $keepUnder  The folders and links this run could not open.
     * @return Result<int> The number of rows written or removed.
     */
    public function replaceUnder(array $scopeRoots, array $links, array $keepUnder = []): Result
    {
        if ($scopeRoots === []) {
            return Result::successWithInt(0, 'No walked scope.', LogLevel::Debug);
        }

        $rows = $this->runner->fetchAll(
            'SELECT link_path, target_path FROM "runtime"."scan_followed_links"',
            [],
            'replaceUnder read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $recorded = [];
        foreach ($rows->getValue() as $row) {
            $recorded[RowCast::string($row['link_path'] ?? null)] = RowCast::string($row['target_path'] ?? null);
        }

        $changes = 0;
        foreach ($recorded as $linkPath => $target) {
            if ($linkPath === ''
                || isset($links[$linkPath])
                || !self::isWithin($linkPath, $scopeRoots)
                || self::isWithin($linkPath, $keepUnder)) {
                continue;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."scan_followed_links" WHERE link_path = :link',
                [':link' => [$linkPath, SQLITE3_TEXT]],
                'replaceUnder delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $changes++;
        }

        foreach ($links as $linkPath => $target) {
            if (($recorded[$linkPath] ?? null) === $target) {
                continue;
            }
            $written = $this->runner->execute(
                'INSERT INTO "runtime"."scan_followed_links" (link_path, target_path, first_seen_at)
                 VALUES (:link, :target, :now)
                 ON CONFLICT(link_path) DO UPDATE SET target_path = excluded.target_path, first_seen_at = excluded.first_seen_at',
                [
                    ':link'   => [$linkPath, SQLITE3_TEXT],
                    ':target' => [$target, SQLITE3_TEXT],
                    ':now'    => [DbClock::now(), SQLITE3_TEXT],
                ],
                'replaceUnder write',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $changes++;
        }

        return Result::successWithInt($changes, 'Wrote ' . CountFormatter::withNoun($changes, 'followed link row', 'followed link rows') . '.', LogLevel::Debug);
    }

    /**
     * Moves the row of a link the app renamed, and the rows of the links below it, to the new
     * name. The watcher then watches the new name without waiting for a scan of the library,
     * because a scan of the old name finds nothing on disk to walk.
     *
     * @return Result<int> The number of rows moved.
     */
    public function renameLink(string $oldPath, string $newPath): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT link_path FROM "runtime"."scan_followed_links"',
            [],
            'renameLink read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $oldPrefix = PathNormalizer::normalize($oldPath);
        $newPrefix = PathNormalizer::normalize($newPath);
        $moved = 0;
        foreach ($rows->getValue() as $row) {
            $linkPath = RowCast::string($row['link_path'] ?? null);
            if ($linkPath === '' || !self::isWithin($linkPath, [$oldPrefix])) {
                continue;
            }
            $renamed = $newPrefix . substr(PathNormalizer::normalize($linkPath), strlen($oldPrefix));
            $written = $this->runner->execute(
                'INSERT OR REPLACE INTO "runtime"."scan_followed_links" (link_path, target_path, first_seen_at)
                 SELECT :new, target_path, first_seen_at FROM "runtime"."scan_followed_links" WHERE link_path = :old',
                [
                    ':new' => [$renamed, SQLITE3_TEXT],
                    ':old' => [$linkPath, SQLITE3_TEXT],
                ],
                'renameLink write',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."scan_followed_links" WHERE link_path = :old',
                [':old' => [$linkPath, SQLITE3_TEXT]],
                'renameLink delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $moved++;
        }

        return Result::successWithInt($moved, 'Moved ' . CountFormatter::withNoun($moved, 'followed link row', 'followed link rows') . '.', LogLevel::Debug);
    }

    /**
     * The recorded links at or below any of `$roots`, in path order.
     *
     * @param list<string> $roots
     * @return Result<list<string>>
     */
    public function linksUnder(array $roots): Result
    {
        if ($roots === []) {
            return Result::successWithArray([], 'No roots.', LogLevel::Debug);
        }

        $rows = $this->runner->fetchAll(
            'SELECT link_path FROM "runtime"."scan_followed_links" ORDER BY link_path',
            [],
            'linksUnder read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $links = [];
        foreach ($rows->getValue() as $row) {
            $linkPath = RowCast::string($row['link_path'] ?? null);
            if ($linkPath !== '' && self::isWithin($linkPath, $roots)) {
                $links[] = $linkPath;
            }
        }

        return Result::successWithArray($links, 'Read ' . CountFormatter::withNoun(count($links), 'followed link', 'followed links') . '.', LogLevel::Debug);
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
