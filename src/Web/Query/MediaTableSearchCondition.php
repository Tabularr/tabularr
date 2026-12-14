<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\TitleNormalizer;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Compiles the table's free-text search into a condition on the title, the other names a source
 * gives it, the filename, and the external ids, with every term bound. An id matches only as a
 * whole.
 */
final class MediaTableSearchCondition
{
    /** The fewest characters a word needs before the search reads the other names for it. */
    public const int OTHER_NAME_MIN_LENGTH = 2;

    /**
     * Matches the set of titles {@see otherNameFragment()} reads. It names no column of the
     * statement's rows, so SQLite builds it once a statement, and {@see FilterReach} lets a rule
     * wait for a search that holds it, as it waits for one that reads no table.
     */
    public static function otherNameSetPattern(): string
    {
        return '/mt\.id IN \(SELECT mtn_search\.media_title_id FROM media_title_names mtn_search\s+WHERE mtn_search\.id IN \(SELECT rowid FROM fts5_search_title_names WHERE fts5_search_title_names MATCH :\w+\)'
            . '\s+AND \(mtn_search\.connection_id IS NULL OR ' . ConnectionInUseSql::predicatePattern('mtn_search.connection_id') . '\)\)/';
    }

    /**
     * Assemble the SQL search condition (a parenthesised AND-chain) from a
     * parsed query. Each free-text term is LIKE-matched against the diacritic-
     * folded `mt.title_normalized` (using the identically folded term) and
     * against every raw column in `$rawColumns` (using the term's spellings), and equals
     * a whole id of the title, OR'd together; all terms are AND'd. The year is an exact match of the year a person
     * sees, as {@see ShownTitleIdentity} reads it, OR
     * a LIKE fallback on `$yearFallbackColumn`, so a year that only appears in
     * that column (e.g. a filename) is not lost. Id operators become exact
     * equality clauses.
     *
     * When parsing yields no structured clause (e.g. punctuation-only input) the
     * raw query is used as a single whole-string match, preserving the previous
     * behavior.
     *
     * @param string[] $rawColumns
     */
    public static function buildParsedSearchCondition(
        ParsedSearchQuery       $parsed,
        string                  $rawQuery,
        array                   $rawColumns,
        string                  $yearFallbackColumn,
        SqlPlaceholderAllocator $alloc,
    ): SqlFragment {
        /** @var list<SqlFragment> $clauses */
        $clauses = [];

        foreach ($parsed->terms as $term) {
            $clauses[] = self::buildTermClause($term, $rawColumns, $alloc);
        }

        if ($parsed->year !== null) {
            $yearName = $alloc->next();
            $fallbackName = $alloc->next();
            $clauses[] = new SqlFragment(
                '(' . ShownTitleIdentity::titleYearSql() . " = {$yearName} OR {$yearFallbackColumn} LIKE {$fallbackName} ESCAPE '\\')",
                [
                    $yearName     => [(int) $parsed->year, SQLITE3_INTEGER],
                    $fallbackName => ['%' . self::escapeLike((string) $parsed->year) . '%', SQLITE3_TEXT],
                ],
            );
        }

        if ($parsed->imdbId !== null) {
            $tt = preg_replace('/[^a-z0-9]/i', '', $parsed->imdbId) ?? '';
            $digits = preg_replace('/\D/', '', $tt) ?? '';
            $ttName = $alloc->next();
            $digitsName = $alloc->next();
            $clauses[] = new SqlFragment(
                "(mt.imdb_id = {$ttName} OR mt.imdb_id = {$digitsName} OR mt.id IN (" . ShownTitleIdentity::providerTitleIdsSql(ExternalIdScheme::Imdb, $ttName) . '))',
                [$ttName => [$tt, SQLITE3_TEXT], $digitsName => [$digits, SQLITE3_TEXT]],
            );
        }
        if ($parsed->tvdbId !== null) {
            $digits = preg_replace('/\D/', '', $parsed->tvdbId) ?? '';
            $clauses[] = self::idOperatorClause(ExternalIdScheme::Tvdb, $digits, $alloc);
        }
        if ($parsed->tmdbId !== null) {
            $digits = preg_replace('/\D/', '', $parsed->tmdbId) ?? '';
            $clauses[] = self::idOperatorClause(ExternalIdScheme::Tmdb, $digits, $alloc);
        }

        if ($clauses === []) {
            return self::buildTermClause($rawQuery, $rawColumns, $alloc);
        }

        $merged = SqlFragment::merge(' AND ', ...$clauses);
        return new SqlFragment('(' . $merged->sql . ')', $merged->bindings);
    }

