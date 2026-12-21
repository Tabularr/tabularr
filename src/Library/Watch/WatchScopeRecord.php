<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * What the watcher's last fill found about each library path: its folder count, the kernel's
 * watch limit it was filled against, and whether it fit.
 *
 * {@see WatchDuty} writes it in the background runner, and the web worker reads it for the
 * watch-limit row on Settings, Status, the Libraries list's Watch column and the path dialog's
 * folder count. It is a record rather than a probe, because counting walks the library tree and
 * a page render may not. A path whose monitoring is turned off keeps its count with the state
 * {@see WatchPathState::Off}, so the dialog still shows it, and a path no library holds any more
 * loses its row on the next fill.
 *
 * Rows live in `runtime.db`, because the app produces them and the next fill writes them again.
 */
class WatchScopeRecord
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
     * Records one fill. Each measured path is written with its state, every other row of a
     * configured path becomes {@see WatchPathState::Off}, and the rows of paths no library holds
     * are removed.
     *
     * @param list<WatchPathMeasure> $measured The paths this fill counted, in fill order.
     * @param list<string> $configuredPaths Every library path, watched or not.
     * @return Result<null>
     */
    public function record(array $measured, array $configuredPaths): Result
    {
        $rows = $this->read();
        if ($rows->isFailure()) {
            return Result::databaseFailure('Could not read the watch scope record: ' . $rows->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = [];
        foreach ($measured as $measure) {
            $result = $this->runner->execute(
                'INSERT INTO "runtime"."watch_scope_paths" (path, state, directories, complete, watch_limit, measured_at)
                 VALUES (:path, :state, :directories, :complete, :limit, :measured_at)
                 ON CONFLICT(path) DO UPDATE SET state = excluded.state, directories = excluded.directories,
                     complete = excluded.complete, watch_limit = excluded.watch_limit, measured_at = excluded.measured_at',
                [
                    ':path'        => [$measure->path, SQLITE3_TEXT],
                    ':state'       => [$measure->state->value, SQLITE3_TEXT],
                    ':directories' => [$measure->directories, SQLITE3_INTEGER],
                    ':complete'    => [$measure->complete ? 1 : 0, SQLITE3_INTEGER],
                    ':limit'       => [$measure->limit, SQLITE3_INTEGER],
                    ':measured_at' => [$measure->measuredAt, SQLITE3_TEXT],
                ],
                'record',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written[$measure->path] = true;
        }

        $configured = [];
        foreach ($configuredPaths as $path) {
            $configured[PathNormalizer::normalize($path)] = true;
        }
        foreach ($rows->getValue() as $path => $row) {
            if (isset($written[$path])) {
                continue;
            }
            $result = isset($configured[PathNormalizer::normalize($path)])
                ? ($row->state === WatchPathState::Off ? null : $this->runner->execute(
                    'UPDATE "runtime"."watch_scope_paths" SET state = :state WHERE path = :path',
                    [':state' => [WatchPathState::Off->value, SQLITE3_TEXT], ':path' => [$path, SQLITE3_TEXT]],
                    'record',
                    LogCategory::forClass(self::class),
                ))
                : $this->runner->execute(
                    'DELETE FROM "runtime"."watch_scope_paths" WHERE path = :path',
                    [':path' => [$path, SQLITE3_TEXT]],
                    'record',
                    LogCategory::forClass(self::class),
                );
            if ($result !== null && $result->isFailure()) {
                return $result;
            }
        }

        return Result::success('Watch scope recorded for ' . CountFormatter::withNoun(count($measured), 'path', 'paths') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every row, keyed by the path as the watcher spelled it.
     *
     * @return Result<array<string, WatchPathMeasure>>
     */
    public function read(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT path, state, directories, complete, watch_limit, measured_at FROM "runtime"."watch_scope_paths"',
            [],
            'read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $measures = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            $state = WatchPathState::tryFrom(RowCast::string($row['state'] ?? null));
            if ($path === '' || $state === null) {
                continue;
            }
            $measures[$path] = new WatchPathMeasure(
                $path,
                $state,
                RowCast::int($row['directories'] ?? null),
                RowCast::bool($row['complete'] ?? null),
                RowCast::int($row['watch_limit'] ?? null),
                RowCast::string($row['measured_at'] ?? null),
            );
        }

        return Result::successWithArray($measures, 'Watch scope record read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows {@see read()} answered, keyed by normalized path, for a reader matching them to
     * configured paths.
     *
     * @param array<string, WatchPathMeasure> $measures
     * @return array<string, WatchPathMeasure>
     */
    public static function byNormalizedPath(array $measures): array
    {
        $byPath = [];
        foreach ($measures as $path => $measure) {
            $byPath[PathNormalizer::normalize($path)] = $measure;
        }

        return $byPath;
    }
}
