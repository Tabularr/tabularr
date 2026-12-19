<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The one way this app writes a value into PowerShell code as a literal string, such as a path
 * in a spawn script or in a command a page shows a person.
 *
 * A single-quoted string is used, because PowerShell expands nothing inside it, neither `$`, nor
 * a backtick, nor `$(…)`, so a media file name or a folder name reaches the command as it is. The
 * one escape such a string needs is a doubled quote mark, and PowerShell takes the typographic
 * single quotes ‘ ’ ‚ ‛ as quote marks as well as `'`, so each of them is doubled too. With only
 * `'` doubled, a folder such as "Pat’s films" ended the string early, and the command failed.
 */
final class PowerShellLiteral
{
    /** The value in single quotes, with every kind of single quote mark in it doubled. */
    public static function quote(string $value): string
    {
        return "'" . self::escape($value) . "'";
    }

    /** The value with every kind of single quote mark doubled, for a caller that writes the quotes itself. */
    public static function escape(string $value): string
    {
        return (string) preg_replace("/['\u{2018}\u{2019}\u{201A}\u{201B}]/u", '$0$0', $value);
    }
}
