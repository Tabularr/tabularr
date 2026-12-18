<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Model\MediaKind;
use App\Core\Database\SqlFragment;
use App\Library\Extensions\FileTypeService;
use App\Library\Identity\MediaItemKind;

/**
 * Which NFO row speaks for a file, a title, or an episode, as SQL the media table and its filters
 * share. Every argument is a code-built SQL expression.
 */
final class NfoWinningRow
{
    /** The row that speaks for a title, as `$alias`. */
    public static function titleJoin(string $alias, string $titleIdExpr): string
    {
        return 'JOIN nfo_titles ' . $alias . ' ON ' . $alias . '.media_title_id = ' . $titleIdExpr . ' AND ' . $alias . '.is_winner = 1';
    }

    /** One column of the row that speaks for a title. `$column` is a catalog column name. */
    public static function titleColumnSubquery(string $column, string $titleIdExpr): string
    {
        return '(SELECT _nfc."' . $column . '" FROM nfo_titles _nfc WHERE _nfc.media_title_id = ' . $titleIdExpr . ' AND _nfc.is_winner = 1)';
    }

    /** The row that speaks for a season, as `$alias`. */
    public static function volumeJoin(string $alias, string $titleIdExpr, string $numberExpr): string
    {
        return 'JOIN nfo_volumes ' . $alias . ' ON ' . $alias . '.media_title_id = ' . $titleIdExpr
            . ' AND ' . $alias . '.volume_number = ' . $numberExpr . ' AND ' . $alias . '.speaks = 1';
    }

    /** The block that speaks for an episode, as `$alias`. One whose numbers are not its video's joins none. */
    public static function entryJoin(string $alias, string $entryIdExpr): string
    {
        return 'JOIN nfo_entries ' . $alias . ' ON ' . $alias . '.media_entry_id = ' . $entryIdExpr . ' AND ' . $alias . '.is_winner = 1';
    }

    /**
     * The id of a video's NFO file: the one named after it, else its movie's `movie.nfo`. A text file
     * of a release that is no NFO gives way to the other. A track's is its album's `album.nfo`.
     */
    public static function fileIdSubquery(string $fileAlias): string
    {
        $path = $fileAlias . '.file_path';
        $named = 'substr(' . $path . ', 1, length(' . $path . ') - length(' . $fileAlias . ".file_extension)) || 'nfo'";
        $movie = "(SELECT _nft.title_path || '/movie.nfo' FROM media_items _nfi JOIN media_titles _nft ON _nft.id = _nfi.media_title_id"
            . " WHERE _nfi.id = " . $fileAlias . ".media_item_id AND _nfi.kind = '" . MediaItemKind::MEDIA . "' AND _nft.kind = '" . MediaKind::Movie->titleKind() . "')";

        $album = "(SELECT _nft.title_path || '/album.nfo' FROM media_items _nfi JOIN media_titles _nft ON _nft.id = _nfi.media_title_id"
            . ' WHERE _nfi.id = ' . $fileAlias . ".media_item_id AND _nft.kind = '" . MediaKind::Music->titleKind() . "')";

        return '(CASE WHEN ' . self::isTrack($fileAlias) . ' THEN (SELECT _nff.id FROM nfo_files _nff WHERE _nff.file_path = ' . $album . ' AND _nff.deleted_at IS NULL)'
            . ' WHEN ' . self::isVideo($fileAlias) . ' THEN (SELECT _nff.id FROM nfo_files _nff WHERE _nff.file_path IN (' . $named . ', ' . $movie . ')'
            . " AND _nff.deleted_at IS NULL ORDER BY _nff.state_kind IS 'not_nfo', substr(_nff.file_path, -10) = '/movie.nfo' LIMIT 1) END)";
    }

    /** The ids of the videos and tracks whose NFO file, as `_nf`, satisfies `$condition`. */
    public static function fileIdsWhere(SqlFragment $condition): SqlFragment
    {
        $live = '_nf.deleted_at IS NULL AND (' . $condition->sql . ')';
        $video = '_nfv.deleted_at IS NULL AND ' . self::isVideo('_nfv');
        $speaks = '_nf.id = ' . self::fileIdSubquery('_nfv');

        return new SqlFragment(
            'SELECT _nfv.id AS id FROM nfo_files _nf CROSS JOIN media_files _nfv'
            . ' ON _nfv.file_path > substr(_nf.file_path, 1, length(_nf.file_path) - 3)'
            . " AND _nfv.file_path < substr(_nf.file_path, 1, length(_nf.file_path) - 4) || '/'"
            . ' AND length(_nfv.file_path) = length(_nf.file_path) - 3 + length(_nfv.file_extension)'
            . ' WHERE ' . $live . ' AND ' . $video . " AND (_nf.role_kind = 'episode' OR " . $speaks . ')'
            . ' UNION SELECT _nfv.id AS id FROM nfo_files _nf'
            . " CROSS JOIN media_items _nfm ON _nfm.media_title_id = _nf.media_title_id AND _nfm.kind = '" . MediaItemKind::MEDIA . "'"
            . ' CROSS JOIN media_files _nfv ON _nfv.media_item_id = _nfm.id'
            . " WHERE _nf.role_kind = 'movie' AND substr(_nf.file_path, -10) = '/movie.nfo' AND " . $live . ' AND ' . $video . ' AND ' . $speaks
            . ' UNION SELECT _nfv.id AS id FROM nfo_files _nf'
            . ' CROSS JOIN media_items _nfm ON _nfm.media_title_id = _nf.media_title_id'
            . ' CROSS JOIN media_files _nfv ON _nfv.media_item_id = _nfm.id'
            . " WHERE _nf.role_kind = 'album' AND " . $live . ' AND _nfv.deleted_at IS NULL AND ' . self::isTrack('_nfv'),
            $condition->bindings,
        );
    }

    private static function isVideo(string $fileAlias): string
    {
        return self::isOneOf($fileAlias, FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO));
    }

    private static function isTrack(string $fileAlias): string
    {
        return self::isOneOf($fileAlias, FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO));
    }

    /** @param list<string> $extensions */
    private static function isOneOf(string $fileAlias, array $extensions): string
    {
        return $fileAlias . ".file_extension IN ('" . implode("', '", $extensions) . "')";
    }
}
