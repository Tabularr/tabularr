<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;

/** Reads the satellite membership and link catalog for one title's app tag editor. */
final class TitleAppTagEditorQuery
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly ResultHandler $resultHandler)
    {
        $this->runner = $factory->createStatementRunner($main->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The connections whose rows of this title take tags or labels.
     *
     * @return Result<list<int>>
     */
    public function reachingIds(int $titleId): Result
    {
        /* sql-identifier: takesLabels() names one literal column and literal title kinds */
        return $this->runner->fetchColumnList(
            'SELECT connection_id FROM mediamanager_titles WHERE media_title_id = :title
             UNION SELECT connection_id FROM mediaserver_titles labeled
              WHERE media_title_id = :title AND ' . TitleTagMappingScopeSql::takesLabels('labeled'),
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'app tag editor connections',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<string> */
    public function configKey(int $connectionId): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT config_key FROM connections WHERE id = :id',
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'app tag editor config key',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithString(RowCast::string($read->getValue()['config_key'] ?? null));
    }

    /** @return Result<list<TitleAppTagEditorTag>> */
    public function tags(int $titleId, int $connectionId, bool $mediaServer): Result
    {
        $sql = $mediaServer
            ? "WITH held AS (
                 SELECT DISTINCT UNICODE_LOWER(CAST(j.value AS TEXT)) AS remote_key, CAST(j.value AS TEXT) AS name
                   FROM mediaserver_titles s, json_each(COALESCE(s.labels_json, '[]')) j
                  WHERE s.media_title_id = :title AND s.connection_id = :connection
               ), available AS (
                 SELECT UNICODE_LOWER(name) AS remote_key, name FROM mediaserver_labels WHERE connection_id = :connection
                 UNION ALL SELECT remote_key, name FROM held
               )
               SELECT a.remote_key, MIN(a.name) AS name, EXISTS (SELECT 1 FROM held h WHERE h.remote_key = a.remote_key) AS current
                 FROM available a GROUP BY a.remote_key ORDER BY name COLLATE NOCASE"
            : "WITH held AS (
                 SELECT DISTINCT CAST(j.value AS TEXT) AS remote_key
                   FROM mediamanager_titles s, json_each(COALESCE(s.tags_json, '[]')) j
                  WHERE s.media_title_id = :title AND s.connection_id = :connection
               ), available AS (
                 SELECT remote_tag_id AS remote_key, name FROM mediamanager_tags WHERE connection_id = :connection
                 UNION ALL SELECT remote_key, remote_key AS name FROM held h
                  WHERE NOT EXISTS (SELECT 1 FROM mediamanager_tags t WHERE t.connection_id = :connection AND t.remote_tag_id = h.remote_key)
               )
               SELECT a.remote_key, a.name, EXISTS (SELECT 1 FROM held h WHERE h.remote_key = a.remote_key) AS current
                 FROM available a ORDER BY name COLLATE NOCASE";
        /* sql-identifier: two literal queries selected by the satellite family */
        $read = $this->runner->fetchAll(
            $sql,
            [':title' => [$titleId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
            'app tag editor catalog',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(TitleAppTagEditorTag::fromRow(...), $read->getValue()));
    }

    /**
     * How many of a connection's titles have each tag here, from any source, which is how many
     * titles a link that sends the tag adds it to. A media server counts only the movies and
     * series it takes labels on.
     *
     * @return Result<array<int, int>> tag id to titles
     */
    public function tagTitleCounts(int $connectionId, bool $mediaServer): Result
    {
        /* sql-identifier: takesLabels() names one literal column and literal title kinds, and the satellite table is one of two literals */
        $read = $this->runner->fetchAll(
            'SELECT a.tag_id, COUNT(DISTINCT a.media_title_id) AS titles FROM media_title_tags a
              WHERE a.media_title_id IN (SELECT held.media_title_id FROM ' . ($mediaServer ? 'mediaserver_titles' : 'mediamanager_titles') . ' held
                                          WHERE held.connection_id = :connection' . ($mediaServer ? ' AND ' . TitleTagMappingScopeSql::takesLabels('held') : '') . ')
              GROUP BY a.tag_id',
            [':connection' => [$connectionId, SQLITE3_INTEGER]],
            'app tag editor tag title counts',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $counts = [];
        foreach ($read->getValue() as $row) {
            $counts[RowCast::int($row['tag_id'] ?? null)] = RowCast::int($row['titles'] ?? null);
        }

        return Result::successWithArray($counts);
    }

    /**
     * A connection's links, each with the values a catalog tag matches it by. A media manager's
     * link matches its key exactly and the ids of the catalog's tags of that name, as
     * TitleTagRemoteMatches resolves them. A media server's link matches its key and the name
     * of the label its key is the id of, which the editor compares case folded, so the other
     * spellings TitleTagRemoteMatches finds on every title of the server change nothing here.
     * Both read the connection's catalog once, rather than once per link or every title.
     *
     * @return Result<list<TitleAppTagEditorLink>>
     */
    public function links(int $connectionId, bool $mediaServer): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT t.*, m.id AS mapping_id, m.connection_id, m.remote_key, m.remote_name, m.direction, m.enabled
               FROM tag_mappings m JOIN tags t ON t.id = m.tag_id
              WHERE m.connection_id = :connection ORDER BY m.id',
            [':connection' => [$connectionId, SQLITE3_INTEGER]],
            'app tag editor links',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        /* sql-identifier: two literal catalog tables selected by the satellite family */
        $catalog = $this->runner->fetchAll(
            'SELECT remote_tag_id, name FROM ' . ($mediaServer ? 'mediaserver_labels' : 'mediamanager_tags') . ' WHERE connection_id = :connection',
            [':connection' => [$connectionId, SQLITE3_INTEGER]],
            'app tag editor link catalog',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $namesById = [];
        $idsByName = [];
        foreach ($catalog->getValue() as $tag) {
            $id = RowCast::string($tag['remote_tag_id'] ?? null);
            $name = RowCast::string($tag['name'] ?? null);
            $namesById[$id] = $name;
            $idsByName[UnicodeLower::lower($name)][] = $id;
        }
        $links = [];
        foreach ($read->getValue() as $row) {
            $key = RowCast::string($row['remote_key'] ?? null);
            $values = $mediaServer
                ? [$key, ...(isset($namesById[$key]) ? [$namesById[$key]] : [])]
                : [$key, ...($idsByName[UnicodeLower::lower($key)] ?? [])];
            $links[] = TitleAppTagEditorLink::fromRow($row, array_values(array_unique($values)));
        }

        return Result::successWithArray($links);
    }
}
