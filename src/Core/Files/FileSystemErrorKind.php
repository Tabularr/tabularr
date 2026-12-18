<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a file system's own error message says went wrong, read from the words Linux, macOS, and
 * Windows give it, so {@see FileSystemFailureWords} can say it in a person's words.
 */
enum FileSystemErrorKind
{
    case ReadOnly;
    case NotAllowed;
    case Full;
    case QuotaFull;
    case Missing;
    case NameTooLong;
    case InUse;
    case ReadWriteError;
    case ShareGone;
    case NotEmpty;
    case Exists;
    case OtherDrive;
    case LinkLoop;
    case NotAFolder;
    case IsAFolder;

    /**
     * The kind of the system's message, or null for a message none of the kinds names. The
     * phrases are the C library's on Linux and macOS and the system's own on Windows, in English,
     * which PHP passes on as they are.
     */
    public static function of(string $said): ?self
    {
        $said = strtolower($said);
        foreach (self::cases() as $kind) {
            foreach ($kind->phrases() as $phrase) {
                if (str_contains($said, $phrase)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function phrases(): array
    {
        return match ($this) {
            self::ReadOnly       => ['read-only file system', 'write protected'],
            self::NotAllowed     => ['permission denied', 'operation not permitted', 'access is denied'],
            self::Full           => ['no space left on device', 'not enough space on the disk', 'disk full'],
            self::QuotaFull      => ['disk quota exceeded'],
            self::Missing        => ['no such file or directory', 'cannot find the path specified', 'cannot find the file specified'],
            self::NameTooLong    => ['file name too long', 'filename or extension is too long'],
            self::InUse          => ['device or resource busy', 'text file busy', 'being used by another process'],
            self::ReadWriteError => ['input/output error', 'i/o device error'],
            self::ShareGone      => ['stale file handle', 'transport endpoint is not connected', 'host is down', 'network path was not found', 'network name is no longer available'],
            self::NotEmpty       => ['directory not empty', 'directory is not empty'],
            self::Exists         => ['file exists', 'when that file already exists'],
            self::OtherDrive     => ['cross-device link', 'to a different disk drive'],
            self::LinkLoop       => ['too many levels of symbolic links'],
            self::NotAFolder     => ['not a directory', 'directory name is invalid'],
            self::IsAFolder      => ['is a directory'],
        };
    }

    /**
     * The sentence for a kind that is about the drive or the path rather than an act, where
     * `$where` names the folder or file, as "the folder /srv/trash", and `$path` is the path
     * itself.
     */
    public function about(string $where, string $path): string
    {
        return match ($this) {
            self::ReadOnly       => 'The drive that holds ' . $where . ' is read-only.',
            self::Full           => 'The drive that holds ' . $where . ' is full.',
            self::QuotaFull      => 'The disk quota of the drive that holds ' . $where . ' is used up.',
            self::ReadWriteError => 'The drive that holds ' . $where . ' reported an error while it read or wrote.',
            self::ShareGone      => 'The share that holds ' . $where . ' stopped answering.',
            self::NotAllowed     => 'Tabularr is not allowed to change ' . $where . '.',
            self::Missing        => ucfirst($where) . ' is no longer there.',
            self::NameTooLong    => 'A name in the path ' . $path . ' is too long for its drive.',
            self::InUse          => 'Another program is using ' . $where . '.',
            self::NotEmpty       => 'The folder ' . $path . ' is not empty.',
            self::Exists         => 'A file or folder already exists at ' . $path . '.',
            self::OtherDrive     => ucfirst($where) . ' is on another drive.',
            self::LinkLoop       => 'The path ' . $path . ' goes through a link that leads back to itself.',
            self::NotAFolder     => 'A part of the path ' . $path . ' is a file, not a folder.',
            self::IsAFolder      => $path . ' is a folder.',
        };
    }
}
