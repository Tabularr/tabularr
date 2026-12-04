<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathReachability;

/**
 * Answers whether the app can write into a directory by writing into it.
 *
 * `is_writable()` asks the platform what it believes rather than trying it, and what the
 * platform believes is not the question. On a root-squashed NFS export it answers from the
 * mode bits, which say yes for a directory the app's uid cannot write. On a share mounted
 * read only it repeats what the mount reported. On Windows `chmod` sets the read-only
 * attribute, which governs files rather than directories, so a mode a caller believes it set
 * is not what a write meets. The only reliable answer is a write, and the only reliable
 * answer about a read is a read back.
 *
 * The probe creates a file, writes a short fixed string, flushes it, syncs it, reads it back,
 * compares, and deletes the file inside a `finally` that runs however the probe ends. A
 * read-back that differs is {@see WriteProbeStatus::NotWritable} rather than a success,
 * because a filesystem that accepts bytes and returns different ones is not one to trust with
 * an install, and it is exactly the shape a badly locked network mount fails in.
 *
 * A file it wrote and cannot delete is a refusal too, with {@see self::UNDELETABLE_DETAIL},
 * because every task that replaces a file deletes one. A share that grants create and not
 * delete does this. The delete is tried again for about half a second first, because a
 * program that holds a new file open for a moment, such as an indexer or a virus scanner,
 * delays a delete on Windows without refusing it. Such a folder keeps the probe's file, so a
 * folder that already holds an hour-old one this account wrote and cannot delete gets the
 * same answer without a new file.
 *
 * The name begins with {@see TempDirectoryNames::WRITE_PROBE_PREFIX}. The leading dot hides a
 * leftover from a killed process from a file manager, the next probe of the folder deletes it once
 * it is an hour old, and the prefix is what the library walk and the watcher ignore, the way they
 * ignore `.tmp/`. It carries the pid and eight random hex characters, so two processes probing
 * one directory at the same moment never meet on a name and neither deletes the other's file.
 * It ends with eight hex characters that name this computer and account, which is how a probe
 * knows a leftover as its own. The file's owner cannot say that, because Windows names no owner
 * to PHP and a Linux CIFS mount shows every file as the one owner its mount options name.
 *
 * Asked for ownership, it also checks who owns the file it wrote, and a file another account
 * owns is {@see WriteProbeStatus::NotOwned}. Only the runtime directory asks, because the
 * session files there are the one thing PHP refuses to read back from a file it does not own.
 *
 * It never throws and never logs. It returns what it saw as a value, and the caller decides
 * whether that is worth a line.
 */
class DirectoryWriteProbe
{
    /**
     * What a probe records for a folder Windows does not let this account open. The readers
     * compare against it to tell that refusal from a folder that is not there.
     */
    public const string REFUSED_DETAIL = 'Windows does not let Tabularr open this folder or a folder above it';

    /**
     * What a probe records for a folder that takes a new file and refuses its delete. The
     * readers compare against it to word that refusal for a person.
     */
    public const string UNDELETABLE_DETAIL = 'Tabularr can add files to this folder but not delete them';

    /** How old a probe file must be before the next probe of its folder takes it as one a killed probe left. */
    private const int LEFT_BEHIND_SECONDS = 3600;

    /**
     * The waits in milliseconds before each further try of a refused delete, about half a
     * second in all, which outlasts the moment an indexer or a scanner holds a new file open.
     */
    private const array DELETE_RETRY_MS = [50, 150, 300];

    /** The fixed bytes written and read back. Their content carries no meaning beyond identity. */
    private const string PAYLOAD = "tabularr write probe\n";

    public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
    {
        $startedAt = hrtime(true);
        $root = rtrim($directory, '/\\');

        if ($root !== '' && !is_dir($root) && $this->refusesAccess($root)) {
            // PHP reports a folder Windows keeps this account out of as missing, and the fix
            // for that is a permission rather than a mount.
            return WriteProbeResult::notWritable(self::REFUSED_DETAIL, self::elapsedMs($startedAt));
        }
        if ($root === '' || !is_dir($root)) {
            return WriteProbeResult::missing(
                'The directory does not exist.',
                self::elapsedMs($startedAt),
            );
        }

        if ($this->removeLeftBehind($root)) {
            return WriteProbeResult::notWritable(self::UNDELETABLE_DETAIL, self::elapsedMs($startedAt), tookFile: true);
        }

        $path = $root . DIRECTORY_SEPARATOR . TempDirectoryNames::WRITE_PROBE_PREFIX . getmypid() . '-' . bin2hex(random_bytes(4)) . '-' . self::accountTag();

        $removed = false;
        try {
            $result = $this->write($path, $startedAt, $requireOwnership);
        } finally {
            // Unconditional, because every path out of write() leaves either a file or
            // nothing, and asking which first is one more call that can fail.
            $removed = $this->removePatiently($path);
        }

        // A step that failed already names its own reason. Only a file that passed every
        // step and stayed is the delete's refusal.
        if (!$removed && $result->status !== WriteProbeStatus::NotWritable) {
            return WriteProbeResult::notWritable(self::UNDELETABLE_DETAIL, self::elapsedMs($startedAt), tookFile: true);
        }

        return $result;
    }

