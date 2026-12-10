<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Process\WindowsLongPath;

/**
 * What says a file is still the one that was read: its size, its modified time, and its
 * identity on disk.
 *
 * The one rule for "is this still the file the work was done on". A copy asks it of its source
 * before the source goes, an install asks it of the original before the original goes to the
 * trash, and Staged Files and Join Video Parts ask it before they put anything in place.
 *
 * The identity is the inode, or on Windows the file index. It is compared only when both stamps
 * have one, because a filesystem that numbers no files answers zero and a stamp kept in the
 * database before this existed has none. The device number is left out, because a share that
 * is mounted again in the meantime gets a new one for the same file.
 *
 * A stamp read on a mount whose inode numbers do not last as long as the file has no identity,
 * so only its size and modified time are compared. That is a Linux CIFS or SMB 3 mount without
 * the server's inode numbers, which `/proc/self/mounts` shows by the missing `serverino`
 * option: it was mounted with `noserverino`, or the kernel turned the server's numbers off
 * while it was mounted, after a server answered with numbers the kernel could not use. Such a
 * mount numbers each file itself and gives a file a new number when the file drops out of the
 * cache, so an unchanged file read twice would look like another file with its name. A FUSE
 * mount, such as sshfs, rclone, or a desktop's gvfs, numbers each file itself in the same way
 * unless the file system passes numbers through, and sshfs gave an unchanged file a new number
 * at each drop of the cache, measured on Debian 13 on 2026-12-03, so a stamp read there has no
 * identity either. A FUSE driver of a disk, `fuseblk`, such as NTFS-3G, numbers each file by its
 * place on the disk and keeps it. The table is read each time, because the kernel can turn a
 * CIFS mount's numbers off at any moment.
 *
 * A stamp without an identity reads the file's {@see EdgeHash} instead, the hash of its first and
 * last 64 KB that a library scan keeps, so another file that takes the name with the same size and
 * the same modified time to the second is still told apart. On guest 738 on 2026-12-03 such a file
 * kept its size, its modified time, and its change time on a noserverino CIFS mount and over sshfs.
 * The edges are compared only when both stamps have them, and are read only where the numbers do
 * not last, because elsewhere the identity tells the files apart without reading 128 KB of each.
 */
