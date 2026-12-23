<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;

/**
 * A failure that {@see FileTransfer} or {@see \App\Core\Utils\DirectoryMaker} wrote, in the plain
 * words its Events row shows.
 *
 * The transfer engine writes each failure for the log: it names its own step, such as
 * "archive-original" or "the staging folder", and ends with the system call's own message, such as
 * "rename(): Operation not permitted". The log keeps those words, because a developer needs them,
 * but a person reads the Events row, which says what the file system did in its place, such as
 * "The drive that holds the folder /srv/trash2/Movies is read-only." The sentence names the
 * folder or file the failure is about, and the reason the system gave as a kind from
 * {@see FileSystemErrorKind}; a reason it does not know keeps the system's message, without the
 * name of the call, after a plain sentence that says what could not be done.
 *
 * A folder check that found a folder Tabularr cannot write passes on the system's reason the same
 * way, so its sentence reads the same way, as "The trash folder /srv/trash2 is read-only." or
 * "Tabularr cannot write to its folder /srv/trash2, because the folder is read-only.". Only
 * a failure in one of the engine's forms or the folder checks' form is read. Any other text is
 * left as it is, because it was written for a person already.
 */
final class FileSystemFailureWords
{
    /**
     * The step name the engine writes before its message, as "archive-original: " or
     * "upgrade trash: ", which a path never starts with, because a Windows drive is one letter
     * and a colon not followed by a space.
     */
    private const string LABEL = '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,40}: (?=\S)/u';

    /** The start of an absolute path: a slash, a Windows drive, or a Windows share. */
    private const string ABSOLUTE = '(?:\/|[A-Za-z]:[\\\\\/]|\\\\\\\\)';

    /**
     * A system call's message in parentheses at the end, as "(rename(/a,/b): Permission denied)"
     * or "(Permission denied)", whose own parentheses are only the call's and a Windows code's.
     */
    private const string WHY = '\((?<why>[a-z_]+\(.*\): .*?|[^()]*)\)';

    /** Sentences the engine adds after a failure that a person reads as they are. */
    private const string TAIL = '/(?<tail>(?: The original (?:is untouched|was restored|could NOT be restored and is in the trash at .+)\.)*)$/su';

    private function __construct() {}

    /**
     * The plain sentence for one failure in the engine's words, or null when `$text` is in none
     * of its forms, so the caller keeps it.
     */
    public static function plain(string $text): ?string
    {
        $text = trim($text);
        $folder = self::folderCheck($text);
        if ($folder !== null) {
            return $folder;
        }
        if (preg_match(self::TAIL, $text, $tailMatch) !== 1) {
            return null;
        }
        $tail = $tailMatch['tail'];
        $body = substr($text, 0, strlen($text) - strlen($tail));
        $body = (string) preg_replace(self::LABEL, '', $body);
        $sentence = self::sentence($body);

        return $sentence === null ? null : $sentence . $tail;
    }

    /**
     * The text with a failure in the engine's words said plainly where the failure starts the
     * text, or starts after a sentence or after a path and a colon, as an installer and a trash
     * move write it after their own words. The sentences before it stay, and a path that only
     * led into it goes, because the plain sentence names the path itself. Text with no such
     * failure is returned as it is.
     */
    public static function inText(string $text): string
    {
        $text = trim($text);
        $plain = self::plain($text);
        if ($plain !== null) {
            return $plain;
        }
        if (preg_match_all('/(?<=[.!?:] )/u', $text, $starts, PREG_OFFSET_CAPTURE) === false) {
            return $text;
        }
        foreach ($starts[0] as [, $offset]) {
            $plain = self::plain(substr($text, $offset));
            if ($plain === null) {
                continue;
            }
            $before = rtrim(substr($text, 0, $offset));
            if (str_ends_with($before, ':') && preg_match('/^' . self::ABSOLUTE . '/', $before) === 1) {
                return $plain;
            }

            return $before . ' ' . $plain;
        }

        return $text;
    }

