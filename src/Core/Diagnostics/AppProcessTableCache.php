<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Process\ProcessBootLatch;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * The last app-process table {@see WindowsProcessTable} produced, kept in one small file so
 * the rate limiter in front of it survives a process that does not.
 *
 * The memo has to outlive the object, because on one SAPI the object does not.
 * {@see AppMemoryProbe} memoizes its snapshot on an instance property for
 * {@see \App\Config\SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS}. Under
 * FrankenPHP worker mode that is right, because the container outlives the request, so the
 * roughly one-second `Get-CimInstance` call is paid once per window and every later render
 * is free. Under PHP's built-in server it does nothing, because `php -S` builds a fresh
 * container per request, so the memo starts empty every time and every dynamic request
 * re-spawns PowerShell. Measured on the development host on 2026-08-31: one spawn per
 * request, about 1.1 s of a 1.9 s request, on `/api/health`, which renders no widget.
 *
 * A memo parked on an object whose lifetime does not match the thing it limits is the shape
 * {@see ProcessBootLatch}'s per-process latch has: correct on the process it was designed
 * for and absent everywhere else. The window therefore lives somewhere with a lifetime of
 * its own, which is this file.
 *
 * {@see \App\Config\AppDataRoot} is the only authority for where app data lives, and the
 * runtime directory is its home for this kind of value: produced by the app about itself,
 * recomputable at any moment, and losable without losing anything a user typed, in the
 * bucket {@see DirectorySizeReport} and the session files share. It is never the library
 * database, which a restore replaces and which has nothing to do with this measurement, and
 * never `app_settings`, which holds what somebody chose.
 *
 * Only the rows {@see WindowsProcessTable::appProcesses()} selected are stored: this app's
 * own processes plus the measuring one. The full machine table they were filtered out of,
 * which is every command line on the box and some of which carry other programs' secrets,
 * stays in memory for the microseconds it takes to parse and never reaches disk.
 *
 * The entry records the `bin/` directory and the pid it was taken for, and a read hits only
 * when both still match. That is fidelity rather than caution about staleness, because the
 * table's contents depend on the asking pid: {@see WindowsProcessTable::parse()} keeps the
 * caller's own row so the widget can report its real working set instead of the PHP arena.
 * Serving it to a different process would hand it a snapshot with its own row missing, and
 * the widget would fall back to the arena figure it was written to replace. A miss costs one
 * fresh probe.
 *
 * It is best-effort throughout. A missing, unreadable, truncated or malformed file reads as
 * nothing cached, which sends the caller to a fresh probe, and the worst outcome is the cost
 * this class exists to avoid.
 */
