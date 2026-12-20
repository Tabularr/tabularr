<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\PathNormalizer;

/**
 * The limit of one file name, and a working file's name kept within it.
 *
 * A name holds at most {@see MAX_LENGTH} in the {@see NameLengthUnit} its folder counts: UTF-16
 * units on a local Windows drive, as NTFS counts, and UTF-8 bytes on a network share and on every
 * other host, as ext4, XFS, Btrfs, and APFS count. A letter of a three-byte alphabet is one unit
 * and three bytes, so a name in Japanese reaches the limit at 255 letters on a local Windows drive
 * and at 85 letters elsewhere. {@see NetworkShareLookup::nameLengthUnit()} gives a folder's unit.
 *
 * A temp name is the source's stem with a prefix or suffix, so a source whose own name is near
 * the limit makes one past it, and whatever writes the file fails to create it. In the lab a
 * 243-character episode name made a 256-character subtitle temp name that mkvextract could not
 * create, and a 254-character one made a 263-character remux output that mkvmerge could not.
 * Such a stem is cut on a character boundary and given eight hex of its hash, so two long stems
 * that share their start still name two files. A temp name is fitted in bytes on every host,
 * because it may be written to a network share whose server holds 255 bytes, a byte count is
 * never smaller than a unit count, and nobody keeps a temp name.
 */
final class FittedFileName
{
    /** The most one name may hold, in the unit its folder counts. */
    public const int MAX_LENGTH = 255;

    private function __construct() {}

    /** The length of `$name` in `$unit`. */
    public static function length(string $name, NameLengthUnit $unit): int
    {
        return $unit->length($name);
    }

    /** Whether a folder that counts `$unit` holds `$name` as one name. */
    public static function fits(string $name, NameLengthUnit $unit): bool
    {
        return $unit->length($name) <= self::MAX_LENGTH;
    }

    /** `$length` with the noun of `$unit`, such as "262 bytes" or "262 characters". */
    public static function measure(int $length, NameLengthUnit $unit): string
    {
        return $unit->measure($length);
    }

    /** `$prefix` + `$stem` + `$suffix`, within {@see MAX_LENGTH} bytes less the `$spare` ones that something adds to the name later. */
    public static function fit(string $prefix, string $stem, string $suffix, int $spare = 0): string
    {
        $name = $prefix . $stem . $suffix;
        if (strlen($name) <= self::MAX_LENGTH - $spare) {
            return $name;
        }

        $hash = '~' . substr(hash('sha256', $stem), 0, 8);
        $room = self::MAX_LENGTH - $spare - strlen($prefix) - strlen($suffix) - strlen($hash);

        return $prefix . self::cut($stem, max(0, $room), NameLengthUnit::Bytes) . $hash . $suffix;
    }

    /**
     * Why `$path` cannot be written under its own name in a folder that counts `$unit`, or ''
     * when the name fits.
     *
     * A file the user keeps, such as a sidecar named after its video, is refused rather than
     * fitted, because a cut name no longer pairs with the file it belongs to.
     */
    public static function refusal(string $what, string $path, NameLengthUnit $unit): string
    {
        $name = PathNormalizer::baseName($path);
        if (self::fits($name, $unit)) {
            return '';
        }

        return sprintf(
            'The %s would be written as %s, whose name is %s, past the %d a file name can hold. '
            . 'Shorten the video\'s name, then run the task again.',
            $what,
            $path,
            $unit->measure($unit->length($name)),
            self::MAX_LENGTH,
        );
    }

    /** The longest start of `$text` of at most `$room` in `$unit` that ends on a whole character. */
    public static function cut(string $text, int $room, NameLengthUnit $unit): string
    {
        if ($unit === NameLengthUnit::Bytes || InvalidUtf8::isIn($text)) {
            return mb_strcut($text, 0, $room, 'UTF-8');
        }
        $kept = '';
        $units = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            $units += strlen($character) === 4 ? 2 : 1;
            if ($units > $room) {
                break;
            }
            $kept .= $character;
        }

        return $kept;
    }
}
