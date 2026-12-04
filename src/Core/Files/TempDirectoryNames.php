<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The one place the names of the app's own scratch in the library are spelled, being the
 * output temp directory and the write probe's file.
 *
 * Everything that writes one ({@see FileTransfer}'s cross-device staging, the output
 * temp placement) and everything that has to be blind to one (the disk walk, the scan
 * exclusions, the watcher) reads it from here, so the name can never drift between the
 * writer and the three readers that must agree with it.
 *
 * The name is `.tmp` rather than a product-branded one, because the app's release name is
 * not settled and a directory in the user's library is the last place to bake a guess
 * into. The leading dot is what makes the directory hidden on Samba and skipped by Plex,
 * Sonarr, Radarr, Lidarr, Jellyfin and Emby.
 */
final class TempDirectoryNames
{
    /** The hidden directory that holds media output temp files and cross-device staging. */
    public const string OUTPUT = '.tmp';

    /**
     * The start of every file {@see DirectoryWriteProbe} writes.
     *
     * A probe writes into a library root, which is inside the tree the watcher observes, so
     * every probe raises inotify events. The watcher must never read one as a change to the
     * library, because the file is gone before the scan it would schedule runs.
     */
    public const string WRITE_PROBE_PREFIX = '.write-probe-';

    /** The start of a process's scratch folder in the Temp Directory, which its process token ends. */
    public const string SCRATCH_PREFIX = 'scratch-';

    /** The start of a running scan's folder in the Temp Directory, which its process id follows. */
    public const string LANES_PREFIX = 'scan-enrich-lanes-';

    /**
     * The end of the name a move's source holds beside its old name while the move finishes. The
     * file is a whole copy of a person's file in a library folder, never in an output temp
     * directory, so nothing removes it by its name alone.
     */
    public const string MOVE_FINISHING_SUFFIX = '.move-finishing';

    /**
     * True when any segment of the path is the output temp directory.
     *
     * The comparison is segment-wise rather than `str_contains`, because a title folder
     * called `tmp` and a file named `.tmpx` belong to the user and stay visible.
     */
    public static function isInsideOutputTemp(string $path): bool
    {
        foreach (preg_split('#[/\\\\]+#', $path) ?: [] as $segment) {
            if ($segment === self::OUTPUT) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when this directory itself is the output temp directory. Both separators split it,
     * as in the checks beside it, where basename() splits on a backslash only on Windows.
     */
    public static function isOutputTempDirectory(string $path): bool
    {
        $segments = preg_split('#[/\\\\]+#', rtrim($path, '/\\')) ?: [];

        return end($segments) === self::OUTPUT;
    }

    /**
     * True when the path's final segment is a write probe's file.
     *
     * Only the final segment counts, because a probe is a file and never has children. A
     * folder the user named `.write-probe-x` keeps its contents visible.
     */
    public static function isWriteProbe(string $path): bool
    {
        $segments = preg_split('#[/\\\\]+#', rtrim($path, '/\\')) ?: [];

        return str_starts_with((string) end($segments), self::WRITE_PROBE_PREFIX);
    }

    /**
     * The segment that makes a file in an output temp directory the app's: eight hex characters,
     * at least one of them a letter, so a date of eight digits is never one.
     */
    public static function uniqueSegment(): string
    {
        do {
            $segment = bin2hex(random_bytes(4));
        } while (ctype_digit($segment));

        return $segment;
    }

    /** True when a file name holds a {@see uniqueSegment()}, as every file the app writes into an output temp directory does. */
    public static function isAppOutputName(string $name): bool
    {
        return preg_match('/\.(?=[0-9]*[a-f])[0-9a-f]{8}(?:\.|$)/', $name) === 1;
    }

    /** True when a name is one a copy to another disk is staged under, which ends with a {@see uniqueSegment()}. */
    public static function isStagingCopyName(string $name): bool
    {
        return preg_match('/\.(?=[0-9]*[a-f])[0-9a-f]{8}$/', $name) === 1;
    }

    /**
     * The name the source of a move takes for the moment between the check that its copy is
     * another file and its delete, which {@see FileTransfer::finishStoppedMove()} gives it.
     */
    public static function moveFinishingName(string $name): string
    {
        return FittedFileName::fit('', $name, '.' . self::uniqueSegment() . self::MOVE_FINISHING_SUFFIX);
    }

    /** True when a name is one {@see moveFinishingName()} makes. */
    public static function isMoveFinishingName(string $name): bool
    {
        return preg_match('/\.(?=[0-9]*[a-f])[0-9a-f]{8}' . preg_quote(self::MOVE_FINISHING_SUFFIX, '/') . '$/', $name) === 1;
    }

    /** True when `$candidate` is a name {@see moveFinishingName()} makes for the file named `$name`. */
    public static function isMoveFinishingNameOf(string $candidate, string $name): bool
    {
        return self::isMoveFinishingName($candidate)
            && FittedFileName::fit('', $name, substr($candidate, -self::moveFinishingSuffixLength())) === $candidate;
    }

    /**
     * The name a file had before {@see moveFinishingName()}, or null when the name is not such a
     * name or was cut to fit, because a cut name no longer holds the whole name it came from.
     */
    public static function nameBeforeMoveFinishing(string $name): ?string
    {
        if (!self::isMoveFinishingName($name)) {
            return null;
        }
        $before = substr($name, 0, -self::moveFinishingSuffixLength());
        $mayBeCut = FittedFileName::length($name, NameLengthUnit::Bytes) > FittedFileName::MAX_LENGTH - 4 && preg_match('/~[0-9a-f]{8}$/', $before) === 1;

        return $before === '' || $mayBeCut ? null : $before;
    }

    /** The bytes {@see moveFinishingName()} adds: a dot, the unique segment, and the suffix. */
    private static function moveFinishingSuffixLength(): int
    {
        return 9 + strlen(self::MOVE_FINISHING_SUFFIX);
    }

    /** The name of a process's own folder in the Temp Directory, by the process as {@see \App\Core\Process\RuntimeProcessContext} names it. */
    public static function scratchDirectoryName(string $process): string
    {
        return self::SCRATCH_PREFIX . $process;
    }

    /**
     * True when a folder directly in the Temp Directory is one the app made there: a process's
     * scratch folder, or a running scan's. No name of only digits is, because a title can have one.
     */
    public static function isScratchDirectoryName(string $name): bool
    {
        return preg_match('/^(?:' . self::SCRATCH_PREFIX . '(?:\d+|[0-9a-f]{12})|' . self::LANES_PREFIX . '\d+\.[0-9a-f]+(?:\.\d+)?)$/', $name) === 1;
    }

    /** The process a scratch folder's name names, or null when it names none. */
    public static function scratchDirectoryProcess(string $name): ?int
    {
        return preg_match('/^(?:' . self::SCRATCH_PREFIX . '|' . self::LANES_PREFIX . ')(\d+)(?:\.|$)/', $name, $match) === 1 ? (int) $match[1] : null;
    }

    /** The output temp directory that belongs to `$directory`. */
    public static function outputTempDirectoryFor(string $directory): string
    {
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::OUTPUT;
    }
}