    /** The sentence for the engine's message without its step name, or null. */
    private static function sentence(string $body): ?string
    {
        $abs = self::ABSOLUTE;
        $why = self::WHY;
        $forms = [
            // A failure that names the move of one file to another place.
            '/^rename failed(?: on one filesystem)?: (?<a>.+?) to (?<b>' . $abs . '.*?) ' . $why . '\.$/su' => 'move',
            '/^could not rename (?<a>.+?) to (?<b>' . $abs . '.*?) ' . $why . '\.?$/su'                      => 'move',
            '/^the verified copy of (?<a>.+?) could not be moved into place at (?<b>' . $abs . '.*?) ' . $why . '; .*$/su' => 'move',
            '/^failed to copy (?<a>.+?) to (?<b>' . $abs . '.+?) after .+?: (?<why>.+?)\.(?: .*)?$/su'         => 'copy',
            // A failure that names a folder the engine could not make.
            '/^could not create the staging folder (?<d>.+?)\. (?<why>.+)$/su'                               => 'write',
            '/^Could not create the [\w ]+? (?<d>' . $abs . '.+?), because (?<why>.+?)\.?$/su'               => 'create',
            // A failure that names a file the engine could not remove.
            '/^could not delete (?<a>.+?) ' . $why . '\.$/su'                                                => 'delete',
            '/^could not remove (?<a>.+?), whose copy is at (?<b>' . $abs . '.+?) ' . $why . '\.$/su'          => 'remove',
            '/^copied (?<a>.+?) to (?<b>' . $abs . '.+?) but could not remove the source ' . $why . '\.$/su'   => 'remove',
            '/^(?<b>.+?) was replaced by a verified copy of (?<a>' . $abs . '.+?), but the source could not be removed ' . $why . '\. .*$/su' => 'remove',
        ];
        foreach ($forms as $pattern => $action) {
            if (preg_match($pattern, $body, $match) === 1) {
                return self::withReason($action, $match);
            }
        }
        $retry = '/^copy attempt (?<n>\d+) of (?<m>\d+) failed for (?<a>.+?) to (?<b>' . $abs . '.+?) ' . $why . '; retrying\.$/su';
        if (preg_match($retry, $body, $match) === 1) {
            return 'Tabularr tries again to copy the file ' . $match['a'] . ', because try ' . $match['n'] . ' of ' . $match['m'] . ' failed. '
                . self::withReason('copy', $match);
        }
        $staging = '/^The staging name (?<a>.+?) stayed after the copy took the name (?<b>' . $abs . '.+?) ' . $why . '\. It is a second name of that file, and Clean Up Tabularr Data removes it\.$/su';
        if (preg_match($staging, $body, $match) === 1) {
            return 'The file ' . $match['b'] . ' also has the name ' . $match['a'] . NameMark::fromStars(', which *Clean Up Tabularr Data* removes.');
        }

        return self::ownWords($body);
    }

    /**
     * The text of a folder check that found a folder Tabularr cannot write, as {@see
     * \App\Library\Cleanup\TrashLocations} and the backup, working, and transcode folder checks
     * write it, "The trash folder cannot be written: /srv/trash2: Failed to open stream: Read-only
     * file system." and what follows, with the reason said in plain words, or null for text in
     * another form. A reason that is no kind {@see FileSystemErrorKind} knows, such as one the
     * check wrote in its own words, keeps the check's sentence without PHP's "Failed to open
     * stream: ".
     */
    private static function folderCheck(string $text): ?string
    {
        $abs = self::ABSOLUTE;
        $reason = ': (?<stream>Failed to open stream: )?(?<why>[^.:]+)\.(?<rest>(?: .*)?)$/su';
        if (preg_match('/^Tabularr cannot write to its folder (?<d>' . $abs . '.+?)' . $reason, $text, $match) === 1) {
            return self::appFolderCheck($text, $match);
        }
        $form = '/^The (?<what>[a-z]+) folder (?:in (?<root>' . $abs . '.+?) cannot be written|cannot be written: (?<d>' . $abs . '.+?))' . $reason;
        if (preg_match($form, $text, $match) !== 1) {
            return null;
        }
        $root = $match['root'];
        $named = $match['what'] . ' folder ' . ($root !== '' ? 'in ' . $root : $match['d']);
        $kind = FileSystemErrorKind::of($match['why']);
        $sentence = match ($kind) {
            null                            => null,
            FileSystemErrorKind::ReadOnly   => 'The ' . $named . ' is read-only.',
            FileSystemErrorKind::NotAllowed => 'Tabularr is not allowed to write in the ' . $named . '.',
            FileSystemErrorKind::Missing    => 'The ' . $named . ' is no longer there.',
            FileSystemErrorKind::InUse      => 'Another program is using the ' . $named . '.',
            default                         => $kind->about('the ' . $named, $root !== '' ? $root : $match['d']),
        };
        if ($sentence === null) {
            return $match['stream'] === '' ? null : str_replace(': ' . $match['stream'], ': ', $text);
        }

        return $sentence . $match['rest'];
    }

