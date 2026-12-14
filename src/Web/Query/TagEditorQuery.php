<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Reads what the tag editor shows: one tag with its links and the sources of its titles, the
 * app tags a connection could link, and the tags another one could merge into.
 */
final class TagEditorQuery
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * One tag, or null when it no longer exists.
     *
     * A link's title count is the titles its pull assigned here, so the counts under Linked
     * app tags add up with the manual and rule counts to where the tag's titles come from. A
     * link of a deleted connection is left out, as the tag views leave it out.
     *
     * @return Result<TagEditorTag|null>
     */
    public function tag(int $tagId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT * FROM tags WHERE id = :id',
            [':id' => [$tagId, SQLITE3_INTEGER]],
            'editor tag',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $tagRow = $row->getValue();
        if ($tagRow === null) {
            return Result::success('The tag no longer exists.', LogLevel::Debug);
        }

        $sources = $this->runner->fetchAll(
            'SELECT source_kind, source_key, COUNT(DISTINCT media_title_id) AS titles
               FROM media_title_tags WHERE tag_id = :id GROUP BY source_kind, source_key',
            [':id' => [$tagId, SQLITE3_INTEGER]],
            'editor tag sources',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($sources->isFailure()) {
            return $sources;
        }
        $total = $this->runner->fetchOne(
            'SELECT COUNT(DISTINCT media_title_id) AS titles FROM media_title_tags WHERE tag_id = :id',
            [':id' => [$tagId, SQLITE3_INTEGER]],
            'editor tag titles',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($total->isFailure()) {
            return $total;
        }
        $byLink = [];
        $manual = 0;
        $rule = 0;
        foreach ($sources->getValue() as $source) {
            $titles = RowCast::int($source['titles'] ?? null);
            $kind = RowCast::string($source['source_kind'] ?? null);
            $key = RowCast::string($source['source_key'] ?? null);
            if ($kind === 'integration' && str_starts_with($key, 'mapping:')) {
                $byLink[(int) substr($key, 8)] = $titles;
            } elseif ($kind === 'manual') {
                $manual += $titles;
            } elseif ($kind === 'rule') {
                $rule += $titles;
            }
        }

        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $links = $this->runner->fetchAll(
            'SELECT m.id, m.connection_id, c.name AS connection_name, c.type AS connection_type,
                    m.remote_key, m.remote_name, m.direction, ' . HeldTagLink::columnsSql('m') . ',
                    (SELECT COUNT(*) FROM tag_owed_pushes o WHERE o.mapping_id = m.id AND o.last_error IS NOT NULL) AS waiting_pushes,
                    (SELECT o.last_error FROM tag_owed_pushes o WHERE o.mapping_id = m.id AND o.last_error IS NOT NULL
                      ORDER BY o.updated_at DESC, o.id DESC LIMIT 1) AS waiting_reason
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.tag_id = :id AND c.deleted_at IS NULL
              ORDER BY c.name COLLATE NOCASE, m.remote_name COLLATE NOCASE, m.id',
            [':id' => [$tagId, SQLITE3_INTEGER]],
            'editor tag links',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $items = [];
        foreach ($links->getValue() as $link) {
            $link['title_count'] = $byLink[RowCast::int($link['id'] ?? null)] ?? 0;
            $item = TagViewLink::fromRow($link);
            // A held link under another name says what Keep New Name would send into that tag.
            if ($item->appName !== '') {
                $adds = TitleTagOutboundDiffer::addsOnceKept($this->runner, $item->id);
                if ($adds->isFailure()) {
                    return $adds;
                }
                $item = $item->withKeepAdds($adds->getValue());
            }
            $items[] = $item;
        }

        return Result::successWithObject(TagEditorTag::fromRow(
            $tagRow,
            $items,
            RowCast::int($total->getValue()['titles'] ?? null),
            $manual,
            $rule,
        ), 'Tag loaded.', LogLevel::Debug);
    }

    /** @return Result<list<array{id: int, title: string, year: int|null, files: int}>> */
    public function titles(int $tagId): Result
    {
        /* sql-identifier: the year is ShownTitleIdentity's code-built SQL */
        $rows = $this->runner->fetchAll(
            'WITH shown_titles AS MATERIALIZED (
                 SELECT DISTINCT mt.id, mt.title, ' . ShownTitleIdentity::titleYearSql() . ' AS shown_year
                   FROM media_title_tags mtt JOIN media_titles mt ON mt.id = mtt.media_title_id
                  WHERE mtt.tag_id = :id
                  ORDER BY mt.title COLLATE NOCASE, shown_year, mt.id
                  LIMIT :limit
             )
             SELECT st.id, st.title, st.shown_year,
                    (SELECT COUNT(*)
                       FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = st.id AND mf.deleted_at IS NULL) AS file_count
               FROM shown_titles st
              ORDER BY st.title COLLATE NOCASE, st.shown_year, st.id
              LIMIT :limit',
            [
                ':id' => [$tagId, SQLITE3_INTEGER],
                ':limit' => [SettingsRegistry::TITLE_TAG_TITLES_DIALOG_LIMIT, SQLITE3_INTEGER],
            ],
            'tag titles',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id' => RowCast::int($row['id'] ?? null),
            'title' => RowCast::string($row['title'] ?? null),
            'year' => $row['shown_year'] === null ? null : RowCast::int($row['shown_year']),
            'files' => RowCast::int($row['file_count'] ?? null),
        ], $rows->getValue()));
    }

    /**
     * The app tags of one connection that no link holds yet, most used first, which the
     * Link an App Tag field offers.
     *
     * @return Result<list<array{name: string, titles: int}>>
     */
    public function linkChoices(int $connectionId, string $connectionType): Result
    {
        $sql = MediaServerService::tryFrom($connectionType) !== null
            ? 'SELECT name, MAX(title_count) AS titles FROM mediaserver_labels l
                WHERE l.connection_id = :connection_id
                  AND NOT EXISTS (SELECT 1 FROM tag_mappings m
                                   WHERE m.connection_id = l.connection_id AND UNICODE_LOWER(m.remote_key) = UNICODE_LOWER(l.name))
                GROUP BY UNICODE_LOWER(name)
                ORDER BY titles DESC, name COLLATE NOCASE'
            : 'SELECT name, title_count AS titles FROM mediamanager_tags t
                WHERE t.connection_id = :connection_id
                  AND NOT EXISTS (SELECT 1 FROM tag_mappings m
                                   WHERE m.connection_id = t.connection_id
                                     AND (m.remote_key = t.remote_tag_id OR UNICODE_LOWER(m.remote_key) = UNICODE_LOWER(t.name)))
                ORDER BY titles DESC, name COLLATE NOCASE';
        $rows = $this->runner->fetchAll(
            $sql,
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'link choices',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['name' => RowCast::string($row['name'] ?? null), 'titles' => RowCast::int($row['titles'] ?? null)],
            $rows->getValue(),
        ), 'Link choices loaded.', LogLevel::Debug);
    }

    /**
     * Every tag that is not archived and is not this one, by label, which Merge Into offers.
     *
     * @return Result<list<array{id: int, label: string}>>
     */
    public function mergeTargets(int $tagId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, label FROM tags WHERE is_archived = 0 AND id <> :id ORDER BY label_normalized, id',
            [':id' => [$tagId, SQLITE3_INTEGER]],
            'merge targets',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['id' => RowCast::int($row['id'] ?? null), 'label' => RowCast::string($row['label'] ?? null)],
            $rows->getValue(),
        ), 'Merge targets loaded.', LogLevel::Debug);
    }
}
