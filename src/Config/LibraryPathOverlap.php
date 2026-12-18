<?php

declare(strict_types=1);

namespace App\Config;

use App\Core\Models\PathMessage;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\UnicodeLower;

/**
 * The sentence that refuses a library path because it overlaps another library path, which the
 * Add Library Path dialog, the save of the libraries, and the import of the libraries all show.
 *
 * It says which path holds which: a path inside another, a path that holds another, or the same
 * folder twice. The paths are kept apart from the words in a {@see PathMessage}, so the web
 * layer spells each one as the Libraries page shows it. Paths compare without regard to case, as
 * {@see PathNormalizer::pathsOverlap()} does, so two spellings that differ only by case are named
 * as such.
 */
final class LibraryPathOverlap
{
    private function __construct() {}

    /**
     * The refusal for `$path`, which overlaps `$other`, a path that is already a library path.
     *
     * Without library names the sentence speaks of "this path", the one the person is adding or
     * editing. With them it names both paths and the library each belongs to, as a save of every
     * library at once must, because there no path is the one being edited.
     */
    public static function refusal(string $path, string $other, ?string $library = null, ?string $otherLibrary = null): PathMessage
    {
        $subject = $library === null ? 'This path' : 'The path "{path}" of the library "{library}"';
        $held = $otherLibrary === null ? 'a library path' : 'a path of the library "{otherLibrary}"';
        $words = array_filter(['{library}' => $library, '{otherLibrary}' => $otherLibrary], static fn(?string $word): bool => $word !== null);

        $template = match (self::relation($path, $other)) {
            'same'      => $subject . ' is already ' . $held . ', and one folder can be a library path only once.',
            'case'      => $subject . ' differs only by case from "{other}", which is already ' . $held . ', and Tabularr reads two paths that differ only by case as one folder.',
            'inside'    => $subject . ' is inside "{other}", which is already ' . $held . ', and one library path cannot hold another.',
            default     => $subject . ' holds "{other}", which is already ' . $held . ', and one library path cannot hold another.',
        };

        return PathMessage::of($template, ['{path}' => $path, '{other}' => $other], $words);
    }

    /**
     * The refusal for `$path`, the path being added or edited, which overlaps `$workFolderPath`, the
     * path of the work folder `$workFolder`, a folder a task was pointed at. It names the work folder,
     * because the person removes it before the path can be saved.
     */
    public static function workFolderRefusal(string $path, string $workFolderPath, string $workFolder): PathMessage
    {
        $template = match (self::relation($path, $workFolderPath)) {
            'same'   => 'This path is the work folder "{workFolder}" at "{other}". Remove the work folder first.',
            'case'   => 'This path differs only by case from the work folder "{workFolder}" at "{other}", and Tabularr reads two paths that differ only by case as one folder. Remove the work folder first.',
            'inside' => 'This path is inside the work folder "{workFolder}" at "{other}". Remove the work folder first.',
            default  => 'This path holds the work folder "{workFolder}" at "{other}". Remove the work folder first.',
        };

        return PathMessage::of($template, ['{other}' => $workFolderPath], ['{workFolder}' => $workFolder]);
    }

    /** @return 'same'|'case'|'inside'|'holds' */
    private static function relation(string $path, string $other): string
    {
        $path = PathNormalizer::normalize($path);
        $other = PathNormalizer::normalize($other);
        $foldedPath = UnicodeLower::lower($path);
        $foldedOther = UnicodeLower::lower($other);

        return match (true) {
            $path === $other                                => 'same',
            $foldedPath === $foldedOther                    => 'case',
            str_starts_with($foldedPath, $foldedOther . '/') => 'inside',
            default                                         => 'holds',
        };
    }
}