    /**
     * The startup check's line for an app folder Tabularr cannot write, "Tabularr cannot write to
     * its folder /srv/trash2: Failed to open stream: Read-only file system.", with the reason said
     * in plain words after "because", or without PHP's "Failed to open stream: " for a reason of
     * no known kind.
     *
     * @param array<array-key, string> $match
     */
    private static function appFolderCheck(string $text, array $match): ?string
    {
        $because = match (FileSystemErrorKind::of($match['why'])) {
            FileSystemErrorKind::ReadOnly       => 'the folder is read-only',
            FileSystemErrorKind::NotAllowed     => 'it is not allowed to',
            FileSystemErrorKind::Missing        => 'the folder is no longer there',
            FileSystemErrorKind::Full           => 'its drive is full',
            FileSystemErrorKind::QuotaFull      => 'the disk quota of its drive is used up',
            FileSystemErrorKind::InUse          => 'another program is using the folder',
            FileSystemErrorKind::ReadWriteError => 'its drive reported an error while it read or wrote',
            FileSystemErrorKind::ShareGone      => 'the share that holds the folder stopped answering',
            default                             => null,
        };
        if ($because === null) {
            return $match['stream'] === '' ? null : str_replace(': ' . $match['stream'], ': ', $text);
        }

        return 'Tabularr cannot write to its folder ' . $match['d'] . ', because ' . $because . '.' . $match['rest'];
    }

    /**
     * The sentence for a failure the system gave a reason for.
     *
     * @param array<array-key, string> $match
     */
    private static function withReason(string $action, array $match): string
    {
        $a = $match['a'] ?? '';
        $b = $match['b'] ?? '';
        $folder = match ($action) {
            'write'  => self::parent($match['d'] ?? ''),
            'create' => $match['d'] ?? '',
            default  => self::parent($b),
        };
        $said = self::said($match['why'] ?? '');
        $kind = FileSystemErrorKind::of($said);
        $sentence = match ($action) {
            'move', 'copy' => self::forMove($kind, $a, $b, $folder, $said),
            'write', 'create' => self::forFolder($kind, $folder, $action === 'create', $said),
            default => self::forFile($kind, $a, $said),
        };

        return $action === 'remove'
            ? 'The file ' . $a . ' was copied to ' . $b . ', but it could not be removed from its folder. ' . $sentence
            : $sentence;
    }

    /** The sentence for a file that could not go to `$b` in the folder `$folder`. */
    private static function forMove(?FileSystemErrorKind $kind, string $a, string $b, string $folder, string $said): string
    {
        return match ($kind) {
            FileSystemErrorKind::NotAllowed   => 'Tabularr is not allowed to move the file ' . $a . ' to the folder ' . $folder . '.',
            FileSystemErrorKind::Missing      => 'The file ' . $a . ' or the folder ' . $folder . ' is no longer there.',
            FileSystemErrorKind::InUse        => 'Another program is using the file ' . $a . '.',
            FileSystemErrorKind::NameTooLong  => 'A name in the path ' . $b . ' is too long for its drive.',
            FileSystemErrorKind::Exists       => 'A file or folder already exists at ' . $b . '.',
            FileSystemErrorKind::NotEmpty     => 'The folder ' . $b . ' is not empty.',
            FileSystemErrorKind::IsAFolder    => $b . ' is a folder.',
            FileSystemErrorKind::OtherDrive   => 'The file ' . $a . ' and the folder ' . $folder . ' are on different drives.',
            null                              => 'Tabularr could not move the file ' . $a . ' to the folder ' . $folder . '. The system said: ' . self::ended($said),
            default                           => $kind->about('the folder ' . $folder, $b),
        };
    }