    /**
     * The test that a title on `mt` has `$digits` as its TVDB or TMDB id, its own or its provider's
     * as {@see ShownTitleIdentity} reads them. The title's own id compares as text, so `0123` finds
     * no title, and the provider's as the integer, through its index, only where the digits are
     * that integer's text.
     */
    private static function idOperatorClause(ExternalIdScheme $scheme, string $digits, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $name = $alloc->next();
        $column = 'mt.' . $scheme->value . '_id';
        if (preg_match('/^[1-9][0-9]{0,17}$/', $digits) !== 1) {
            return new SqlFragment("CAST({$column} AS TEXT) = {$name}", [$name => [$digits, SQLITE3_TEXT]]);
        }
        $number = $alloc->next();

        return new SqlFragment(
            "(CAST({$column} AS TEXT) = {$name} OR mt.id IN (" . ShownTitleIdentity::providerTitleIdsSql($scheme, $number) . '))',
            [$name => [$digits, SQLITE3_TEXT], $number => [(int) $digits, SQLITE3_INTEGER]],
        );
    }

    /**
     * Build the per-term `(title_normalized LIKE ... OR rawCol LIKE ...)`
     * fragment. The title is matched diacritic-insensitively by folding the term
     * the same way its stored key was folded; the raw columns, such as the filename,
     * are matched against the term's spellings ({@see FilenameTerm}). An id matches as a whole alone, so a short
     * number finds the files named with it and not every title whose id holds its digits.
     *
     * @param string[] $rawColumns
     */
    private static function buildTermClause(string $term, array $rawColumns, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $musicBrainzClause = self::buildMusicBrainzIdClause($term, $alloc);
        if ($musicBrainzClause !== null) {
            return $musicBrainzClause;
        }

        $foldedName = $alloc->next();
        $bindings = [
            $foldedName => ['%' . self::escapeLike(TitleNormalizer::normalize($term)) . '%', SQLITE3_TEXT],
        ];

        $ors = ["mt.title_normalized LIKE {$foldedName} ESCAPE '\\'"];
        $otherName = self::otherNameFragment($term, $alloc);
        if ($otherName !== null) {
            $ors[] = $otherName->sql;
            $bindings += $otherName->bindings;
        }
        foreach ($rawColumns as $column) {
            $spelled = FilenameTerm::fragment($term, $column, $alloc);
            $ors[] = $spelled->sql;
            $bindings += $spelled->bindings;
        }
        $id = self::wholeIdFragment($term, $alloc);
        if ($id !== null) {
            $ors[] = $id->sql;
            $bindings += $id->bindings;
        }

        return new SqlFragment('(' . implode(' OR ', $ors) . ')', $bindings);
    }

