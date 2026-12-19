<?php

declare(strict_types=1);

namespace App\Library\Extensions;

use App\Core\Files\FileTypeService;
use App\Core\Files\ProgramFiles;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * The files and folders the desktop opener hands to the system to open.
 *
 * A file opens when its type is video, audio, subtitle, image or text in {@see FileTypeService},
 * and every other file is refused, one with no extension included. A folder opens unless its
 * name makes it a program ({@see ProgramFiles::isProgramFolder()}). `desktop/src/program_files.rs`
 * mirrors both lists, and `OpenableFilesTest` fails when they differ. See docs/SECURITY.md "The
 * desktop opener and task launches".
 */
final class OpenableFiles
{
    /** The {@see FileTypeService} categories whose files open. */
    public const array CATEGORIES = [
        FileTypeService::CATEGORY_VIDEO,
        FileTypeService::CATEGORY_AUDIO,
        FileTypeService::CATEGORY_SUBTITLE,
        FileTypeService::CATEGORY_IMAGE,
        FileTypeService::CATEGORY_TEXT,
    ];

    /**
     * The extensions of {@see CATEGORIES} in order, then any subtitle extension
     * {@see SubtitleFormat} names that the map lacks.
     *
     * @return list<string>
     */
    public static function extensions(): array
    {
        $extensions = [];
        foreach (self::CATEGORIES as $category) {
            array_push($extensions, ...FileTypeService::extensionsIn($category));
        }

        return array_values(array_unique([...$extensions, ...SubtitleFormat::EXTENSIONS]));
    }

    /**
     * Whether a file named `$name` opens. The name as given and every reading Windows may
     * open have to end in a listed extension, so `Film.mkv:x.cmd`, `Film.mkv.` and `README`
     * do not.
     */
    public static function isOpenableFile(string $name): bool
    {
        $openable = self::extensions();
        foreach (ProgramFiles::extensions($name) as $extension) {
            if (!in_array($extension, $openable, true)) {
                return false;
            }
        }

        return true;
    }

    /** Whether a folder named `$name` opens, which every folder but a program does. */
    public static function isOpenableFolder(string $name): bool
    {
        return !ProgramFiles::isProgramFolder($name);
    }
}
