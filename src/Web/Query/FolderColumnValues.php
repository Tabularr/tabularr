<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Library\Identity\SameIdentitySql;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\PageResolvedFields;

/**
 * The one value a column gives a folder of Folder view, which its row shows and folders sort by.
 *
 * It is the value all the folder's counted files share, by {@see TitleColumnValues}'s rule, over
 * the files the folder lists: those in the folder itself that the table's filter shows. Counted are
 * the ones that carry media and are no extra, so a subtitle or a picture among them says nothing of
 * its own. Size is the total of every file listed, duration the total of the counted, and a date a
 * file was added or changed the newest. The season columns have a value here, because a folder of
 * one season has one, and no other column that differs from file to file by nature has.
 */
final class FolderColumnValues
{
    /**
     * The columns that show one word on every folder row in place of what its files share, as
     * File Type says "Folder" there as Windows Explorer does. The header carries the word, so a
     * folder whose files the row does not read yet shows it too, and folders sort by their name.
     */
    private const array FOLDER_WORDS = ['file.file_type' => 'Folder'];

    /**
     * The name a partial gives the files it reads, so its statement holds their SELECT once, also
     * where a MediaInfo column reads the tracks of only those files.
     */
    private const string FILES = 'folder_files';

    /** The word every folder row shows in a column, or null where a folder shows what its files share. */
    public static function folderWord(string $columnKey): ?string
    {
        return self::FOLDER_WORDS[$columnKey] ?? null;
    }

    /**
     * Whether folders have a value of a column. The filename is their name, which is their first
     * order. A column worked out after the page is read has no value in SQL, as {@see TitleColumnValues::canSort()} says.
     */
    public static function canSort(string $columnKey): bool
    {
        return $columnKey !== TitleColumnValues::TITLE_COLUMN
            && !PageResolvedFields::isKey($columnKey)
            && self::folderWord($columnKey) === null
            && isset(MediaColumnReferenceCatalog::columns()[$columnKey])
            && (TitleColumnValues::canSort($columnKey) || preg_match('/(^|_)volume$/D', self::group($columnKey)) === 1);
    }

    /**
     * Whether a column's values take long enough to read for all folders that a request prepares
     * them in steps, which also lets every worker read them once. A total is read at once, and so
     * is a value counted over a title or a season, which one step takes as long for as all do.
     */
    public static function isSlow(string $columnKey): bool
    {
        return TitleColumnValues::totalOf($columnKey) === null
            && !in_array(self::group($columnKey), ['volume', 'calc_title', 'calc_volume'], true);
    }

    /** Whether the files a value is read from need the column in their projection. */
    public static function readsProjection(string $columnKey): bool
    {
        return TitleColumnValues::totalOf($columnKey) === null && !TitleColumnValues::isTrackColumn($columnKey);
    }

    /**
     * A SELECT of each folder `d`, how many files it lists `cnt`, and its value `v`.
     *
     * @param string $filesSql the SELECT of the listed files {@see MediaTableQueryBuilder::buildFolderFilesQuery()} builds
     * @param bool $narrow whether the files are a small part of the library, so only their tracks are read
     */
    public static function sql(string $columnKey, string $filesSql, bool $narrow): string
    {
        return match (TitleColumnValues::totalOf($columnKey)) {
            'size' => 'SELECT d, COUNT(1) AS cnt, SUM(size) AS v FROM (' . $filesSql . ') GROUP BY d',
            'duration' => self::durationSql($filesSql),
            default => self::named($filesSql, self::readsTracksOf($columnKey, $narrow)) . self::ofPartialSql($columnKey, self::readSql($columnKey, $narrow)),
        };
    }

    /**
     * A SELECT of what some of the files say of each folder: the files `cnt`, the counted ones `n`,
     * those with a value `c`, the least and the greatest value `a` and `b`, what they sort by `o`,
     * and one file of it `r`. {@see ofPartialSql()} takes the value from one, or from several put
     * together.
     *
     * The files are named once in its WITH clause, so the tracks of only those files are read
     * without a second copy of their SELECT, which SQLite 3.45 refused as too deep under a filter
     * on a person.
     *
     * @param bool $narrow whether the files are a small part of the library, so only their tracks are read
     */
    public static function partialSql(string $columnKey, string $filesSql, bool $narrow): string
    {
        return self::named($filesSql, self::readsTracksOf($columnKey, $narrow)) . self::readSql($columnKey, $narrow);
    }

    /**
     * The WITH clause that names the files, which leads the statement so their SELECT is nested
     * least. A statement that reads them twice, for their rows and for the tracks of only them,
     * has them worked out once into a table, which takes half the time under a filter on a person.
     * Read once, they stay part of the statement, so a sort over the whole library copies no file.
     */
    private static function named(string $filesSql, bool $readTwice): string
    {
        return 'WITH ' . self::FILES . ' AS ' . ($readTwice ? 'MATERIALIZED ' : '') . '(' . $filesSql . ') ';
    }

