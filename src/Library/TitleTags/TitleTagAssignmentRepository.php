<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChangeOutcome;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSource;

/**
 * Reads the tags that are on for a title, each with its last change, and makes a person's
 * changes of many titles at once through {@see TitleTagChanges}.
 */
final class TitleTagAssignmentRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagChanges $changes,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Every tag that is on for one title, with its last change: who turned it on, the name of the
     * rule or the connection, the connection a person made it through, and when.
     *
     * @return Result<list<EffectiveTitleTag>>
     */
    public function listEffectiveForTitle(int $mediaTitleId): Result
    {
        $result = $this->runner->fetchAll(
            "SELECT t.*, mtt.media_title_id, mtt.source_kind, mtt.source_key, mtt.changed_at,
                    CASE mtt.source_kind
                        WHEN 'rule' THEN rule_def.name
                        WHEN 'connection' THEN source_connection.name
                    END AS source_name,
                    source_connection.type AS source_type,
                    via_connection.name AS via_name, via_connection.type AS via_type
               FROM media_title_tags mtt
               JOIN tags t ON t.id = mtt.tag_id
               LEFT JOIN tag_definitions rule_def
                      ON mtt.source_kind = 'rule' AND rule_def.kind = 'rule' AND CAST(rule_def.id AS TEXT) = mtt.source_key
               LEFT JOIN connections source_connection
                      ON mtt.source_kind = 'connection' AND CAST(source_connection.id AS TEXT) = mtt.source_key
               LEFT JOIN connections via_connection ON via_connection.id = mtt.via_connection_id
              WHERE mtt.media_title_id = :media_title_id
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
     * The tags that are on for a title, ascending.
     *
     * @return Result<list<int>>
     */
    public function onTagIds(int $mediaTitleId): Result
    {
        $rows = $this->runner->fetchColumnList(
            'SELECT tag_id FROM media_title_tags WHERE media_title_id = :media_title_id ORDER BY tag_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'onTagIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Title tags read.', LogLevel::Debug);
    }

    /**
     * A person's change of the tags of many titles: `add` and `remove` the tags named, `replace`
     * leaves each title with exactly the tags named, and `clear` turns every tag off. Every tag a
     * title has counts, whoever turned it on, because a tag is one state with no owners.
     *
     * @param list<int> $mediaTitleIds
     * @param list<int> $tagIds
     * @return Result<TitleTagChangeOutcome>
     */
    public function applyPersonOperation(
        array $mediaTitleIds,
        array $tagIds,
        string $operation,
        ?int $userId = null,
        ?int $viaConnectionId = null,
    ): Result {
        $titleIds = self::positiveUniqueIds($mediaTitleIds);
        $selectedTagIds = self::positiveUniqueIds($tagIds);
        if ($titleIds === []) {
            return Result::successWithObject(new TitleTagChangeOutcome(), 'No titles selected.', LogLevel::Debug);
        }
        if (!in_array($operation, ['add', 'remove', 'replace', 'clear'], true)) {
            return Result::invalidArgumentFailure('Unknown title tag bulk operation.');
        }
        if (in_array($operation, ['add', 'remove'], true) && $selectedTagIds === []) {
            return Result::invalidArgumentFailure('Choose at least one title tag.');
        }

        $source = TitleTagSource::person($userId, $viaConnectionId);
        $changes = [];
        if (in_array($operation, ['replace', 'clear'], true)) {
            $on = $this->onTagsOf($titleIds);
            if ($on->isFailure()) {
                return $on;
            }
            $keep = $operation === 'replace' ? array_flip($selectedTagIds) : [];
            foreach ($on->getValue() as [$titleId, $tagId]) {
                if (!isset($keep[$tagId])) {
                    $changes[] = TitleTagChange::remove($titleId, $tagId, $source);
                }
            }
        }
        if (in_array($operation, ['add', 'replace'], true) || $operation === 'remove') {
            foreach ($titleIds as $titleId) {
                foreach ($selectedTagIds as $tagId) {
                    $changes[] = $operation === 'remove'
                        ? TitleTagChange::remove($titleId, $tagId, $source)
                        : TitleTagChange::add($titleId, $tagId, $source);
                }
            }
        }

        return $this->changes->apply($changes);
    }

    /**
     * Carries every title of one tag to another, which a merge of two tags does, as Tabularr's
     * own change. The tag carried from is deleted after, with its states.
     *
     * @return Result<TitleTagChangeOutcome>
     */
    public function moveAssignments(int $sourceTagId, int $targetTagId): Result
    {
        $titles = $this->runner->fetchColumnList(
            'SELECT media_title_id FROM media_title_tags WHERE tag_id = :tag_id',
            [':tag_id' => [$sourceTagId, SQLITE3_INTEGER]],
            'titles of the merged tag',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }
        $source = TitleTagSource::tabularr();
        $changes = array_map(
            static fn(mixed $titleId): TitleTagChange => TitleTagChange::add(RowCast::int($titleId), $targetTagId, $source),
            $titles->getValue(),
        );

        return $this->changes->applyInTransaction($changes);
    }

    /**
     * Each tag that is on for the titles named, as title and tag.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{0: int, 1: int}>>
     */
    private function onTagsOf(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, tag_id FROM media_title_tags WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [Json::encodeValue($chunk) ?? '[]', SQLITE3_TEXT]],
                'tags on for the titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[] = [RowCast::int($row['media_title_id'] ?? null), RowCast::int($row['tag_id'] ?? null)];
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function positiveUniqueIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }
}
