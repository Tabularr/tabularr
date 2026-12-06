<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;

/**
 * Streaming gzip of one file to another, and the single authority on moving bytes through
 * ext-zlib in this app.
 *
 * The methods are injection-free statics, because the callers sit on opposite sides of the
 * container. {@see \App\Core\Logging\LogArchive} is reached from
 * {@see \App\Core\Logging\FileLogSink}, which is `new`ed before any container exists, and
 * {@see \App\Backup\BackupService} is fully DI-wired. Both must gzip identically, so
 * the byte-moving lives here and each caller keeps its own policy: what to name the target,
 * whether to delete the source, and what a failure means.
 *
 * It is gzip rather than zip, because ext-zlib is always present while ext-zip is not, and
 * `.gz` opens natively on Linux with `zcat` and `gzip -d` and on Windows with 7-Zip, WinRAR
 * and `tar -xzf`.
 *
 * Every method is best-effort and never throws. A failure returns false after removing its
 * own partial output, leaving the source untouched so the caller can retry or fall back.
 * Neither method deletes the source, and neither overwrites an existing target, because
 * refusing an existing target is what keeps a half-finished run from being mistaken for a
 * complete one.
 *
 * Both directions stream in bounded chunks. The files here run to gigabytes for a database
 * backup, or hundreds of megabytes for a rotated log, so neither is ever loaded whole.
 */
final class GzipFile
{
    /** Suffix a gzipped file carries. */
    public const string SUFFIX = '.gz';

