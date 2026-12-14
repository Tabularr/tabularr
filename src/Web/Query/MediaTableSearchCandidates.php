<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\LikePattern;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\TitleNormalizer;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * The files the Media table's search may find, read from indexes, so a search reads the files it
 * finds rather than every file of the library.
 *
 * {@see MediaTableSearchCondition} tests each file's name and title with LIKE, and LIKE with a
 * word in the middle reads every row: a search for `batman` read all 1,072,115 files of a large
 * library, 0.7 s to its first rows warm and 7.2 s on a first load. This condition stands beside
 * that one, `mf.id IN (...)`, and holds at least every file it finds: the files whose name the
 * trigram index of the file names finds for each spelling of a word, and the files of the titles
 * whose main title, other name, or id matches the word, and the files the index does not hold yet.
 * SQLite reads those files by their ids and tests each with the search's own condition, so the
 * search finds exactly what it found.
 *
 * A word whose spelling has no part of three characters has no condition here, because the
 * trigram index cannot look it up and most names hold such a word, so reading every file is no
 * slower. A word that folds to nothing a title holds has none either, because every title holds
 * it. The search is the AND of its words, its year, and its ids, so one of them with a condition
 * here is enough, and SQLite starts from the one it expects to find the fewest files.
 */
final class MediaTableSearchCandidates
{
    /**
     * The files the index of the file names does not hold yet: those whose id is above the largest
     * it holds, read from the index's own table of row sizes by its key. A library scan that adds
     * many files sets the index aside and builds it when its walk ends, see
     * {@see \App\Library\Scanner\FileNameIndexPause}, so meanwhile a search reads those files and
     * tests each by its name, and finds every file. While the index is in step it holds every
     * file, so this finds none and costs one seek.
     */
    private const string FILES_NOT_INDEXED = 'SELECT id FROM media_files WHERE id > (SELECT IFNULL(MAX(id), 0) FROM fts5_search_file_names_docsize)';

    private function __construct() {}

    /**
     * The conditions, one for each part of the search that has one, or [] when none has, as
     * {@see MediaTableSearchCondition::buildParsedSearchCondition()} reads the same search.
     *
     * @return list<SqlFragment>
     */
    public static function of(ParsedSearchQuery $parsed, string $rawQuery, SqlPlaceholderAllocator $alloc): array
    {
        $terms = $parsed->isEmpty() ? [$rawQuery] : $parsed->terms;
        $conditions = [];
        foreach ($terms as $term) {
            $conditions[] = self::forTerm($term, $alloc);
        }
        if ($parsed->year !== null) {
            $conditions[] = self::forYear($parsed->year, $alloc);
        }
        foreach (self::idTitleSets($parsed, $alloc) as $titles) {
            $files = self::filesOf([$titles]);
            $conditions[] = new SqlFragment('mf.id IN (' . $files->sql . ')', $files->bindings);
        }

        return array_values(array_filter($conditions, static fn(?SqlFragment $condition): bool => $condition !== null));
    }

    /**
     * For each word and the year of the search that {@see of()} gives a condition, the queries of
     * the index of the file names it reads, so {@see \App\Web\Repositories\SearchFileEstimate} asks
     * the index how many names hold them.
     *
     * @return list<non-empty-list<string>>
     */
    public static function nameQueries(ParsedSearchQuery $parsed, string $rawQuery): array
    {
        $queries = [];
        foreach ($parsed->isEmpty() ? [$rawQuery] : $parsed->terms as $term) {
            $termQueries = self::termQueries($term);
            if ($termQueries !== null) {
                $queries[] = $termQueries;
            }
        }
        if ($parsed->year !== null) {
            $queries[] = ['"' . $parsed->year . '"'];
        }

        return $queries;
    }

