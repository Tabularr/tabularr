<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The types {@see DesktopOpener} opens on Linux, by the desktop's own type lookup.
 *
 * Video, audio and image open, except an image type that runs code where it opens. Plain
 * text, the text subtitle types, LRC lyrics, the media containers filed under `application/` and
 * a folder open too. A file the desktop types as unknown bytes goes to the Open With picker.
 * Every other type is refused, a web page, a markup subtitle and a program included, and so is a
 * file no lookup types at all.
 * `desktop/src/program_files.rs` mirrors the four lists, and `DesktopFileTypesTest` fails
 * when they differ. See docs/SECURITY.md "The desktop opener and task launches".
 */
final class DesktopFileTypes
{
    /** The type families whose members open. */
    public const array FAMILIES = ['video/', 'audio/', 'image/'];

    /** The image types refused anyway, because SVG runs script and EPS is a PostScript program. */
    public const array SCRIPTABLE = [
        'image/svg+xml',
        'image/svg+xml-compressed',
        'image/x-eps',
        'image/x-bzeps',
        'image/x-gzeps',
    ];

    /** The types outside the families that open. */
    public const array TYPES = [
        'inode/directory',
        'text/plain',
        'text/x-nfo',
        'text/x-log',
        'application/x-subrip',
        'text/x-ssa',
        'text/vtt',
        'text/x-microdvd',
        'text/x-mpsub',
        'text/x-subviewer',
        'text/x-mpl2',
        'text/x-lrc',
        'application/ogg',
        'application/x-ogg',
        'application/vnd.ms-asf',
        'application/vnd.rn-realmedia',
        'application/vnd.rn-realmedia-vbr',
        'application/x-matroska',
    ];

    /** The types a desktop gives a file it does not recognize, as it gives a PGS `.sup`. */
    public const array UNRECOGNIZED = ['application/octet-stream'];

    /**
     * Whether the desktop says it does not recognize a file it types as `$type`, so the person
     * picks the program. No type at all is not that answer, because no lookup could be asked.
     */
    public static function unrecognized(?string $type): bool
    {
        return $type !== null && in_array(strtolower($type), self::UNRECOGNIZED, true);
    }

    /** Whether a file the desktop types as `$type` opens. No type at all is refused. */
    public static function opens(?string $type): bool
    {
        if ($type === null) {
            return false;
        }
        $type = strtolower($type);
        if (in_array($type, self::TYPES, true)) {
            return true;
        }
        if (in_array($type, self::SCRIPTABLE, true)) {
            return false;
        }

        foreach (self::FAMILIES as $family) {
            if (str_starts_with($type, $family) && strlen($type) > strlen($family)) {
                return true;
            }
        }

        return false;
    }
}
