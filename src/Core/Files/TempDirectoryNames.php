<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\AppDataRoot;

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
 * into. The leading dot hides the directory on Samba, on Linux, and on a Mac. It does not keep
 * Plex from a file in it when a library scan names the directory itself, so a file that waits in
 * it also takes a {@see waitingName()}, which ends in {@see WAITING_ENDING}.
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
    public const string WRITE_PROBE_PREFIX = AppDataRoot::WRITE_PROBE_PREFIX;

    /** The start of a process's scratch folder in the Temp Directory, which its process token ends. */
    public const string SCRATCH_PREFIX = AppDataRoot::SCRATCH_FOLDER_PREFIX;

    /**
     * The start of the folder a Tesseract read writes the pictures of its cues into, inside a
     * process's scratch folder, which a hex segment of twelve characters follows.
     */
    public const string OCR_PICTURES_PREFIX = 'ocr-';

    /** The start of a running scan's folder in the Temp Directory, which its process id follows. */
    public const string LANES_PREFIX = AppDataRoot::SCAN_LANES_FOLDER_PREFIX;

    /**
     * The end of the name a move's source holds beside its old name while the move finishes. The
     * file is a whole copy of a person's file in a library folder, never in an output temp
     * directory, so nothing removes it by its name alone.
     */
    public const string MOVE_FINISHING_SUFFIX = '.move-finishing';

    /**
     * The end of the name of the hidden folder a person's files wait in while files trade names, see
     * {@see \App\Library\Rename\NameTrades}. Each file has its own {@see waitingName()} in it. The folder is hidden
     * because Sonarr's library scan takes any other file for an extra of an episode when the episode is in
     * its name, whatever its ending. The owed work ledger says which name each file takes, so nothing
     * removes one of these folders by its name while it holds a file.
     */
    public const string TRADING_NAMES_SUFFIX = '.trading-names';

    /** The start of the name of a file that waits in a hidden folder, see {@see waitingName()}. */
    private const string WAITING_PREFIX = '.';

    /**
     * The end of the name of every file that waits in a hidden folder, after the file's own extension,
     * see {@see waitingName()}. No media server, media manager, or player reads a file of this ending,
     * so none of them lists or opens a file before it is in its place.
     */
    public const string WAITING_ENDING = '.tabularr-part';

    /** What {@see WAITING_PREFIX} is before a name that starts with an underscore. */
    private const string BEFORE_UNDERSCORE = '.-';

    /**
     * How many bytes of a {@see waitingName()} stay free for what a tool adds to it, of which the
     * longest are the splitter's `_segments.csv`, the joiner's `.chapters.xml`, and the
     * `.cover<n>.<ext>` of an attached picture.
     */
    public const int SPARE_BYTES = 16;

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

    /**
     * The name a file waits under in a hidden folder until it takes its place: a dot, `$stem`,
     * `$rest`, which ends with the file's own extension, and {@see WAITING_ENDING}, cut to fit one
     * file name with {@see SPARE_BYTES} to spare.
     *
     * The folder alone hides nothing from Plex. A library scan of a folder above skips a hidden
     * folder, but a library scan that names the hidden folder itself reads it, and a program that
     * watches a library for Plex names the folder of every file that appears. Plex, Jellyfin, Emby,
     * Sonarr, Radarr, and Lidarr read a file only by an extension they know, so the ending keeps the
     * file out of each of them whatever asks them to read the folder, and the dot hides it from a
     * person's file browser as well. docs/MEDIA_SERVERS.md "What each app reads in a hidden folder" has
     * the measurements. The file's own extension stays in the name before the ending, because
     * {@see extensionOf()} reads the file's format from it, which {@see \App\Core\Process\ToolOutputFormats}
     * tells FFmpeg and mkvmerge, since neither chooses it from the ending.
     *
     * A stem that starts with an underscore takes a hyphen after the dot, because Samba refuses a name
     * that starts with `._` where its support for Macs is on.
     */
    public static function waitingName(string $stem, string $rest): string
    {
        return FittedFileName::fit(str_starts_with($stem, '_') ? self::BEFORE_UNDERSCORE : self::WAITING_PREFIX, $stem, $rest . self::WAITING_ENDING, self::SPARE_BYTES);
    }

    /** The {@see waitingName()} of the file or folder at `$path`, whose own name it keeps after the dot. */
    public static function waitingNameOf(string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return self::waitingName(pathinfo($path, PATHINFO_FILENAME), $extension === '' ? '' : '.' . $extension);
    }

    /**
     * The name a copy waits under in the hidden folder beside its destination while it is written: the
     * {@see waitingName()} of the destination's whole file name with a {@see uniqueSegment()} after it.
     */
    public static function stagingCopyName(string $destinationName): string
    {
        return self::waitingName($destinationName, '.' . self::uniqueSegment());
    }

    /** True when a file name ends in {@see WAITING_ENDING}, as the name of every file that waits does. */
    public static function isWaitingName(string $name): bool
    {
        return str_ends_with($name, self::WAITING_ENDING);
    }

    /** `$path` without {@see WAITING_ENDING}, or `$path` itself when it does not end in it. */
    public static function withoutWaitingEnding(string $path): string
    {
        return self::isWaitingName($path) ? substr($path, 0, -strlen(self::WAITING_ENDING)) : $path;
    }

    /**
     * The extension of the file at `$path` as its format is named, without the dot: the one before
     * {@see WAITING_ENDING} for a file that waits, and the last one for any other file, a file that
     * waits under the name an earlier version gave it included.
     */
    public static function extensionOf(string $path): string
    {
        return pathinfo(self::withoutWaitingEnding($path), PATHINFO_EXTENSION);
    }

    /**
     * The name of a file a tool writes beside the waiting file at `$waitingPath`, such as a list, a
     * part, or a picture it takes out of the file, which is `$addition` put before
     * {@see WAITING_ENDING}, so it waits unread as the file does. `$addition` ends with the extension of
     * what the tool writes.
     */
    public static function besideWaiting(string $waitingPath, string $addition): string
    {
        return self::withoutWaitingEnding($waitingPath) . $addition . self::WAITING_ENDING;
    }

    /** True when a file name holds a {@see uniqueSegment()}, as every file the app writes into an output temp directory does. */
    public static function isAppOutputName(string $name): bool
    {
        return preg_match('/\.(?=[0-9]*[a-f])[0-9a-f]{8}(?:\.|$)/', $name) === 1;
    }

    /**
     * The names among `$names` of the files whose output `$candidate` is named as, which are none
     * when it is no output of theirs. Tabularr names an output after the file it is made from, as
     * {@see OutputTempPathProvider} does: the file's name without its extension, a
     * {@see uniqueSegment()}, and the rest, such as the output's extension. A copy to another disk
     * is staged under the file's whole name and a segment, as {@see FileTransfer} stages it. Both
     * are cut to fit as {@see FittedFileName::fit()} cuts them, see {@see waitingName()}, and end in
     * {@see WAITING_ENDING}, which the names earlier versions gave them do not. A person's file named the same way
     * matches only when a file in `$names` has the name it would be made from. A segment followed by
     * more than one extension is part of a file's own name, and a name whose last two parts could
     * both be a segment is tried both ways.
     *
     * @param list<string> $names The names in the folder that holds the output temp directory.
     * @return list<string>
     */
    public static function sourcesOfAppOutput(string $candidate, array $names): array
    {
        $ending = self::isWaitingName($candidate) ? self::WAITING_ENDING : '';
        $bare = self::withoutWaitingEnding($candidate);
        // An output name ends with the segment and at most one extension, so a segment that more
        // follows is part of a file's own name.
        if (preg_match_all('/\.(?=[0-9]*[a-f])[0-9a-f]{8}(?=(?:\.[^.]*)?$)/', $bare, $segments, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $byStem = [];
        foreach ($names as $name) {
            $byStem[pathinfo($name, PATHINFO_FILENAME)][] = $name;
        }
        $byName = array_fill_keys($names, true);
        $sources = [];
        foreach (self::waitingStarts($bare) as $prefix) {
            foreach ($segments[0] as [, $offset]) {
                $stem = substr($bare, strlen($prefix), $offset - strlen($prefix));
                $suffix = substr($bare, $offset) . $ending;
                $staged = strlen($suffix) - strlen($ending) === 9;
                $sources = [...$sources, ...($byStem[$stem] ?? [])];
                if ($staged && isset($byName[$stem])) {
                    $sources[] = $stem;
                }
                // A name cut to fit ends its stem with a tilde and eight hex of the whole stem's hash,
                // so only the names that fit to the candidate are its sources.
                if (preg_match('/~[0-9a-f]{8}$/', $stem) === 1) {
                    foreach ($names as $name) {
                        $spare = $prefix === '' ? 0 : self::SPARE_BYTES;
                        if (FittedFileName::fit($prefix, pathinfo($name, PATHINFO_FILENAME), $suffix, $spare) === $candidate
                            || ($staged && FittedFileName::fit($prefix, $name, $suffix, $spare) === $candidate)) {
                            $sources[] = $name;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($sources));
    }

    /**
     * What may stand before the stem in an output's name: nothing, as in the outputs of earlier
     * versions and in a staged copy, and what {@see waitingName()} puts there.
     *
     * @return list<string>
     */
    private static function waitingStarts(string $name): array
    {
        $starts = [''];
        if (str_starts_with($name, self::WAITING_PREFIX)) {
            $starts[] = self::WAITING_PREFIX;
        }
        if (str_starts_with($name, self::BEFORE_UNDERSCORE . '_')) {
            $starts[] = self::BEFORE_UNDERSCORE;
        }

        return $starts;
    }

    /**
     * True when a name is one a copy to another disk is staged under, which ends with a
     * {@see uniqueSegment()} and {@see WAITING_ENDING}, or with the segment alone as earlier versions
     * named it.
     */
    public static function isStagingCopyName(string $name): bool
    {
        return preg_match('/\.(?=[0-9]*[a-f])[0-9a-f]{8}$/', self::withoutWaitingEnding($name)) === 1;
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

    /** The folder in `$directory` that files wait in while files trade names, with the mark `$mark` of one trade. */
    public static function tradingNamesFolder(string $directory, string $mark): string
    {
        return $directory . '/.' . $mark . self::TRADING_NAMES_SUFFIX;
    }

    /** True when the path is a folder {@see tradingNamesFolder()} names, or lies in one. */
    public static function isInTradingNamesFolder(string $path): bool
    {
        return str_contains($path, self::TRADING_NAMES_SUFFIX)
            && preg_match('#(?:^|[/\\\\])\.(?=[0-9]*[a-f])[0-9a-f]{8}' . preg_quote(self::TRADING_NAMES_SUFFIX, '#') . '(?:[/\\\\]|$)#', $path) === 1;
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

    /** The name of a new folder for the pictures of a Tesseract read. */
    public static function ocrPicturesDirectoryName(): string
    {
        return self::OCR_PICTURES_PREFIX . bin2hex(random_bytes(6));
    }

    /**
     * True when a recorded folder is one a Tesseract read made for its pictures inside a process's
     * scratch folder, which a stopped run's cleanup deletes with what it holds.
     */
    public static function isOcrPicturesDirectory(string $path): bool
    {
        $path = rtrim($path, '/\\');

        return preg_match('/^' . self::OCR_PICTURES_PREFIX . '[0-9a-f]{12}$/', basename($path)) === 1
            && self::isScratchDirectoryName(basename(dirname($path)));
    }

    /** The output temp directory that belongs to `$directory`. */
    public static function outputTempDirectoryFor(string $directory): string
    {
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::OUTPUT;
    }
}
