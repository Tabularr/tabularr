<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * The title facts a rebuild asks for that the history does not carry: each library's name,
 * and the quality profile and monitored state a media manager holds for a title.
 *
 * A title a media manager never synced has no profile. When two connections hold one title,
 * the earlier connection's row answers. Removed libraries keep their row, so a title they
 * held still names them.
 */
class LibraryListTitleFacts
{
    /** @var array<int, string> */
    private array $libraryNames = [];

    /** @var array<int, string> Each title's profile and monitored flag, joined by a unit separator. */
    private array $managerFacts = [];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * Reads every library name and every title's media manager facts into memory.
     *
     * One packed string per title keeps 14,000 titles under a megabyte.
     *
     * @return Result<null>
     */
    public function load(): Result
    {
        $this->libraryNames = [];
        $this->managerFacts = [];

        $libraries = $this->runner->fetchUntil(
            /* bulk-read-allow: one row per configured library, a few dozen at most */
            'SELECT id, name FROM libraries',
            [],
            __METHOD__,
            function (array $row): bool {
                $this->libraryNames[RowCast::int($row['id'] ?? null)] = RowCast::string($row['name'] ?? null);
                return true;
            },
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return $libraries;
        }

        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $titles = $this->runner->fetchUntil(
            'SELECT media_title_id, quality_profile, monitored FROM mediamanager_titles WHERE ' . ConnectionInUseSql::predicate('connection_id') . ' ORDER BY media_title_id, connection_id',
            [],
            __METHOD__,
            function (array $row): bool {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                if (!isset($this->managerFacts[$titleId])) {
                    $monitored = RowCast::nullableBool($row['monitored'] ?? null);
                    $this->managerFacts[$titleId] = RowCast::string($row['quality_profile'] ?? null)
                        . "\x1F" . ($monitored === null ? '' : ($monitored ? 'Yes' : 'No'));
                }
                return true;
            },
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return $titles;
        }

        return Result::success('Library list title facts read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The library's name, or an empty string for an id no row has. */
    public function libraryName(int $libraryId): string
    {
        return $this->libraryNames[$libraryId] ?? '';
    }

    /** The title's quality profile, or an empty string when no media manager holds one. */
    public function qualityProfile(int $titleId): string
    {
        return explode("\x1F", $this->managerFacts[$titleId] ?? "\x1F", 2)[0];
    }

    /** Yes or No as the media manager monitors the title, or an empty string when none holds it. */
    public function monitored(int $titleId): string
    {
        return explode("\x1F", $this->managerFacts[$titleId] ?? "\x1F", 2)[1] ?? '';
    }
}
