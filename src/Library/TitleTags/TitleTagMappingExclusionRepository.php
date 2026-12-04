<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;

/** Stores the links hidden on each title without changing their remote tags. */
final class TitleTagMappingExclusionRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<bool> */
    public function pairExists(int $mappingId, int $mediaTitleId): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM tag_mappings m CROSS JOIN media_titles t
              WHERE m.id = :mapping_id AND t.id = :title_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'title and tag link exist',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function setExcluded(int $mappingId, int $mediaTitleId, bool $excluded): Result
    {
        $bindings = [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':title_id' => [$mediaTitleId, SQLITE3_INTEGER]];
        if (!$excluded) {
            return $this->runner->execute(
                'DELETE FROM tag_mapping_exclusions WHERE mapping_id = :mapping_id AND media_title_id = :title_id',
                $bindings,
                'show linked tag on title',
                LogCategory::forClass(self::class),
            );
        }

        return $this->runner->execute(
            'INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at)
             VALUES (:mapping_id, :title_id, :now) ON CONFLICT (mapping_id, media_title_id) DO NOTHING',
            $bindings + [':now' => [DbClock::now(), SQLITE3_TEXT]],
            'hide linked tag on title',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes only the assignment this link supplies to this title.
     *
     * @return Result<int>
     */
    public function removeIntegrationAssignment(int $mappingId, int $mediaTitleId): Result
    {
        return $this->runner->execute(
            "DELETE FROM media_title_tags
              WHERE media_title_id = :title_id AND source_kind = 'integration' AND source_key = :source_key",
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':source_key' => ['mapping:' . $mappingId, SQLITE3_TEXT]],
            'remove hidden link assignment',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<list<int>> */
    public function mappingIdsForTitle(int $mediaTitleId): Result
    {
        return $this->runner->fetchColumnList(
            'SELECT mapping_id FROM tag_mapping_exclusions WHERE media_title_id = :title_id ORDER BY mapping_id',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'hidden tag links for title',
            LogCategory::forClass(self::class),
        );
    }
}