    /**
     * The test that another name a source gives the title on `mt`, as `media_title_names` holds
     * it, has a word that starts with $term, or null when $term folds to nothing a name could hold.
     *
     * The name is matched through `fts5_search_title_names`, the index the app-wide search reads,
     * because a LIKE on every name would read the whole table for each search. So a name matches
     * by the start of its words with its accents folded, where the main title matches anywhere,
     * and the index answers the set of titles once for the whole query rather than once a row. A
     * one-letter word reads no other name, because the index keeps no prefixes that short and
     * reads most of its names for one, which made a search for `a` five times slower on a large
     * library, measured 2026-11-29, while the main title still finds what it holds. A name a
     * connection that is off or deleted gave matches nothing, because that connection gives the
     * title nothing while its names stay stored.
     */
    private static function otherNameFragment(string $term, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $folded = TitleNormalizer::normalize($term);
        $expression = GeneralSearchNames::expression($folded);
        if ($expression === '' || mb_strlen(trim($folded)) < self::OTHER_NAME_MIN_LENGTH) {
            return null;
        }
        $match = $alloc->next();

        return new SqlFragment(
            "mt.id IN (SELECT mtn_search.media_title_id FROM media_title_names mtn_search
                        WHERE mtn_search.id IN (SELECT rowid FROM fts5_search_title_names WHERE fts5_search_title_names MATCH {$match})
                          AND (mtn_search.connection_id IS NULL OR " . ConnectionInUseSql::predicate('mtn_search.connection_id') . '))',
            [$match => [$expression, SQLITE3_TEXT]],
        );
    }

    /**
     * The test that a title on `mt` has $term as its whole TVDB, TMDB or IMDb id, or null when
     * $term is spelled like none of them. An IMDb id counts with and without its `tt`. The title's
     * id is its own or its provider's, as {@see ShownTitleIdentity} reads them.
     */
    public static function wholeIdFragment(string $term, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $ors = [];
        $bindings = [];
        // A longer run of digits is past what an integer holds, and no service has such an id.
        if (preg_match('/^[0-9]{1,18}$/', $term) === 1) {
            $number = $alloc->next();
            $bindings[$number] = [(int) $term, SQLITE3_INTEGER];
            $ors[] = ShownTitleIdentity::idMatchSql(ExternalIdScheme::Tvdb, $number);
            $ors[] = ShownTitleIdentity::idMatchSql(ExternalIdScheme::Tmdb, $number);
        }
        if (preg_match('/^(?:tt)?([0-9]{1,18})$/i', $term, $matches) === 1) {
            $imdb = $alloc->next();
            $bindings[$imdb] = ['tt' . $matches[1], SQLITE3_TEXT];
            $ors[] = ShownTitleIdentity::idMatchSql(ExternalIdScheme::Imdb, $imdb);
        }

        return $ors === [] ? null : new SqlFragment('(' . implode(' OR ', $ors) . ')', $bindings);
    }

    /**
     * Build an exact, indexed lookup across the source-neutral canonical MBID columns.
     *
     * MusicBrainz identifiers are UUIDs. Restricting this branch to a complete UUID keeps
     * ordinary text-search SQL unchanged and avoids leading-wildcard scans of the much
     * larger media_entries table.
     */
    private static function buildMusicBrainzIdClause(string $term, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if (preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $term,
        ) !== 1) {
            return null;
        }

        $name = $alloc->next();

        return new SqlFragment(
            "mt.id IN (
                    SELECT mt_artist.id
                      FROM media_titles mt_artist
                     WHERE mt_artist.musicbrainz_artist_id COLLATE NOCASE = {$name}
                    UNION
                    SELECT mt_release_group.id
                      FROM media_titles mt_release_group
                     WHERE mt_release_group.musicbrainz_release_group_id COLLATE NOCASE = {$name}
                    UNION
                    SELECT mt_release.id
                      FROM media_titles mt_release
                     WHERE mt_release.musicbrainz_release_id COLLATE NOCASE = {$name}
                    UNION
                    SELECT me_recording.media_title_id
                      FROM media_entries me_recording
                     WHERE me_recording.musicbrainz_recording_id COLLATE NOCASE = {$name}
                    UNION
                    SELECT me_track.media_title_id
                      FROM media_entries me_track
                     WHERE me_track.musicbrainz_track_id COLLATE NOCASE = {$name}
                    UNION
                    SELECT me_work.media_title_id
                      FROM media_entries me_work
                     WHERE me_work.musicbrainz_work_id COLLATE NOCASE = {$name}
                )",
            [$name => [strtolower($term), SQLITE3_TEXT]],
        );
    }

    /**
     * Escapes the LIKE wildcards `\`, `%` and `_`, so a user value matches literally under
     * `ESCAPE '\'`. There is no SQL quoting here, because the escaped value is bound rather
     * than interpolated, so only the wildcard characters are touched.
     */
    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
