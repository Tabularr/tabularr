<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The release groups Sonarr and Radarr record for the files they track, which a library scan
 * keeps in `mediamanager_files`.
 */
final class MediaManagerReleaseGroupRepository
{
    /** The most groups offered, which keeps the read bounded on a library of many groups. */
    public const int MAX_GROUPS = 5000;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The release groups Sonarr or Radarr records through a connection that is on, most used
     * first and at most `MAX_GROUPS` of them, once for each spelling that differs in more than
     * letter case, and in its most used spelling. Sonarr and Radarr keep a tag in lowercase, so
     * `NTb` and `NTB` are one group to a tag.
     *
     * The query reads the whole table, which took 148 ms for the 636,000 rows of the
     * maintainer's library on 2026-11-30. It runs when a person opens a field that offers the
     * groups, never on a page load.
     *
     * @return Result<list<string>>
     */
    public function held(): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal column name */
        $result = $this->runner->fetchAll(
            "SELECT release_group, COUNT(*) AS files
               FROM mediamanager_files
              WHERE release_group IS NOT NULL AND TRIM(release_group) != ''
                AND service IN ('sonarr', 'radarr')
                AND " . ConnectionInUseSql::predicate('connection_id') . "
              GROUP BY release_group
              ORDER BY files DESC, release_group
              LIMIT :max",
            [':max' => [self::MAX_GROUPS, SQLITE3_INTEGER]],
            'held',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $groups = [];
        foreach ($result->getValue() as $row) {
            $group = trim(RowCast::string($row['release_group'] ?? null));
            $groups[strtolower($group)] ??= $group;
        }

        /** @var Result<list<string>> $held */
        $held = Result::successWithArray(array_values($groups), 'Release groups loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));

        return $held;
    }
}