    /**
     * Whether this account can open an existing file for writing. It writes nothing, and the
     * file keeps its bytes and its time.
     *
     * On POSIX, closing the handle drops every lock this process holds on the file, so a caller
     * never asks it about a database this process has open.
     */
    public function opensForWriting(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }
        $handle = @fopen($file, 'r+b');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    /**
     * Deletes the files earlier probes left in one folder, and says whether one this account
     * wrote refused its delete. Only this class's names count, and only once an hour old,
     * because a probe takes milliseconds. A name without this account's ending, which another
     * account, another computer, or an older Tabularr wrote, is deleted when it can be and
     * never answers.
     */
    private function removeLeftBehind(string $root): bool
    {
        $cutoff = time() - self::LEFT_BEHIND_SECONDS;
        $own = '-' . self::accountTag();
        foreach (glob($root . DIRECTORY_SEPARATOR . TempDirectoryNames::WRITE_PROBE_PREFIX . '*', GLOB_NOSORT) ?: [] as $left) {
            $name = basename($left);
            if (preg_match('/^' . preg_quote(TempDirectoryNames::WRITE_PROBE_PREFIX, '/') . '\d+-[0-9a-f]{8}(?:-[0-9a-f]{8})?$/', $name) !== 1) {
                continue;
            }
            clearstatcache(true, $left);
            $mtime = @filemtime($left);
            if (is_link($left) || !is_file($left) || $mtime === false || $mtime >= $cutoff) {
                continue;
            }
            if (!str_ends_with($name, $own)) {
                $this->remove($left);
            } elseif (!$this->removePatiently($left)) {
                // One refusal answers, so the rest of this account's files wait for the probe
                // that finds the folder fixed.
                return true;
            }
        }

        return false;
    }

    /** Deletes a probe file, and tries again over about half a second when the delete is refused. */
    private function removePatiently(string $path): bool
    {
        if ($this->remove($path)) {
            return true;
        }
        foreach (self::DELETE_RETRY_MS as $waitMs) {
            usleep($waitMs * 1000);
            if ($this->remove($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes a probe file and says whether it is gone, which a path never created also is.
     *
     * A seam. A folder that takes a file and refuses its delete is a share's permission, which a
     * unit test cannot arrange. Production never overrides it.
     *
     * @phpstan-impure
     */
    protected function remove(string $path): bool
    {
        if (@unlink($path)) {
            return true;
        }
        clearstatcache(true, $path);

        return !file_exists($path);
    }

    /**
     * Eight hex characters that name this computer and the account this process runs as, the
     * uid on POSIX and the domain and user name on Windows. They end every probe file's name.
     */
    private static function accountTag(): string
    {
        $account = ProcessOwner::effectiveUid() ?? ((getenv('USERDOMAIN') ?: '') . '\\' . (getenv('USERNAME') ?: ''));

        return hash('crc32b', php_uname('n') . "\0" . $account);
    }

    /**
     * Whether Windows keeps this account out of a folder that PHP reports as missing.
     *
     * A seam as well, because a refusal is a property of the account a test does not run as.
     * {@see \App\Library\Access\LibraryRootWriteVerifier} asks it too, so one answer serves both.
     */
    public function refusesAccess(string $directory): bool
    {
        return PathReachability::refusesAccess($directory);
    }

    /**
     * Reads the probe file back.
     *
     * A seam. A filesystem that returns bytes it was not given is the
     * one failure a test cannot provoke on a healthy development host, and it is the one the
     * comparison below exists for. Production never overrides it.
     */
    protected function readBack(string $path): string|false
    {
        error_clear_last();

        return @file_get_contents($path);
    }

    /**
     * The uid that owns the probe file when PHP's session handler would refuse it, or null.
     *
     * The second seam, for the same reason as {@see readBack()}: a host that squashes the
     * test's own files is not one a unit test can arrange. Production never overrides it.
     */
    protected function foreignOwner(string $path): ?int
    {
        return ProcessOwner::foreignOwner($path);
    }

    private function write(string $path, int|float $startedAt, bool $requireOwnership): WriteProbeResult
    {
        error_clear_last();
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            return WriteProbeResult::notWritable(PhpErrorMessage::last('the file could not be created'), self::elapsedMs($startedAt));
        }

        error_clear_last();
        $written = @fwrite($handle, self::PAYLOAD);
        if ($written !== strlen(self::PAYLOAD)) {
            @fclose($handle);

            return WriteProbeResult::notWritable(PhpErrorMessage::last('the bytes could not be written'), self::elapsedMs($startedAt), tookFile: true);
        }

        error_clear_last();
        if (@fflush($handle) === false) {
            @fclose($handle);

            return WriteProbeResult::notWritable(PhpErrorMessage::last('the file could not be flushed'), self::elapsedMs($startedAt), tookFile: true);
        }

        // The sync is what makes the answer about the filesystem rather than about the page
        // cache. A mount that accepts a write and refuses the commit is a real shape, and
        // without this the probe reports a directory as writable on the strength of bytes
        // that never left memory.
        error_clear_last();
        if (@fsync($handle) === false) {
            @fclose($handle);

            return WriteProbeResult::notWritable(PhpErrorMessage::last('the file could not be synced to disk'), self::elapsedMs($startedAt), tookFile: true);
        }

        @fclose($handle);

        $readBack = $this->readBack($path);
        if ($readBack === false) {
            return WriteProbeResult::notWritable(PhpErrorMessage::last('the file could not be read back'), self::elapsedMs($startedAt), tookFile: true);
        }

        if ($readBack !== self::PAYLOAD) {
            return WriteProbeResult::notWritable('wrote and read different bytes', self::elapsedMs($startedAt), tookFile: true);
        }

        $owner = $requireOwnership ? $this->foreignOwner($path) : null;
        if ($owner !== null) {
            return WriteProbeResult::notOwned(sprintf(
                'a file Tabularr creates there belongs to uid %d, and Tabularr runs as uid %d',
                $owner,
                ProcessOwner::effectiveUid() ?? -1,
            ), self::elapsedMs($startedAt));
        }

        return WriteProbeResult::writable(self::elapsedMs($startedAt));
    }


    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