    /**
     * The queries of the index of the file names for each spelling of a word, or null when the
     * index cannot look up a spelling, when the word folds to nothing, or when it is a MusicBrainz
     * id, which the search finds by its own indexed columns.
     *
     * @return non-empty-list<string>|null
     */
    private static function termQueries(string $term): ?array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $term) === 1) {
            return null;
        }

        return trim(TitleNormalizer::normalize($term)) === '' ? null : FilenameTerm::trigramQueries($term);
    }

    /**
     * The files a word may find: the names the trigram index finds for each of its spellings, and
     * the files of the titles its main title, other names, or ids find, or null when
     * {@see termQueries()} has no queries for it.
     */
    private static function forTerm(string $term, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $queries = self::termQueries($term);
        if ($queries === null) {
            return null;
        }
        $folded = TitleNormalizer::normalize($term);
        $named = [];
        $bindings = [];
        foreach ($queries as $query) {
            $name = $alloc->next();
            $named[] = 'SELECT rowid FROM fts5_search_file_names WHERE fts5_search_file_names MATCH ' . $name;
            $bindings[$name] = [$query, SQLITE3_TEXT];
        }
        $titleName = $alloc->next();
        $titles = [new SqlFragment(
            "SELECT id FROM media_titles WHERE title_normalized LIKE {$titleName} ESCAPE '\\'",
            [$titleName => [LikePattern::contains($folded), SQLITE3_TEXT]],
        )];
        $other = self::otherNameTitles($folded, $alloc);
        if ($other !== null) {
            $titles[] = $other;
        }
        $id = MediaTableSearchCondition::wholeIdFragment($term, $alloc);
        if ($id !== null) {
            $titles[] = new SqlFragment('SELECT mt.id FROM media_titles mt WHERE ' . $id->sql, $id->bindings);
        }
        $files = self::filesOf($titles);

        return new SqlFragment('mf.id IN (' . implode(' UNION ', [...$named, self::FILES_NOT_INDEXED, $files->sql]) . ')', $bindings + $files->bindings);
    }

    /** The files a year may find: the titles of that year, and the names that hold its digits. */
    private static function forYear(int $year, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $match = $alloc->next();
        $titleYear = $alloc->next();
        $files = self::filesOf([new SqlFragment('SELECT mt.id FROM media_titles mt WHERE ' . ShownTitleIdentity::titleYearSql() . " = {$titleYear}", [$titleYear => [$year, SQLITE3_INTEGER]])]);

        return new SqlFragment(
            'mf.id IN (SELECT rowid FROM fts5_search_file_names WHERE fts5_search_file_names MATCH ' . $match . ' UNION ' . self::FILES_NOT_INDEXED . ' UNION ' . $files->sql . ')',
            [$match => ['"' . $year . '"', SQLITE3_TEXT]] + $files->bindings,
        );
    }

    /**
     * The titles each id operator of the search names, by their own ids and their provider's as
     * {@see ShownTitleIdentity} reads them, through the indexes of the ids. A number
     * compares equal to the stored integer exactly when its text does, which the search tests.
     *
     * @return list<SqlFragment>
     */
    private static function idTitleSets(ParsedSearchQuery $parsed, SqlPlaceholderAllocator $alloc): array
    {
        $sets = [];
        if ($parsed->imdbId !== null) {
            $tt = preg_replace('/[^a-z0-9]/i', '', $parsed->imdbId) ?? '';
            $digits = preg_replace('/\D/', '', $tt) ?? '';
            $ttName = $alloc->next();
            $digitsName = $alloc->next();
            $sets[] = new SqlFragment(
                "SELECT id FROM media_titles WHERE imdb_id IN ({$ttName}, {$digitsName}) UNION " . ShownTitleIdentity::providerTitleIdsSql(ExternalIdScheme::Imdb, $ttName),
                [$ttName => [$tt, SQLITE3_TEXT], $digitsName => [$digits, SQLITE3_TEXT]],
            );
        }
        foreach ([[ExternalIdScheme::Tvdb, $parsed->tvdbId], [ExternalIdScheme::Tmdb, $parsed->tmdbId]] as [$scheme, $value]) {
            $digits = $value === null ? '' : (preg_replace('/\D/', '', $value) ?? '');
            if (preg_match('/^[1-9][0-9]{0,17}$/', $digits) !== 1) {
                continue;
            }
            $name = $alloc->next();
            $sets[] = new SqlFragment(
                'SELECT id FROM media_titles WHERE ' . $scheme->value . "_id = {$name} UNION " . ShownTitleIdentity::providerTitleIdsSql($scheme, $name),
                [$name => [(int) $digits, SQLITE3_INTEGER]],
            );
        }

        return $sets;
    }

    /**
     * The titles another name finds, as {@see MediaTableSearchCondition} reads them, or null when
     * the word is too short for the other names.
     */
    private static function otherNameTitles(string $folded, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $expression = GeneralSearchNames::expression($folded);
        if ($expression === '' || mb_strlen(trim($folded)) < MediaTableSearchCondition::OTHER_NAME_MIN_LENGTH) {
            return null;
        }
        $match = $alloc->next();

        return new SqlFragment(
            'SELECT mtn_cand.media_title_id FROM media_title_names mtn_cand
              WHERE mtn_cand.id IN (SELECT rowid FROM fts5_search_title_names WHERE fts5_search_title_names MATCH ' . $match . ')
                AND (mtn_cand.connection_id IS NULL OR +mtn_cand.connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')',
            [$match => [$expression, SQLITE3_TEXT]],
        );
    }

    /**
     * The statement that lists the ids of the files of the titles the sets name, through the index
     * of the media items by title and that of the files by media item.
     *
     * @param non-empty-list<SqlFragment> $titles
     */
    private static function filesOf(array $titles): SqlFragment
    {
        $merged = SqlFragment::merge(' UNION ', ...$titles);

        return new SqlFragment(
            'SELECT mf_cand.id FROM media_files mf_cand JOIN media_items mi_cand ON mi_cand.id = mf_cand.media_item_id
              WHERE mi_cand.media_title_id IN (' . $merged->sql . ')',
            $merged->bindings,
        );
    }
}
