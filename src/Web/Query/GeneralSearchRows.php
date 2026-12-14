<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\Model\LibraryKind;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\BuiltQuery;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Web\Config\GeneralSearchTypeCatalog;

/**
 * The statements that read the rows a search shows, by id, and leave out those that do not qualify.
 *
 * Every row has the columns {@see \App\Web\Models\GeneralSearchResult::fromRow()} reads.
 */
final class GeneralSearchRows
{
    /** The columns only a file fills. */
    private const string NO_FILE = 'NULL AS title_kind, NULL AS library_file_id, NULL AS library_file_path';

    private function __construct() {}

    /**
     * @param non-empty-list<int> $ids
     * @param list<string> $types the title types asked for
     * @param list<string> $hiddenRoots folders whose titles are left out, the work folders
     */
    public static function titles(array $ids, array $types, array $hiddenRoots, ?int $year): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $conditions = [SqlFragment::inList('mt.id', $ids, $allocator), self::titleTypes($types, $allocator)];
        foreach ($hiddenRoots as $root) {
            $hidden = PathScopeCondition::directoryFragment($root, $allocator, PathScopeColumn::TitlePath);
            if ($hidden !== null) {
                $conditions[] = SqlFragment::merge('', SqlFragment::raw('NOT ('), $hidden, SqlFragment::raw(')'));
            }
        }
        if ($year !== null) {
            $conditions[] = self::year(ShownTitleIdentity::titleYearSql(), 'mt.title_normalized', $year, $allocator);
        }
        $untyped = $allocator->next();
        $where = SqlFragment::merge(' AND ', ...$conditions);