final readonly class FileStamp
{
    /**
     * @param string|null $edges The file's {@see EdgeHash}, read only where the identity is
     *        missing because the mount's numbers do not last, or null.
     */
    public function __construct(
        public int $size,
        public int $mtime,
        public ?int $identity = null,
        public ?string $edges = null,
    ) {}

    /**
     * The Linux file system types whose mount numbers each file itself unless its options name
     * `serverino`. `smb3` is the same client as `cifs` under the name a mount can be given.
     */
    private const array CLIENT_NUMBERED_TYPES = ['cifs', 'smb3'];

    /**
     * The Linux file system type of a FUSE mount without a subtype, and the prefix of one with a
     * subtype, such as `fuse.sshfs`. Every such mount numbers each file itself. `fuseblk` is
     * neither, and keeps its numbers.
     */
    private const string FUSE_TYPE = 'fuse';

    /**
     * The stamp of the regular file at `$path`, read fresh, or null when there is none to read.
     *
     * @param MountTable $mounts The mount table, which a test points at a fixture.
     */
    public static function of(string $path, MountTable $mounts = new MountTable()): ?self
    {
        return self::read($path, $mounts, true);
    }

    /**
     * The stamp of the regular file at `$path` without its edges, for a caller that compares
     * only the size, the modified time, or whether the file is there, or null when there is
     * none to read.
     *
     * Where the numbers do not last, the edges are 128 KB read from the file, and a Linux CIFS
     * client read about 740 KB ahead for them, 0.31 s a stamp at 20 Mbit/s and 3 s at 2 Mbit/s,
     * measured on Debian 13 on 2026-12-03. A stamp read this way still matches one with edges,
     * because the edges are compared only when both stamps have them.
     *
     * @param MountTable $mounts The mount table, which a test points at a fixture.
     */
    public static function ofWithoutEdges(string $path, MountTable $mounts = new MountTable()): ?self
    {
        return self::read($path, $mounts, false);
    }

    private static function read(string $path, MountTable $mounts, bool $withEdges): ?self
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        $numbersLast = self::numbersLast($path, $mounts);
        $edges = $withEdges && !$numbersLast ? EdgeHash::ofPath($phpPath, (int) ($stat['size'] ?? 0)) : null;

        return self::fromStat($stat, $numbersLast, $edges);
    }

    /**
     * The stamp of an open file, which a Windows share answers from the server where a
     * `stat()` of the path can repeat a cached answer. The mount is found by the path the file
     * was opened by.
     *
     * @param resource $handle
     * @param MountTable $mounts The mount table, which a test points at a fixture.
     */
    public static function ofHandle($handle, MountTable $mounts = new MountTable()): ?self
    {
        $stat = @fstat($handle);
        if ($stat === false) {
            return null;
        }
        $path = stream_get_meta_data($handle)['uri'] ?? '';
        $numbersLast = $path === '' || str_contains($path, '://') || self::numbersLast($path, $mounts);

        return self::fromStat($stat, $numbersLast, $numbersLast ? null : EdgeHash::ofHandle($handle, (int) ($stat['size'] ?? 0)));
    }

    /**
     * The stamp of the regular file at `$path` read through an open of it, or null when it cannot
     * be opened, for the question whether another program deleted or replaced the file a moment
     * ago. An NFS client answers `stat()` from its attribute cache for up to a minute after
     * another client deleted or replaced the file, but asks the server when the file is opened,
     * for its close-to-open consistency, and a Windows share answers an open handle from the
     * server too. A file this process cannot read also reads as null.
     *
     * @param MountTable $mounts The mount table, which a test points at a fixture.
     */
    public static function ofOpened(string $path, MountTable $mounts = new MountTable()): ?self
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            return self::ofHandle($handle, $mounts);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Whether the inode numbers of the mount that holds `$path` last as long as the file, which
     * every mount does but one of {@see CLIENT_NUMBERED_TYPES} without `serverino` and a FUSE
     * mount of {@see FUSE_TYPE}. A path that no line of the table covers, as on Windows, keeps its
     * numbers.
     */
    private static function numbersLast(string $path, MountTable $mounts): bool
    {
        $mount = $mounts->entryWithOptionsFor($path);
        if ($mount === null) {
            return true;
        }
        if ($mount[1] === self::FUSE_TYPE || str_starts_with($mount[1], self::FUSE_TYPE . '.')) {
            return false;
        }

        return !in_array($mount[1], self::CLIENT_NUMBERED_TYPES, true) || in_array('serverino', $mount[3], true);
    }

    /** @param array<int|string, int> $stat */
    private static function fromStat(array $stat, bool $numbersLast, ?string $edges): self
    {
        $identity = $numbersLast ? (int) ($stat['ino'] ?? 0) : 0;

        return new self((int) ($stat['size'] ?? 0), (int) ($stat['mtime'] ?? 0), $identity === 0 ? null : $identity, $edges);
    }

    /**
     * True when `$now` is this file: the same size and modified time, and the same identity, or
     * the same edges, where both have them.
     */
    public function matches(?self $now): bool
    {
        return $now !== null && $this->changeIn($now) === '';
    }

    /**
     * What differs in `$now`, as a phrase that ends a sentence, or '' when nothing does. A file
     * that is gone is named so.
     */
    public function changeIn(?self $now): string
    {
        if ($now === null) {
            return 'it is gone';
        }
        if ($this->identity !== null && $now->identity !== null && $this->identity !== $now->identity) {
            return 'another file has its name now';
        }
        if ($now->size !== $this->size) {
            return sprintf('it was %d bytes and is %d now', $this->size, $now->size);
        }
        if ($now->mtime !== $this->mtime) {
            return 'its modified time changed';
        }
        if ($this->edges !== null && $now->edges !== null && $this->edges !== $now->edges) {
            return 'another file has its name now';
        }

        return '';
    }
}