    /** Whether a column's value reads the tracks of only the named files, which reads them a second time. */
    private static function readsTracksOf(string $columnKey, bool $narrow): bool
    {
        return $narrow && TitleColumnValues::isTrackColumn($columnKey);
    }

    /** A partial's SELECT of the files its WITH clause names. */
    private static function readSql(string $columnKey, bool $narrow): string
    {
        [$value, $sorted, $tracks] = self::valueOf($columnKey, $narrow);
        $counted = static fn(string $sql): string => "CASE WHEN x.k THEN {$sql} END";

        // The LIMIT keeps the condition and the value from being worked out again in each aggregate.
        return 'SELECT x.d AS d, COUNT(1) AS cnt, SUM(x.k) AS n, COUNT(' . $counted('x.v') . ') AS c, MIN(' . $counted('x.v') . ') AS a, MAX(' . $counted('x.v') . ') AS b,'
            . ' MIN(' . $counted('x.o') . ') AS o, MIN(x.id) AS r'
            . ' FROM (SELECT p.id AS id, p.d AS d, ' . self::countedSql() . " AS k, {$value} AS v, {$sorted} AS o"
            . ' FROM ' . self::FILES . ' p LEFT JOIN media_items i ON i.id = p.item' . $tracks . ' LIMIT -1) x GROUP BY x.d';
    }

    /** A SELECT of each folder, its files, and its value, from a partial. */
    public static function ofPartialSql(string $columnKey, string $partialSql): string
    {
        $value = TitleColumnValues::isNewest($columnKey) ? 'b' : 'CASE WHEN n > 0 AND c = n AND a = b THEN o END';

        return 'SELECT d, cnt, ' . $value . ' AS v FROM (' . $partialSql . ')';
    }

    /**
     * A SELECT of one partial from the rows of several.
     *
     * @param string $table a quoted table of partials
     */
    public static function mergedPartialsSql(string $table): string
    {
        return 'SELECT d, SUM(cnt) AS cnt, SUM(n) AS n, SUM(c) AS c, MIN(a) AS a, MAX(b) AS b, MIN(o) AS o FROM ' . $table . ' GROUP BY d';
    }

    /**
     * A file `p` that counts: it carries media and is its title's own rather than an extra, or
     * belongs to no title. `i` is its item.
     */
    public static function countedSql(): string
    {
        return '(' . CalculatedFieldCatalog::carriesMediaSql('p') . ' AND (p.item IS NULL OR ' . TitleColumnValues::ownItemSql('i') . '))';
    }

    /**
     * One file's value of a column, what it sorts by, and the join of its tracks or "".
     *
     * @param bool $narrow whether only the tracks of the named files are read, rather than every file's
     * @return array{string, string, string}
     */
    private static function valueOf(string $columnKey, bool $narrow): array
    {
        if (TitleColumnValues::isTrackColumn($columnKey)) {
            $tracks = TitleColumnValues::tracksSql($columnKey, self::readsTracksOf($columnKey, $narrow) ? ' WHERE k.media_file_id IN (SELECT id FROM ' . self::FILES . ')' : '');

            return ['r.v', 'r.o', ' LEFT JOIN (' . $tracks . ') r ON r.f = p.id'];
        }
        $value = TitleColumnValues::fileValueSql($columnKey);

        return [$value, $value, ''];
    }

    /**
     * Each episode or film a folder holds counts once and the parts of one add up, as a title's total
     * counts them, {@see SameIdentitySql::heldKey()}. A file of several episodes has a row for each, and
     * the first of them lists the file.
     */
    private static function durationSql(string $filesSql): string
    {
        $share = SameIdentitySql::shareOfEach('g.duration', 'i', 'l')->sql;

        return 'SELECT y.d AS d, SUM(y.cnt) AS cnt, ROUND(SUM(y.v), 3) AS v FROM (SELECT p.d AS d, SUM(IFNULL(l.position, 1) = 1) AS cnt, MAX(CASE WHEN ' . self::countedSql() . " THEN {$share} END) AS v"
            . ' FROM (' . $filesSql . ') p LEFT JOIN media_items i ON i.id = p.item LEFT JOIN media_entry_items l ON l.media_item_id = i.id LEFT JOIN mediainfo_general_tracks g ON g.media_file_id = p.id'
            . ' GROUP BY p.d, i.media_title_id, CASE WHEN i.id IS NULL THEN -p.id ELSE ' . SameIdentitySql::heldKey('i', 'l')->sql . ' END) y GROUP BY y.d';
    }

    private static function group(string $columnKey): string
    {
        return explode('.', $columnKey, 2)[0];
    }
}
