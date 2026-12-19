<?php

declare(strict_types=1);

namespace App\Library\Extensions;

use App\Core\Files\FileTypeService;

/**
 * The name of a file's type that the File Type column shows, which reads as the Type column of
 * Windows Explorer does: the extension in capitals and the kind of file, such as "MKV Video",
 * "SRT Subtitle", or "NFO File".
 *
 * The kind comes from {@see FileTypeService}'s categories, so the column and the code that sorts
 * files into video, audio, subtitles, and images never disagree. An extension of any other
 * category, or one Tabularr does not know, is a "File", and a file without an extension is a
 * "File" alone. Nothing is stored: {@see sql()} works the name out from `file_extension` when a
 * row is read, so a filter and a sort compare the same text the cell shows.
 */
final class FileTypeName
{
    /** The name of a file that has no extension. */
    public const string NO_EXTENSION = 'File';

    /** The word after the extension, by category, and "File" for every category not named here. */
    private const array WORDS = [
        FileTypeService::CATEGORY_VIDEO    => 'Video',
        FileTypeService::CATEGORY_AUDIO    => 'Audio',
        FileTypeService::CATEGORY_SUBTITLE => 'Subtitle',
        FileTypeService::CATEGORY_IMAGE    => 'Image',
    ];

    /** The word after an extension of no category {@see WORDS} names. */
    private const string OTHER_WORD = 'File';

    /** The name of the type of a file with this extension, which may carry its dot. */
    public static function of(string $extension): string
    {
        $extension = ltrim(trim($extension), '.');
        if ($extension === '') {
            return self::NO_EXTENSION;
        }

        return strtoupper($extension) . ' ' . (self::WORDS[FileTypeService::getCategory($extension)] ?? self::OTHER_WORD);
    }

    /**
     * The name of every type Tabularr can show: the type of each extension it knows, then the
     * type of each other extension given, which is such as "BAK File", and "File" last, for a
     * file without an extension. Each name is listed once, with the extensions it is the type
     * of, so a list of names can be searched by an extension.
     *
     * @param list<string> $otherExtensions extensions to name besides the known ones, such as
     *                                      those the library holds
     * @return array<string, list<string>> each name with its extensions
     */
    public static function names(array $otherExtensions = []): array
    {
        $names = [];
        foreach ([...FileTypeService::knownExtensions(), ...$otherExtensions] as $extension) {
            $extension = strtolower(ltrim(trim($extension), '.'));
            if ($extension !== '') {
                $names[self::of($extension)][$extension] = $extension;
            }
        }
        $names[self::NO_EXTENSION] ??= [];

        return array_map(array_values(...), $names);
    }

    /**
     * The extension, in lowercase, of the files whose type is `$name`, or null when no file can
     * have that type. "File" is the type of a file without an extension, so its extension is the
     * empty text. A filter compares a file's extension with this, without case, through the
     * extension's index, because the name holds the extension in capitals before its last
     * space, and only the ASCII letters change case in {@see of()}, as in `strtolower()`.
     */
    public static function extensionOf(string $name): ?string
    {
        if ($name === self::NO_EXTENSION) {
            return '';
        }
        $space = strrpos($name, ' ');
        if ($space === false) {
            return null;
        }
        $extension = strtolower(substr($name, 0, $space));

        return $extension !== '' && self::of($extension) === $name ? $extension : null;
    }

    /**
     * The same name as an SQL expression over `$extensionSql`, an expression that yields the
     * extension. The extension lists come from {@see FileTypeService} and hold only lowercase
     * letters and digits, so they go into the statement as literals. SQLite's `upper()` and
     * PHP's `strtoupper()` both change only the ASCII letters, so the two agree on any text.
     */
    public static function sql(string $extensionSql): string
    {
        $extension = "ltrim(trim(COALESCE({$extensionSql}, '')), '.')";
        $branches = '';
        foreach (self::WORDS as $category => $word) {
            $listed = "'" . implode("', '", FileTypeService::extensionsIn($category)) . "'";
            $branches .= " WHEN lower({$extension}) IN ({$listed}) THEN upper({$extension}) || ' {$word}'";
        }

        return "(CASE WHEN {$extension} = '' THEN '" . self::NO_EXTENSION . "'{$branches} ELSE upper({$extension}) || ' " . self::OTHER_WORD . "' END)";
    }
}
