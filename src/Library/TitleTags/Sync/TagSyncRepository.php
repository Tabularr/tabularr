<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\MediaServer\MediaServerService;

/**
 * The reads a tag sync plan needs, and the one write that belongs to no other repository,
 * a link's remote name.
 */
final class TagSyncRepository
{
    private const string CATEGORY = self::class;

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
     * One connection's catalog, links and skips, with the name index.
     *
     * @return Result<TagSyncSnapshot>
     */
    public function loadSnapshot(TagSyncConnection $connection): Result
    {
        $bindings = [':connection_id' => [$connection->connectionId, SQLITE3_INTEGER]];
        $catalogSql = MediaServerService::tryFrom($connection->type) !== null
            ? 'SELECT name AS catalog_key, remote_tag_id, name, title_count FROM mediaserver_labels
                WHERE connection_id = :connection_id ORDER BY name COLLATE NOCASE, remote_tag_id'
            : 'SELECT remote_tag_id AS catalog_key, remote_tag_id, name, title_count FROM mediamanager_tags
                WHERE connection_id = :connection_id ORDER BY name COLLATE NOCASE, remote_tag_id';
        $catalog = $this->runner->fetchAll($catalogSql, $bindings, 'sync catalog', LogCategory::forClass(self::CATEGORY));
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $links = $this->runner->fetchAll(
            'SELECT m.id, m.remote_key, m.remote_name, m.tag_id, m.direction, t.label, t.is_archived
               FROM tag_mappings m JOIN tags t ON t.id = m.tag_id
              WHERE m.connection_id = :connection_id
              ORDER BY m.id',
            $bindings,
            'sync links',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $skips = $this->runner->fetchAll(
            'SELECT remote_key, skip_kind FROM tag_remote_skips WHERE connection_id = :connection_id',
            $bindings,
            'sync skips',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($skips->isFailure()) {
            return $skips;
        }
        $holders = $this->runner->fetchAll(
            'SELECT tag_id, id FROM tag_mappings
              WHERE tag_id IN (SELECT tag_id FROM tag_mappings WHERE connection_id = :connection_id)
              ORDER BY id',
            $bindings,
            'sync link holders',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($holders->isFailure()) {
            return $holders;
        }
        $names = $this->loadNameIndex();
        if ($names->isFailure()) {
            return $names;
        }

        $skipKinds = [];
        foreach ($skips->getValue() as $row) {
            $skipKinds[UnicodeLower::lower(RowCast::string($row['remote_key'] ?? null))] = RowCast::string($row['skip_kind'] ?? null);
        }
        $linkIdsByTag = [];
        foreach ($holders->getValue() as $row) {
            $linkIdsByTag[RowCast::int($row['tag_id'] ?? null)][] = RowCast::int($row['id'] ?? null);
        }

        return Result::successWithObject(TagSyncSnapshot::of(
            array_map(static fn(array $row): array => [
                'key' => RowCast::string($row['catalog_key'] ?? null),
                'id' => RowCast::string($row['remote_tag_id'] ?? null),
                'name' => RowCast::string($row['name'] ?? null),
                'titles' => RowCast::int($row['title_count'] ?? null),
            ], $catalog->getValue()),
            array_map(static fn(array $row): array => [
                'id' => RowCast::int($row['id'] ?? null),
                'remote_key' => RowCast::string($row['remote_key'] ?? null),
                'remote_name' => RowCast::string($row['remote_name'] ?? null),
                'tag_id' => RowCast::int($row['tag_id'] ?? null),
                'direction' => RowCast::string($row['direction'] ?? null),
                'label' => RowCast::string($row['label'] ?? null),
                'archived' => RowCast::bool($row['is_archived'] ?? null),
            ], $links->getValue()),
            $skipKinds,
            $linkIdsByTag,
            $names->getValue(),
        ), 'Tag sync snapshot loaded.', LogLevel::Debug);
    }

    /**
     * Every tag label, every name a link on a live connection holds, oldest link first, and
     * the tag each removed link's name meant.
     *
     * @return Result<TagNameIndex>
     */
    public function loadNameIndex(): Result
    {
        $tags = $this->runner->fetchAll(
            'SELECT id, label, label_normalized, is_archived, archive_kind FROM tags',
            [],
            'name index tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($tags->isFailure()) {
            return $tags;
        }
        $links = $this->runner->fetchAll(
            'SELECT m.connection_id, c.name AS connection_name, m.remote_name, m.tag_id
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE c.deleted_at IS NULL
              ORDER BY m.id',
            [],
            'name index links',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $formerLinks = $this->runner->fetchAll(
            'SELECT f.connection_id, c.name AS connection_name, f.remote_name, f.tag_id
               FROM tag_former_links f JOIN connections c ON c.id = f.connection_id
              WHERE c.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM tag_mappings m
                                 WHERE m.connection_id = f.connection_id AND UNICODE_LOWER(m.remote_name) = UNICODE_LOWER(f.remote_name))',
            [],
            'name index former links',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($formerLinks->isFailure()) {
            return $formerLinks;
        }

        return Result::successWithObject(
            new TagNameIndex($tags->getValue(), $links->getValue(), $formerLinks->getValue()),
            'Tag name index loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * Whether a tag has a use besides the given links: another link, a title it is on for whose
     * last change was not one of those links' connections, or a rule or policy.
     *
     * @param list<int> $mappingIds
     * @return Result<bool>
     */
    public function tagUsedBeyondLinks(int $tagId, array $mappingIds): Result
    {
        $bindings = [':tag_id' => [$tagId, SQLITE3_INTEGER]];
        $ids = [];
        $keys = [];
        foreach (array_values($mappingIds) as $index => $mappingId) {
            $ids[] = ':id' . $index;
            $keys[] = ':key' . $index;
            $bindings[':id' . $index] = [$mappingId, SQLITE3_INTEGER];
            $bindings[':key' . $index] = [$mappingId, SQLITE3_INTEGER];
        }
        $idList = $ids === [] ? '(NULL)' : '(' . implode(', ', $ids) . ')';
        $keyList = $keys === [] ? '(NULL)' : '(' . implode(', ', $keys) . ')';

        /* sql-identifier: two runs of bound placeholders, one per link */
        return $this->runner->exists(
            "SELECT 1 WHERE EXISTS (SELECT 1 FROM tag_mappings WHERE tag_id = :tag_id AND id NOT IN {$idList})
                OR EXISTS (SELECT 1 FROM media_title_tags WHERE tag_id = :tag_id
                            AND NOT (source_kind = 'connection'
                                     AND source_key IN (SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id IN {$keyList})))
                OR EXISTS (SELECT 1 FROM tag_definition_tags WHERE tag_id = :tag_id)",
            $bindings,
            'tag used beyond links',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Stores the app's current name for a link's remote tag, which a remote rename updates.
     *
     * @return Result<int>
     */
    public function renameLink(int $mappingId, string $remoteName): Result
    {
        return $this->runner->execute(
            'UPDATE tag_mappings SET remote_name = :remote_name, updated_at = :updated_at WHERE id = :id',
            [
                ':remote_name' => [$remoteName, SQLITE3_TEXT],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                ':id' => [$mappingId, SQLITE3_INTEGER],
            ],
            'rename link',
            LogCategory::forClass(self::CATEGORY),
        );
    }
}