    /** The sentence for a folder that could not be made, or a folder that could not take one. */
    private static function forFolder(?FileSystemErrorKind $kind, string $folder, bool $made, string $said): string
    {
        return match ($kind) {
            FileSystemErrorKind::NotAllowed => $made
                ? 'Tabularr is not allowed to create the folder ' . $folder . '.'
                : 'Tabularr is not allowed to write in the folder ' . $folder . '.',
            FileSystemErrorKind::Missing    => $made
                ? 'The folder that would hold the folder ' . $folder . ' is no longer there.'
                : 'The folder ' . $folder . ' is no longer there.',
            FileSystemErrorKind::InUse      => 'Another program is using the folder ' . $folder . '.',
            FileSystemErrorKind::Exists     => 'A file already has the name of the folder ' . $folder . '.',
            null                            => ($made ? 'Tabularr could not create the folder ' : 'Tabularr could not write in the folder ')
                . $folder . '. The system said: ' . self::ended($said),
            default                         => $kind->about('the folder ' . $folder, $folder),
        };
    }

    /** The sentence for a file that could not be deleted. */
    private static function forFile(?FileSystemErrorKind $kind, string $a, string $said): string
    {
        return match ($kind) {
            FileSystemErrorKind::NotAllowed => 'Tabularr is not allowed to delete the file ' . $a . '.',
            FileSystemErrorKind::Missing    => 'The file ' . $a . ' is no longer there.',
            FileSystemErrorKind::InUse      => 'Another program is using the file ' . $a . '.',
            FileSystemErrorKind::IsAFolder  => $a . ' is a folder.',
            null                            => 'Tabularr could not delete the file ' . $a . '. The system said: ' . self::ended($said),
            default                         => $kind->about('the file ' . $a, $a),
        };
    }