final class AppProcessTableCache
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::PROCESS_TABLE;

    /** How long a temp file may sit unrenamed before it reads as abandoned. */
    private const int ABANDONED_TEMPORARY_SECONDS = 3600;

    public function __construct(private readonly string $path) {}

    /**
     * The stored table when it is inside `$ttlSeconds` and was taken for the same `$binDir`
     * and `$selfPid`, or null when there is nothing usable to read.
     *
     * An empty array and null are different answers and the caller depends on that. An empty
     * table is a probe that ran and could not enumerate, which the caller renders as a
     * degraded snapshot and which is worth rate-limiting like any other.
     *
     * @return array<int, array{cmdline: string, bytes: int}>|null
     */
    public function read(string $binDir, int $selfPid, int $ttlSeconds, int $now, ?string &$problem): ?array
    {
        $problem = null;
        $raw = @file_get_contents($this->path);
        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = Json::decodeStored($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::file('Process table cache', $this->path, $jsonError ?? 'Expected an array or object.', 'a cache miss');
        }
        if (!is_array($decoded) || !is_array($decoded['processes'] ?? null)) {
            return null;
        }

        if (Cast::toString($decoded['bin_dir'] ?? '') !== $binDir
            || Cast::toInt($decoded['self_pid'] ?? 0) !== $selfPid) {
            return null;
        }

        // A negative age is a clock that moved backwards rather than a fresh entry, so it
        // is treated as expired. The alternative is an entry that stands until the clock
        // catches up with whatever it was set to.
        $age = $now - Cast::toInt($decoded['taken_at'] ?? 0);
        if ($age < 0 || $age >= $ttlSeconds) {
            return null;
        }

        $table = [];
        foreach ($decoded['processes'] as $row) {
            if (!is_array($row)) {
                continue;
            }

            $pid = Cast::toInt($row['pid'] ?? 0);
            if ($pid < 1) {
                continue;
            }

            $table[$pid] = [
                'cmdline' => Cast::toString($row['cmdline'] ?? ''),
                'bytes'   => Cast::toInt($row['bytes'] ?? 0),
            ];
        }

        return $table;
    }

    /**
     * Records `$table` as the reading for this `$binDir` and `$selfPid` pair.
     *
     * It writes a sibling temp file and renames it over the target rather than opening the
     * target in place. A reader that catches a half-written file gets a JSON parse failure,
     * which this class reads as nothing cached and recovers from, and a reader that catches a
     * truncated then re-filled file can get a document that parses and is wrong. The rename
     * is the convention every swapped file in this codebase follows.
     *
     * The temp name is unique per write rather than per process. A pid does not separate the
     * writers that collide here, because FrankenPHP's workers are threads of one process, so
     * they share a pid while each keeps its own PHP context and its own instance memo, and
     * two of them can miss the window and write in the same instant under an identical name.
     * The losing thread then writes into the file the winner has renamed into place, leaving
     * its own bytes trailing a shorter document. That parses as nothing, so it degrades to a
     * fresh probe rather than a wrong answer, and it degrades for a whole window, which is
     * what the temp file prevents.
     *
     * @param array<int, array{cmdline: string, bytes: int}> $table
     * @return Result<null>
     */
    public function write(string $binDir, int $selfPid, array $table, int $now): Result
    {
        $processes = [];
        foreach ($table as $pid => $row) {
            $processes[] = ['pid' => $pid, 'cmdline' => $row['cmdline'], 'bytes' => $row['bytes']];
        }

        $payload = Json::encodeStored(
            ['taken_at' => $now, 'bin_dir' => $binDir, 'self_pid' => $selfPid, 'processes' => $processes],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if ($payload === null) {
            return Result::invalidJsonFailure('Could not encode the process table cache for storage.');
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure('Could not write the process table cache.');
        }

        $this->sweepAbandonedTemporaries($now);

        $temporary = self::temporaryPathFor($this->path, $selfPid);
        if (@file_put_contents($temporary, $payload, LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write the process table cache.');
        }

        if (!@rename($temporary, $this->path)) {
            @unlink($temporary);

            return Result::fileSystemFailure('Could not write the process table cache.');
        }

        return Result::success();
    }

    /**
     * The scratch path one write uses before its rename.
     *
     * It is static and pure so it can be asserted. The only way to show that a name
     * generator does not repeat is to look at the names it generates, and every name this
     * class produces inside {@see write()} is consumed by a rename in the next statement,
     * which makes it unobservable from a test. It is exposed the way
     * {@see AppMemoryProbe::parseMemoryLimit()} is, and for the same reason: the property
     * under test is a property of a string and does not need a filesystem to demonstrate.
     *
     * The pid is kept for the operator who finds one of these in `runtime/` and wants to
     * know which process abandoned it, and the random half is what keeps two writers apart.
     * Both sit between the target name and `.tmp`, so the name falls inside the glob
     * {@see sweepAbandonedTemporaries()} collects.
     */
    public static function temporaryPathFor(string $path, int $selfPid): string
    {
        return sprintf('%s.%d.%s.tmp', $path, $selfPid, bin2hex(random_bytes(4)));
    }

    /**
     * Deletes temp files an earlier write never renamed.
     *
     * A unique name per write is what makes the concurrent case safe, and it is what makes
     * this necessary: a process killed between the write and the rename leaves a file whose
     * name will never be chosen again, and nothing else collects it. The runtime directory
     * has no general sweeper to inherit that from, because
     * {@see \App\Tasks\Housekeeping\RuntimeLogCapper} names its three logs one by one and documents
     * why a glob over the directory would be wrong, so the pattern owns its own litter here,
     * where the name is known.
     *
     * The window is an hour rather than a second, so this never removes a temp file another
     * thread is between the two calls of, and no write survives being an hour late.
     */
    private function sweepAbandonedTemporaries(int $now): void
    {
        $cutoff = $now - self::ABANDONED_TEMPORARY_SECONDS;

        foreach ((array) glob($this->path . '.*.tmp') as $candidate) {
            if (!is_string($candidate) || !is_file($candidate)) {
                continue;
            }

            $modified = @filemtime($candidate);
            if ($modified !== false && $modified < $cutoff) {
                @unlink($candidate);
            }
        }
    }
}
