<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\BuiltQuery;
use App\Core\Database\LikePattern;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * The statements that find the app-wide search's candidates by name, each bounded by its own LIMIT.
 *
 * A name that starts with the query is read off a name index in one run, so a short prefix costs
 * the same however many names match it. A name that holds a word starting with it comes from the
 * full-text index as row ids alone. Ranking by `bm25()` reads a page for each match, so no
 * statement here does: {@see GeneralSearchCandidate} ranks the names in PHP.
 *
 * A statement with a LIMIT neither filters nor sorts what it walks, so the rows it returns are the
 * rows it read. The two that walk a whole name index say so.
 */
final class GeneralSearchNames
{
    /** Ends the range of names that start with a prefix, as the last character Unicode has. */
    private const string AFTER_PREFIX = "\u{10FFFF}";

    private function __construct() {}

    /** Titles by their normalized main title, from `idx_media_titles_search_name`. */
    public static function titlesStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT mt.id AS id, mt.title_normalized AS name, mt.kind, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year
               FROM media_titles mt INDEXED BY idx_media_titles_search_name
              WHERE mt.title_normalized >= :from AND mt.title_normalized < :to
              ORDER BY mt.title_normalized',
            $prefix,
            $limit,
        );
    }

    /**
     * Titles by another of their names, from `idx_media_title_names_search_name`. A name whose
     * connection is off is read with `in_use` 0 rather than filtered out, so the walk reads no more
     * rows than its LIMIT, and the caller drops it.
     */
    public static function namesStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT n.media_title_id AS id, n.name_normalized AS name,
                    (n.connection_id IS NULL OR ' . ConnectionInUseSql::row('c') . ') AS in_use
               FROM media_title_names n INDEXED BY idx_media_title_names_search_name
               LEFT JOIN connections c ON c.id = n.connection_id
              WHERE n.name_normalized >= :from AND n.name_normalized < :to
              ORDER BY n.name_normalized',
            $prefix,
            $limit,
        );
    }

    /** Album artists, one row per album, from `idx_media_titles_search_artist`. */
    public static function artistsStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT id, artist AS name, kind
               FROM media_titles INDEXED BY idx_media_titles_search_artist
              WHERE artist COLLATE NOCASE >= :from AND artist COLLATE NOCASE < :to
              ORDER BY artist COLLATE NOCASE',
            $prefix,
            $limit,
        );
    }

    /** Episodes and tracks by their names, from `idx_media_entries_search_name`. */
    public static function entriesStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT id, name
               FROM media_entries INDEXED BY idx_media_entries_search_name
              WHERE name COLLATE NOCASE >= :from AND name COLLATE NOCASE < :to
              ORDER BY name COLLATE NOCASE',
            $prefix,
            $limit,
        );
    }

    /** People by their names, from `idx_people_name_nocase`. */
    public static function peopleStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT id, name
               FROM people INDEXED BY idx_people_name_nocase
              WHERE name COLLATE NOCASE >= :from AND name COLLATE NOCASE < :to
              ORDER BY name COLLATE NOCASE',
            $prefix,
            $limit,
        );
    }

    /** Live files by their names, from `idx_media_files_sort_filename`. */
    public static function filesStarting(string $prefix, int $limit): BuiltQuery
    {
        return self::range(
            'SELECT mf.id AS id, mf.filename AS name
               FROM media_files mf INDEXED BY ' . GeneralSearchFileBranch::INDEX . '
              WHERE mf.deleted_at IS NULL AND mf.filename COLLATE NOCASE >= :from AND mf.filename COLLATE NOCASE < :to
              ORDER BY ' . GeneralSearchFileBranch::NAME_ORDER,
            $prefix,
            $limit,
        );
    }

    /** The titles whose main title holds words the expression names. */
    public static function titlesHolding(string $match, int $limit): BuiltQuery
    {
        return self::matches('SELECT rowid AS id FROM fts5_search_titles WHERE fts5_search_titles MATCH :match', $match, $limit);
    }

    /** The rows of `media_title_names` whose name holds words the expression names. */
    public static function namesHolding(string $match, int $limit): BuiltQuery
    {
        return self::matches('SELECT rowid AS id FROM fts5_search_title_names WHERE fts5_search_title_names MATCH :match', $match, $limit);
    }

    /** The entries whose name holds words the expression names. */
    public static function entriesHolding(string $match, int $limit): BuiltQuery
    {
        return self::matches('SELECT rowid AS id FROM fts5_search_entries WHERE fts5_search_entries MATCH :match', $match, $limit);
    }

    /** The people whose name holds words the expression names. */
    public static function peopleHolding(string $match, int $limit): BuiltQuery
    {
        return self::matches('SELECT rowid AS id FROM fts5_search_people WHERE fts5_search_people MATCH :match', $match, $limit);
    }

    /**
     * The names of the titles $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function titleNames(array $ids): BuiltQuery
    {
        return self::byIds('SELECT mt.id AS id, mt.title_normalized AS name, mt.kind, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year FROM media_titles mt WHERE mt.id', $ids);
    }

    /**
     * The names and the titles of the rows of `media_title_names` $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function otherNames(array $ids): BuiltQuery
    {
        return self::byIds('SELECT media_title_id AS id, name_normalized AS name FROM media_title_names WHERE ' . TitleNameRepository::SOURCE_IN_USE . ' AND id', $ids);
    }

    /**
     * The album artists of the titles $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function artistNames(array $ids): BuiltQuery
    {
        return self::byIds('SELECT id, artist AS name, kind FROM media_titles WHERE id', $ids);
    }

    /**
     * The names of the entries $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function entryNames(array $ids): BuiltQuery
    {
        return self::byIds('SELECT id, name FROM media_entries WHERE id', $ids);
    }

    /**
     * The names of the people $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function personNames(array $ids): BuiltQuery
    {
        return self::byIds('SELECT id, name FROM people WHERE id', $ids);
    }

    /**
     * Every title whose main title holds the terms, by one pass of its name index. It answers a
     * word so common that reading its titles one by one would cost a page each.
     *
     * @param non-empty-list<string> $terms
     */
    public static function titlesContaining(array $terms): BuiltQuery
    {
        return self::contains(
            'SELECT mt.id AS id, mt.title_normalized AS name, mt.kind, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year
               FROM media_titles mt INDEXED BY idx_media_titles_search_name
              WHERE ',
            'mt.title_normalized',
            $terms,
        );
    }

    /**
     * Every title another of whose names holds the terms, by one pass of that index. The pass is
     * a statement for each first letter, so it can end between two of them.
     *
     * @param non-empty-list<string> $terms
     * @return non-empty-list<BuiltQuery>
     */
    public static function namesContaining(array $terms): array
    {
        $statements = [];
        $from = '';
        foreach ([...range('a', 'z'), '{', self::AFTER_PREFIX] as $to) {
            $statement = self::contains(
                'SELECT media_title_id AS id, name_normalized AS name
                   FROM media_title_names INDEXED BY idx_media_title_names_search_name
                  WHERE name_normalized >= :from AND name_normalized < :to AND ' . TitleNameRepository::SOURCE_IN_USE . ' AND ',
                'name_normalized',
                $terms,
            );
            $statements[] = new BuiltQuery($statement->sql, [':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT], ...$statement->bindings]);
            $from = $to;
        }

        return $statements;
    }

    /** The titles the query's id operators name, or null when it has none. */
    public static function titlesOfOperators(ParsedSearchQuery $parsed, int $limit): ?BuiltQuery
    {
        $conditions = self::operatorConditions($parsed, new SqlPlaceholderAllocator());
        if ($conditions === []) {
            return null;
        }
        $where = SqlFragment::merge(' AND ', ...$conditions);

        return new BuiltQuery(
            'SELECT mt.id AS id, mt.title_normalized AS name FROM media_titles mt WHERE ' . $where->sql . ' LIMIT ' . $limit,
            $where->bindings,
        );
    }

    /**
     * The query's id operators as tests on `mt`, each an equality on an index, which finds a title
     * by its own id or its provider's, as {@see ShownTitleIdentity} reads them.
     *
     * @return list<SqlFragment>
     */
    public static function operatorConditions(ParsedSearchQuery $parsed, SqlPlaceholderAllocator $allocator): array
    {
        $conditions = [];
        if ($parsed->imdbId !== null) {
            $name = $allocator->next();
            $conditions[] = new SqlFragment(ShownTitleIdentity::idMatchSql(ExternalIdScheme::Imdb, $name), [$name => [$parsed->imdbId, SQLITE3_TEXT]]);
        }
        if ($parsed->tvdbId !== null) {
            $name = $allocator->next();
            $conditions[] = new SqlFragment(ShownTitleIdentity::idMatchSql(ExternalIdScheme::Tvdb, $name), [$name => [(int) $parsed->tvdbId, SQLITE3_INTEGER]]);
        }
        if ($parsed->tmdbId !== null) {
            $name = $allocator->next();
            $conditions[] = new SqlFragment(ShownTitleIdentity::idMatchSql(ExternalIdScheme::Tmdb, $name), [$name => [(int) $parsed->tmdbId, SQLITE3_INTEGER]]);
        }

        return $conditions;
    }

    /** The titles with $term as their whole TVDB, TMDB or IMDb id, or null when it is spelled like none. */
    public static function titlesOfId(string $term, int $limit): ?BuiltQuery
    {
        $id = MediaTableSearchCondition::wholeIdFragment($term, new SqlPlaceholderAllocator());

        return $id === null ? null : new BuiltQuery(
            'SELECT mt.id AS id, mt.title_normalized AS name FROM media_titles mt WHERE ' . $id->sql . ' LIMIT ' . $limit,
            $id->bindings,
        );
    }

    /**
     * Every title of one of the kinds, and of the year when there is one, by one pass of its name
     * index. A title is of a year it came out in or has in its main title.
     *
     * @param non-empty-list<string> $kinds
     */
    public static function titlesOf(array $kinds, ?int $year): BuiltQuery
    {
        $run = SqlFragment::placeholders($kinds, new SqlPlaceholderAllocator());

        return new BuiltQuery(
            'SELECT mt.id AS id, mt.title_normalized AS name, mt.kind, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year
               FROM media_titles mt INDEXED BY idx_media_titles_search_name
              WHERE (mt.kind IN (' . $run->sql . ') OR mt.kind IS NULL)' . ($year === null ? '' : ' AND (' . ShownTitleIdentity::titleYearSql() . ' = :year OR mt.title_normalized LIKE :text)'),
            [...$run->bindings, ...($year === null ? [] : [':year' => [$year, SQLITE3_INTEGER], ':text' => ['%' . $year . '%', SQLITE3_TEXT]])],
        );
    }

    /**
     * The other names of the titles $ids names.
     *
     * @param non-empty-list<int> $ids
     */
    public static function namesOfTitles(array $ids): BuiltQuery
    {
        return self::byIds('SELECT media_title_id AS id, name_normalized AS name FROM media_title_names WHERE ' . TitleNameRepository::SOURCE_IN_USE . ' AND media_title_id', $ids);
    }

    /** An FTS5 expression that a name holds, for each term, a word starting with it. */
    public static function expression(string ...$terms): string
    {
        $parts = [];
        foreach ($terms as $term) {
            $trimmed = trim($term);
            if ($trimmed !== '') {
                $parts[] = '"' . str_replace('"', '""', $trimmed) . '"*';
            }
        }

        return implode(' AND ', $parts);
    }

    private static function range(string $sql, string $prefix, int $limit): BuiltQuery
    {
        return new BuiltQuery($sql . ' LIMIT ' . $limit, [
            ':from' => [$prefix, SQLITE3_TEXT],
            ':to' => [$prefix . self::AFTER_PREFIX, SQLITE3_TEXT],
        ]);
    }

    private static function matches(string $sql, string $match, int $limit): BuiltQuery
    {
        return new BuiltQuery($sql . ' LIMIT ' . $limit, [':match' => [$match, SQLITE3_TEXT]]);
    }

    /** @param non-empty-list<int> $ids */
    private static function byIds(string $sql, array $ids): BuiltQuery
    {
        $run = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return new BuiltQuery($sql . ' IN (' . $run->sql . ')', $run->bindings);
    }

    /** @param non-empty-list<string> $terms */
    private static function contains(string $sql, string $column, array $terms): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $conditions = [];
        foreach ($terms as $term) {
            $name = $allocator->next();
            $conditions[] = new SqlFragment(
                "{$column} LIKE {$name} ESCAPE '\\'",
                [$name => [LikePattern::contains($term), SQLITE3_TEXT]],
            );
        }
        $where = SqlFragment::merge(' AND ', ...$conditions);

        return new BuiltQuery($sql . $where->sql, $where->bindings);
    }
}