    /**
     * The sentence for a failure the engine found itself, with no reason from the system, or
     * null when the text is in none of its forms.
     */
    private static function ownWords(string $body): ?string
    {
        $abs = self::ABSOLUTE;
        $forms = [
            '/^destination folder does not exist: (?<p>.+)$/su'                          => 'The folder {p} is no longer there.',
            '/^destination already exists: (?<p>.+?)\.?$/su'                             => 'A file already exists at {p}.',
            '/^source does not exist or is not a regular file: (?<p>.+)$/su'             => 'The file {p} is no longer there.',
            '/^source is not a symbolic link: (?<p>.+)$/su'                              => '{p} is no longer a link.',
            '/^source is not a folder: (?<p>.+)$/su'                                     => '{p} is no longer a folder.',
            '/^source and destination are the same path: (?<p>.+)$/su'                   => 'The file {p} is already at the place it would go to.',
            '/^the file is not empty: (?<p>.+)$/su'                                      => 'The file {p} is not empty.',
            '/^the copy at (?<p>.+?) is not complete\.$/su'                              => 'The copy at {p} did not arrive whole.',
            '/^(?<p>' . $abs . '.+?) changed after it was copied to (?<q>.+?): .+\.$/su'   => 'The file {p} changed while it was copied, so it stays.',
            '/^the copy at (?<p>.+?) could not be synced to disk \(.*\), so (?<q>.+?) stays\.$/su' => 'The drive that holds {p} did not confirm that it wrote the copy, so the file {q} stays.',
            '/^(?<p>' . $abs . '.+?) does not hold the bytes of (?<q>.+?), so both stay\.$/su' => 'The copy at {p} does not match the file {q}, so both stay.',
            '/^(?<p>' . $abs . '.+?) changed while it was compared, so both stay\.$/su'     => 'The file {p} changed while it was compared with its copy, so both stay.',
            '/^(?<p>' . $abs . '.+?) and (?<q>' . $abs . '.+?) are (?:not on one filesystem|on different filesystems), and a (?:link|folder) (?:moves|is) only (?:by a rename|renamed)\.$/su' => '{p} and the folder {q} are on different drives, and it can only be renamed on one drive.',
            '/^rename reported success but the filesystem disagrees: (?<p>.+?) to (?<q>' . $abs . '.+?)\.$/su' => 'The drive said that {p} was moved to {q}, but it was not.',
            '/^the folder of (?<p>.+?) does not answer, so it stays\.$/su'               => 'The folder of {p} does not answer, so the file stays.',
            '/^copied (?<p>.+?) to (?<q>' . $abs . '.+?), but the source could not be removed and its folder does not answer\..*$/su' => 'The file {p} was copied to {q}, but its folder stopped answering before it could be removed.',
            '/^the share reported a case-only rename of (?<p>.+?) as done without performing .*$/su' => 'The share that holds {p} said it changed the case of the file name, but it did not.',
            '/^the share will not rename (?<p>.+?) to (?<q>.+?), which differs only in case.*$/su' => 'The share that holds {p} does not rename a file when only the case of its name changes.',
            '/^(?<p>.+?) to (?<q>' . $abs . '.+?) changed inode \(\d+ to \d+\), so rename\(\) was a silent copy\..*$/su' => 'The drive copied {p} to {q} when it was asked to move it, so both stay.',
            '/^this PHP build has no \S+ digest, so a copy cannot be verified; refusing to move (?<p>.+)\.$/su' => 'This installation of Tabularr cannot check a copy, so the file {p} stays.',
            '/^the name (?<p>.+?) is .+?, past the \d+ a file name can hold, so nothing was written to (?<q>.+)\.$/su' => 'The file name {p} is too long for the drive that holds {q}.',
            '/^(?:rename|stream-copy|write) (?<p>.+?) to (?<q>' . $abs . '.+?) \(\d+ bytes, attempt (?<n>\d+), verified [^,]+, \d+ ms, same device: \w+\)\.(?<r>.*)$/su' => 'The file {p} was copied to {q} on try {n}, because the tries before it failed.{r}',
            '/^Failed to install the new version AND could not restore the original from trash: original=(?<p>.+?) trash=(?<q>.+?) temp=.+? newVersion=.+\.$/su' => 'The new version of {p} could not be put in place, and the original could not be brought back from the trash, where it is at {q}.',
        ];
        foreach ($forms as $pattern => $template) {
            if (preg_match($pattern, $body, $match) === 1) {
                return strtr($template, ['{p}' => $match['p'], '{q}' => $match['q'] ?? '', '{n}' => $match['n'] ?? '', '{r}' => $match['r'] ?? '']);
            }
        }

        return null;
    }

    /** The folder that holds a whole path, in the path's own separators, where a backslash in a name of Linux or macOS separates nothing. */
    private static function parent(string $path): string
    {
        $path = rtrim($path, '/\\');
        $cut = (int) strrpos(PathNormalizer::toUnix($path, HostPlatform::Linux), '/');

        return $cut > 0 ? substr($path, 0, $cut) : $path;
    }

    /**
     * What the system said, without the call that raised it and the Windows code after it, as
     * "Operation not permitted" for "rename(/a,/b): Operation not permitted", and without the
     * words {@see \App\Core\Utils\DirectoryMaker} puts before it.
     */
    private static function said(string $why): string
    {
        $why = trim((string) preg_replace('/^.*?\bthe system refused (?:it|.+?): /s', '', trim($why)));
        $why = PhpErrorMessage::of($why, $why);

        return trim((string) preg_replace('/\s*\(code: \d+\)\s*$/', '', $why), " \t\n.");
    }

    private static function ended(string $sentence): string
    {
        $sentence = trim($sentence);

        return $sentence === '' ? 'nothing.' : ucfirst($sentence) . (preg_match('/[.!?]$/', $sentence) === 1 ? '' : '.');
    }
}