        return new BuiltQuery(
            "SELECT COALESCE(mt.kind, {$untyped}) AS entity_type, mt.id AS entity_id, mt.id AS media_title_id,
                    COALESCE(NULLIF(mt.title, ''), '-') AS title, NULL AS parent_title, mt.artist, mt.title_path,
                    " . ShownTitleIdentity::titleYearSql() . " AS release_year, CAST(mt.tvdb_id AS TEXT) AS tvdb_id, CAST(mt.tmdb_id AS TEXT) AS tmdb_id,
                    mt.imdb_id, NULL AS volume_number, NULL AS entry_number, " . self::NO_FILE . "
               FROM media_titles mt
              WHERE {$where->sql}",
            $where->bindings + [$untyped => [MediaKind::Movie->titleKind(), SQLITE3_TEXT]],
        );
    }

    /**
     * @param non-empty-list<int> $ids
     * @param non-empty-list<MediaKind> $kinds the kinds whose entries are asked for
     */
    public static function entries(array $ids, array $kinds, ?int $year): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $arms = [];
        $bindings = [];
        foreach ($kinds as $kind) {
            $kindName = $allocator->next();
            $typeName = $allocator->next();
            $arms[] = "WHEN {$kindName} THEN {$typeName}";
            $bindings[$kindName] = [$kind->titleKind(), SQLITE3_TEXT];
            $bindings[$typeName] = [(string) $kind->entrySearchType(), SQLITE3_TEXT];
        }
        $conditions = [
            SqlFragment::inList('me.id', $ids, $allocator),
            SqlFragment::inList('mt.kind', array_map(static fn(MediaKind $kind): string => $kind->titleKind(), $kinds), $allocator),
        ];
        $released = 'COALESCE(CAST(substr(me.release_date, 1, 4) AS INTEGER), ' . ShownTitleIdentity::titleYearSql() . ')';
        if ($year !== null) {
            $conditions[] = self::year($released, 'me.name', $year, $allocator);
        }
        $where = SqlFragment::merge(' AND ', ...$conditions);

        // An entry with no name keeps none. Its parent's title would list a whole season as the
        // same show name, and the presenter shows the ordinal instead.
        return new BuiltQuery(
            'SELECT CASE mt.kind ' . implode(' ', $arms) . " END AS entity_type, me.id AS entity_id, mt.id AS media_title_id,
                    COALESCE(NULLIF(me.name, ''), '') AS title, mt.title AS parent_title, mt.artist, mt.title_path,
                    {$released} AS release_year, CAST(mt.tvdb_id AS TEXT) AS tvdb_id, CAST(mt.tmdb_id AS TEXT) AS tmdb_id,
                    mt.imdb_id, mv.number AS volume_number, me.number AS entry_number, " . self::NO_FILE . "
               FROM media_entries me
               JOIN media_titles mt ON mt.id = me.media_title_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE {$where->sql}",
            $where->bindings + $bindings,
        );
    }

    /**
     * The ids among $ids of people some title or entry credits.
     *
     * @param non-empty-list<int> $ids
     */
    public static function creditedPeople(array $ids): BuiltQuery
    {
        $run = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return new BuiltQuery(
            'SELECT p.id AS id FROM people p
              WHERE p.id IN (' . $run->sql . ')
                AND (EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = p.id AND ' . ConnectionInUseSql::creditCounts('mtp') . ')
                     OR EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = p.id))',
            $run->bindings,
        );
    }

    /**
     * Live files outside the work folders.
     *
     * @param non-empty-list<int> $ids
     */
    public static function files(array $ids): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $run = SqlFragment::placeholders($ids, $allocator, SQLITE3_INTEGER);
        $kind = $allocator->next();

        return new BuiltQuery(
            "SELECT '" . GeneralSearchTypeCatalog::FILE . "' AS entity_type, mf.id AS entity_id, mt.id AS media_title_id,
                    mf.filename AS title, mt.title AS parent_title, mt.artist, mt.title_path, " . ShownTitleIdentity::titleYearSql() . " AS release_year,
                    NULL AS tvdb_id, NULL AS tmdb_id, NULL AS imdb_id, NULL AS volume_number, NULL AS entry_number,
                    mt.kind AS title_kind, mf.id AS library_file_id, mf.file_path AS library_file_path
               FROM media_files mf
               LEFT JOIN media_items mi ON mi.id = mf.media_item_id
               LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.id IN ({$run->sql}) AND mf.deleted_at IS NULL
                AND COALESCE(mf.library_id, 0) NOT IN (SELECT id FROM libraries WHERE kind = {$kind})",
            $run->bindings + [$kind => [LibraryKind::WorkFolder->value, SQLITE3_TEXT]],
        );
    }

    /**
     * The row of an artist or a person, which its name alone gives.
     *
     * @return array<string, mixed>
     */
    public static function named(string $type, GeneralSearchCandidate $candidate): array
    {
        return [
            'entity_type' => $type, 'entity_id' => $candidate->id, 'media_title_id' => null,
            'title' => trim($candidate->name), 'title_path' => '',
        ];
    }

    /**
     * The test that a hit came out in $year, or has the year in its own name, as
     * Blade Runner 2049 does.
     */
    private static function year(string $yearSql, string $nameSql, int $year, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $yearName = $allocator->next();
        $textName = $allocator->next();

        return new SqlFragment(
            "({$yearSql} = {$yearName} OR {$nameSql} LIKE {$textName})",
            [$yearName => [$year, SQLITE3_INTEGER], $textName => ['%' . $year . '%', SQLITE3_TEXT]],
        );
    }

    /** @param list<string> $types */
    private static function titleTypes(array $types, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $kinds = array_values(array_filter(array_map(GeneralSearchTypeCatalog::titleKindOf(...), $types)));
        $known = SqlFragment::inList(
            'mt.kind',
            array_map(static fn(MediaKind $kind): string => $kind->titleKind(), $kinds),
            $allocator,
        );

        // A title with no kind is listed as a movie, so the movie type finds it.
        return in_array(MediaKind::Movie, $kinds, true)
            ? new SqlFragment('(' . $known->sql . ' OR mt.kind IS NULL)', $known->bindings)
            : $known;
    }
}
