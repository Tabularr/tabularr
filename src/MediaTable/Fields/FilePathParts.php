<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Database\SqliteConnection;

/**
 * The SQL that names a part of a stored file path: the folder that holds the file, that
 * folder's name, and the first folder of the path. The Folder Path, Folder Name, and Root
 * Directory fields read these, so a cell, a filter, a sort, and a style compare the same text.
 *
 * The folder is the path without the file name and the slash before it, which the folder view
 * groups by as well, and its name is the folder's part after its last slash, which
 * {@see SqliteConnection::PATH_LAST_PART} answers. A stored path always uses `/`, which
 * PathNormalizer makes sure of.
 *
 * The folder reads the file name beside the path, because finding it by trimming the whole path
 * took twenty times as long on a large library, for a filter on Folder Path.
 */
final class FilePathParts
{
    /** The folder that holds the file, without a trailing slash, such as `/Movies/Alien`. */
    public static function folderSql(string $pathSql, string $filenameSql): string
    {
        return "substr({$pathSql}, 1, length({$pathSql}) - length({$filenameSql}) - 1)";
    }

    /** The name of the folder that holds the file, such as `Alien`. */
    public static function folderNameSql(string $pathSql, string $filenameSql): string
    {
        return SqliteConnection::PATH_LAST_PART . '(' . self::folderSql($pathSql, $filenameSql) . ')';
    }

    /**
     * The first folder of the path with what comes before it, such as `/Movies`, `C:/Movies`, or
     * `//nas/share/Movies`, or NULL for a file that sits in the top folder of the path, the drive,
     * or the share. {@see SqliteConnection::PATH_ROOT} answers it.
     */
    public static function rootSql(string $pathSql): string
    {
        return SqliteConnection::PATH_ROOT . '(' . $pathSql . ')';
    }

    /**
     * The file name column beside a path column, such as `mf."filename"` for `mf."file_path"`,
     * or null when `$pathSql` is not a column reference that ends with the path column.
     */
    public static function filenameBeside(string $pathSql): ?string
    {
        $filename = preg_replace('/(["`]?)file_path\1$/', '${1}filename${1}', $pathSql, 1, $count);

        return $count === 1 && is_string($filename) ? $filename : null;
    }
}