    /**
     * Gzips `$source` into `$target`. The source is left in place, and deleting it is the
     * caller's decision, taken only after this returns true.
     *
     * @param int $level zlib compression level 0-9; see
     *                   {@see SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL}.
     * @param HostPlatform|null $platform the platform whose file modes apply, which a test sets
     * @param (\Closure(int): void)|null $onRead called with the bytes read so far after each piece,
     *        so a long compression can say how far it is
     */
    public static function compress(string $source, string $target, int $level, ?HostPlatform $platform = null, ?\Closure $onRead = null): bool
    {
        if (!is_file($source) || !function_exists('gzopen') || file_exists($target)) {
            return false;
        }

        $in = @fopen($source, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @gzopen($target, 'wb' . max(0, min(9, $level)));
        if ($out === false) {
            fclose($in);
            return false;
        }
        self::takeSourceMode($source, $target, $platform ?? HostPlatform::current());

        $copied = self::pump($in, $out, $onRead);
        fclose($in);
        // gzclose flushes the deflate buffer, so its failure is real data loss.
        $closed = gzclose($out);

        if (!$copied || !$closed) {
            @unlink($target);
            return false;
        }

        return true;
    }

    /**
     * Inflates a gzipped `$source` into a plain `$target`, verifying the archive against
     * its own gzip trailer. The gzipped source is left in place, because a backup archive
     * is still the archive after being read.
     *
     * It verifies rather than only inflating, because zlib's read side does not report a
     * truncated stream: `gzread` stops at the cut, `gzeof` goes true, `gzclose` succeeds,
     * and a caller that trusts them gets a partial file with every indication of success.
     * Measured on PHP 8.5: a half-copied archive inflates to half its bytes and raises
     * nothing. The consumer is a database restore, which would write those bytes over the
     * live database and find out later. So this checks what `gzip -t` checks, the CRC32 and
     * the uncompressed length recorded in the trailer, accumulated during the inflate so a
     * multi-gigabyte archive is still read once.
     *
     * The magic-number check up front is the same guard one step earlier. zlib passes
     * non-gzip bytes through verbatim, so without it a plain file renamed to `.gz` inflates
     * to itself.
     *
     * Single-member archives only. The trailer belongs to the last member, so a
     * concatenated stream is rejected, and everything this app writes is single-member.
     *
     * A stream that inflates past `$maxBytes` is stopped there, because a few megabytes can
     * inflate to a thousand times that and the trailer, which comes last, can say anything.
     *
     * @param HostPlatform|null $platform the platform whose file modes apply, which a test sets
     * @param int|null $maxBytes the most bytes the target may hold, or null for no limit
     * @param bool|null $pastLimit set to whether the limit is why it returned false
     * @param bool|null $writeRefused set to whether the target refused a write or its close,
     *                                which is what a full disk does
     * @param-out bool $pastLimit
     * @param-out bool $writeRefused
     */
    public static function decompress(
        string $source,
        string $target,
        ?HostPlatform $platform = null,
        ?int $maxBytes = null,
        ?bool &$pastLimit = null,
        ?bool &$writeRefused = null,
    ): bool {
        $pastLimit = false;
        $writeRefused = false;
        if (!is_file($source) || !function_exists('gzopen') || file_exists($target)) {
            return false;
        }
        if (self::readAt($source, 0, 2) !== "\x1f\x8b") {
            return false;
        }

        $in = @gzopen($source, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            gzclose($in);
            return false;
        }
        self::takeSourceMode($source, $target, $platform ?? HostPlatform::current());

        $crc = hash_init('crc32b');
        $bytes = 0;
        $copied = true;

        while (!gzeof($in)) {
            $chunk = @gzread($in, SettingsRegistry::ARCHIVE_CHUNK_BYTES);
            if ($chunk === false) {
                $copied = false;
                break;
            }
            if ($chunk === '') {
                // No progress. EOF is fine, and anything else is a stalled read that would
                // otherwise spin this loop forever.
                $copied = gzeof($in);
                break;
            }
            hash_update($crc, $chunk);
            $bytes += strlen($chunk);
            if ($maxBytes !== null && $bytes > $maxBytes) {
                $pastLimit = true;
                $copied = false;
                break;
            }
            if (@fwrite($out, $chunk) !== strlen($chunk)) {
                // A short write is a full disk, and a failure, so the caller drops the
                // truncated target instead of trusting it.
                $copied = false;
                $writeRefused = true;
                break;
            }
        }

        gzclose($in);
        $closed = fclose($out);
        $writeRefused = $writeRefused || !$closed;

        if (!$copied || !$closed || !self::trailerMatches($source, hash_final($crc), $bytes)) {
            @unlink($target);
            return false;
        }

        return true;
    }

    /**
     * The length the archive says it inflates to, from its trailer, or null when the last four
     * bytes cannot be read. The trailer holds the length modulo 2^32, so for a file past 4 GB
     * this is less than the real length, and a caller may only use it as the least it needs.
     */
    public static function inflatedSize(string $source): ?int
    {
        $isize = self::readAt($source, -4, 4);
        if ($isize === null || strlen($isize) !== 4) {
            return null;
        }
        /** @var array{size: int} $fields */
        $fields = unpack('Vsize', $isize);

        return $fields['size'];
    }

    /**
     * Compares what was inflated against the gzip trailer: CRC32 then ISIZE, both
     * little-endian uint32 in the last 8 bytes. ISIZE is the uncompressed length modulo
     * 2^32, and a database backup can exceed 4 GB, so the comparison wraps the same way
     * rather than treating a large file as a mismatch.
     */
    private static function trailerMatches(string $source, string $crcHex, int $bytes): bool
    {
        $trailer = self::readAt($source, -8, 8);
        if ($trailer === null || strlen($trailer) !== 8) {
            return false;
        }

        /** @var array{crc: int, size: int}|false $fields */
        $fields = unpack('Vcrc/Vsize', $trailer);
        if ($fields === false) {
            return false;
        }

        return sprintf('%08x', $fields['crc']) === $crcHex
            && $fields['size'] === $bytes % 4294967296;
    }

    /**
     * Reads `$length` bytes at `$offset`, where a negative offset counts from the end, or
     * null when the file cannot be opened or seeked there.
     *
     * @param positive-int $length
     */
    private static function readAt(string $path, int $offset, int $length): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $seeked = fseek($handle, $offset, $offset < 0 ? SEEK_END : SEEK_SET);
        $bytes = $seeked === 0 ? @fread($handle, $length) : false;
        fclose($handle);

        return $bytes === false ? null : $bytes;
    }

    /**
     * Streams `$in` into the gzip `$out` in bounded chunks.
     *
     * @param resource $in
     * @param resource $out
     * @param (\Closure(int): void)|null $onRead
     */
    private static function pump($in, $out, ?\Closure $onRead = null): bool
    {
        $read = 0;
        while (!feof($in)) {
            $chunk = @fread($in, SettingsRegistry::ARCHIVE_CHUNK_BYTES);
            if ($chunk === false) {
                return false;
            }
            if ($chunk === '') {
                // No progress. EOF is fine, and anything else is a stalled read that would
                // otherwise spin this loop forever.
                return feof($in);
            }
            if (@gzwrite($out, $chunk) !== strlen($chunk)) {
                return false;
            }
            $read += strlen($chunk);
            if ($onRead !== null) {
                $onRead($read);
            }
        }

        return true;
    }

    /**
     * Gives the new `$target` the permission bits of `$source` on POSIX, before any byte is
     * written, so a 0600 backup never has a readable archive or a readable expansion.
     */
    private static function takeSourceMode(string $source, string $target, HostPlatform $platform): void
    {
        if (!$platform->isPosix()) {
            return;
        }
        $perms = @fileperms($source);
        if ($perms !== false) {
            @chmod($target, $perms & 0777);
        }
    }
}
