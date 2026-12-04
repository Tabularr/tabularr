<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\EffectiveTitleTag;

/** Persistence for provenance-aware media_title_tags assignment rows. */
final class TitleTagAssignmentRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Every tag on one title, with who put it there.
     *
     * `sources` is the machine identity, such as `rule:4` or `integration:mapping:7`, which
     * the exclusion action needs. `source_labels` is the parallel human one, such as
     * `Rule: Anime titles`, `Sonarr: anime` or `Manual`, because a tooltip reading "Rule: 4"
     * names a row id nobody can look up and nothing in the UI shows. `source_origins` is the
     * third parallel list: the connection type behind an integration owner, such as `plex`,
     * and the source kind for every other owner. The detail panel folds tags by it.
     *
     * The two aggregates run over the same rows in the same order, so they pair by position. A
     * name carrying the `|` separator is neutralized rather than allowed to split one label
     * into two.
     *
     * A rule or mapping that has been deleted resolves to nothing and the label falls back to
     * the raw key, rather than to blank, which would read as no source on an assignment that
     * has one.
     *
     * @return Result<list<EffectiveTitleTag>>
     */
    public function listEffectiveForTitle(int $mediaTitleId): Result
    {
        $result = $this->runner->fetchAll(
            "SELECT t.*, mtt.media_title_id,
                    GROUP_CONCAT(mtt.source_kind || ':' || mtt.source_key, '|') AS sources,
                    GROUP_CONCAT(
                        CASE mtt.source_kind
                            WHEN 'manual' THEN 'Manual'
                            WHEN 'rule' THEN COALESCE(
                                'Rule: ' || REPLACE(rule_def.name, '|', ' '),
                                mtt.source_kind || ':' || mtt.source_key)
                            WHEN 'integration' THEN COALESCE(
                                UPPER(SUBSTR(map_connection.type, 1, 1)) || SUBSTR(map_connection.type, 2) || ': '
                                    || REPLACE(COALESCE(
                                        (SELECT st.name FROM mediamanager_tags st
                                          WHERE st.connection_id = map.connection_id
                                            AND st.remote_tag_id = map.remote_key),
                                        (SELECT ml.name FROM mediaserver_labels ml
                                          WHERE ml.connection_id = map.connection_id
                                            AND (UNICODE_LOWER(ml.name) = UNICODE_LOWER(map.remote_key)
                                              OR ml.remote_tag_id = map.remote_key)),
                                        NULLIF(map.remote_name, ''),
                                        map.remote_key), '|', ' '),
                                mtt.source_kind || ':' || mtt.source_key)
                            ELSE mtt.source_kind || ':' || mtt.source_key
                        END, '|') AS source_labels,
                    GROUP_CONCAT(
                        CASE mtt.source_kind
                            WHEN 'integration' THEN COALESCE(map_connection.type, mtt.source_kind)
                            ELSE mtt.source_kind
                        END, '|') AS source_origins,
                    MAX(CASE WHEN mtt.source_kind = 'manual' THEN 1 ELSE 0 END) AS has_manual_assignment
               FROM media_title_tags mtt
               JOIN tags t ON t.id = mtt.tag_id
               LEFT JOIN tag_definitions rule_def
                      ON mtt.source_kind = 'rule'
                     AND rule_def.kind = 'rule'
                     AND CAST(rule_def.id AS TEXT) = mtt.source_key
               LEFT JOIN tag_mappings map
                      ON mtt.source_kind = 'integration'
                     AND 'mapping:' || map.id = mtt.source_key
               LEFT JOIN connections map_connection ON map_connection.id = map.connection_id
              WHERE mtt.media_title_id = :media_title_id
              GROUP BY mtt.media_title_id, t.id
              ORDER BY t.sort_order, t.label_normalized",
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'listEffectiveForTitle',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(
            array_map(EffectiveTitleTag::fromRow(...), $result->getValue()),
            'Effective title tags loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tags a person gave the title by hand, ascending.
     *
     * @return Result<list<int>>
     */
    public function manualTagIds(int $mediaTitleId): Result
    {
        $rows = $this->runner->fetchColumnList(
            "SELECT tag_id FROM media_title_tags
              WHERE media_title_id = :media_title_id AND source_kind = 'manual'
              ORDER BY tag_id",
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'manualTagIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Manual title tags read.', LogLevel::Debug);
    }

    /**
     * Applies a bulk operation to the manual owners. A replace or a clear never removes a
     * rule, integration or system owner.
     *
     * @param list<int> $mediaTitleIds
     * @param list<int> $tagIds
     * @return Result<int> Number of assignment rows changed.
     */
    public function applyManualOperation(
        array $mediaTitleIds,
        array $tagIds,
        string $operation,
        ?int $assignedByUserId = null,
    ): Result {
        $titleIds = self::positiveUniqueIds($mediaTitleIds);
        $selectedTagIds = self::positiveUniqueIds($tagIds);
        if ($titleIds === []) {
            return Result::successWithInt(0, 'No titles selected.', LogLevel::Debug);
        }
        if (!in_array($operation, ['add', 'remove', 'replace', 'clear'], true)) {
            return Result::invalidArgumentFailure('Unknown title tag bulk operation.');
        }
        if (in_array($operation, ['add', 'remove'], true) && $selectedTagIds === []) {
            return Result::invalidArgumentFailure('Choose at least one title tag.');
        }

        $changed = 0;
        if (in_array($operation, ['replace', 'clear'], true)) {
            $deleteAll = $this->deleteManualAssignments($titleIds, []);
            if ($deleteAll->isFailure()) {
                return $deleteAll;
            }
            $changed += $deleteAll->getValue();
        } elseif ($operation === 'remove') {
            $deleteSelected = $this->deleteManualAssignments($titleIds, $selectedTagIds);
            if ($deleteSelected->isFailure()) {
                return $deleteSelected;
            }

            return Result::successWithInt($deleteSelected->getValue(), 'Manual title tags removed.');
        }

        if ($operation === 'clear' || $selectedTagIds === []) {
            return Result::successWithInt($changed, 'Manual title tags cleared.');
        }

        $now = DbClock::now();
        foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $titles = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings = $titles->bindings;
            foreach ($selectedTagIds as $tagId) {
                $bindings[':tag_id'] = [$tagId, SQLITE3_INTEGER];
                $bindings[':assigned_by_user_id'] = [
                    $assignedByUserId,
                    $assignedByUserId === null ? SQLITE3_NULL : SQLITE3_INTEGER,
                ];
                $bindings[':created_at'] = [$now, SQLITE3_TEXT];
                $bindings[':updated_at'] = [$now, SQLITE3_TEXT];

                $insert = $this->runner->execute(
                    "INSERT OR IGNORE INTO media_title_tags
                        (media_title_id, tag_id, source_kind, source_key, assigned_by_user_id, created_at, updated_at)
                     SELECT id, :tag_id, 'manual', 'manual', :assigned_by_user_id, :created_at, :updated_at
                       FROM media_titles
                      WHERE id IN ({$titles->sql})",
                    $bindings,
                    'applyManualOperation insert',
                    LogCategory::forClass(self::class),
                );
                if ($insert->isFailure()) {
                    return $insert;
                }
                $changed += $insert->getValue();
            }
        }

        return Result::successWithInt($changed, 'Manual title tags saved.');
    }

    /** @return Result<int> */
    public function moveAssignments(int $sourceTagId, int $targetTagId): Result
    {
        $insert = $this->runner->execute(
            'INSERT OR IGNORE INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, assigned_by_user_id, reason, created_at, updated_at)
             SELECT media_title_id, :target_tag_id, source_kind, source_key,
                    assigned_by_user_id, reason, created_at, :updated_at
               FROM media_title_tags
              WHERE tag_id = :source_tag_id',
            [
                ':target_tag_id' => [$targetTagId, SQLITE3_INTEGER],
                ':source_tag_id' => [$sourceTagId, SQLITE3_INTEGER],
                ':updated_at'    => [DbClock::now(), SQLITE3_TEXT],
            ],
            'moveAssignments insert',
            LogCategory::forClass(self::class),
        );
        if ($insert->isFailure()) {
            return $insert;
        }

        $delete = $this->runner->execute(
            'DELETE FROM media_title_tags WHERE tag_id = :source_tag_id',
            [':source_tag_id' => [$sourceTagId, SQLITE3_INTEGER]],
            'moveAssignments delete',
            LogCategory::forClass(self::class),
        );
        if ($delete->isFailure()) {
            return $delete;
        }

        return Result::successWithInt(
            $insert->getValue() + $delete->getValue(),
            'Title tag assignments merged.',
            LogLevel::Debug,
        );
    }

    /**
     * @param list<int> $mediaTitleIds
     * @param list<int> $tagIds Empty means all manual assignments.
     * @return Result<int>
     */
    private function deleteManualAssignments(array $mediaTitleIds, array $tagIds): Result
    {
        $changed = 0;
        foreach (array_chunk($mediaTitleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $names = new SqlPlaceholderAllocator();
            $titles = SqlFragment::placeholders($chunk, $names, SQLITE3_INTEGER);
            $tagFilter = SqlFragment::raw('');
            if ($tagIds !== []) {
                $tags = SqlFragment::placeholders($tagIds, $names, SQLITE3_INTEGER);
                $tagFilter = new SqlFragment(" AND tag_id IN ({$tags->sql})", $tags->bindings);
            }

            $delete = $this->runner->execute(
                "DELETE FROM media_title_tags
                  WHERE source_kind = 'manual'
                    AND source_key = 'manual'
                    AND media_title_id IN ({$titles->sql}){$tagFilter->sql}",
                $titles->bindings + $tagFilter->bindings,
                'deleteManualAssignments',
                LogCategory::forClass(self::class),
            );
            if ($delete->isFailure()) {
                return $delete;
            }
            $changed += $delete->getValue();
        }

        return Result::successWithInt($changed, 'Manual title tag assignments removed.', LogLevel::Debug);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function positiveUniqueIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn(int $id): int => $id, $ids),
            static fn(int $id): bool => $id > 0,
        )));
    }
}
