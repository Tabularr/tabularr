<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRunner;

/**
 * What a Windows drive letter maps to, asked of the registry rather than of the mount
 * table this process happens to have.
 *
 * {@see PathReachability} can tell that drive `Z:` is invisible here. It cannot tell
 * whether that is because `Z:` is a NAS share the app could reach under its real name, or
 * because `Z:` is a virtual drive that exists nowhere outside one login session. Those two
 * need opposite advice, and the difference is not observable from the filesystem, where
 * the drive is equally absent either way. It is observable in the registry: Windows
 * records a genuine network mapping under `Network\<letter>` in the mapping user's hive,
 * and a user-mode filesystem driver does not appear there at all.
 *
 * Measured on a Windows host on 2026-08-16, where `T:` is a mapped SMB drive and `Z:` and
 * `H:` are RaiDrive on CBFS Connect v24:
 *
 * | Query                          | Result |
 * |--------------------------------|--------|
 * | `HKCU\Network\T`               | `RemotePath = \\192.168.1.4\downloads`, `ProviderName = Microsoft Windows Network` |
 * | `HKCU\Network\Z`               | absent: `ERROR: The system was unable to find …`, exit 1 |
 * | `HKU\<user SID>\Network\T`     | identical to the `HKCU` answer |
 *
 * No registry entry is therefore an answer rather than a failure to look one up. It says
 * the letter cannot be rewritten into anything, so the caller must stop offering UNC and
 * start talking about how the app is run. `net use` reports both kinds identically and is
 * localized besides, which is why it is not the source here.
 *
 * `HKCU` is the hive of whoever is asking, which under the service is LocalSystem or a
 * dedicated service account, whose hive holds none of the interactive user's drives. That
 * is the same session boundary that caused the original problem. The mapping user's hive
 * is loaded while they are logged on and readable at `HKU\<their SID>`, so the service can
 * read the mapping it cannot use. An unreadable hive is silence and never an error,
 * because a low-privilege service account may be refused and the honest answer then is the
 * same as no mapping, which the caller already handles.
 *
 * Hives that cannot hold a person's drive mapping are skipped by name rather than queried
 * and discarded: `.DEFAULT`, the three service SIDs, and the `_Classes` companions, which
 * carry COM registration and no `Network` subkey. The list denies rather than allows, so
 * an account shape this code has not seen, such as an Entra ID `S-1-12-1-…`, is queried
 * rather than ignored.
 *
 * `reg.exe query` measured at 7.7 ms per call and the `HKU` enumeration at 6.0 ms, over 20
 * iterations with an argv `proc_open` on a Windows host. Every caller reaches here only
 * for a path it has already found unopenable, so a healthy install spawns nothing and a
 * broken one pays a few tens of milliseconds against a save or a boot warning it was going
 * to emit anyway. That budget is why the process is spawned inline rather than cached, and
 * a cache would answer from a session that has since changed its mappings.
 *
 * The command is an argv list handed to `proc_open()` unrendered, so `cmd.exe` is never
 * involved. {@see \App\Core\Process\CommandLine} says why that matters even here, where
 * the only argument this class interpolates is one validated drive letter.
 *
 * @see MappedDrive the answer
 * @see PathReachability the caller that turns it into a sentence
 */
final class DriveLetterResolver
{
    /**
     * Registry hives that exist on every Windows box and can never hold a person's drive
     * mapping. `.DEFAULT` is the profile template, and `S-1-5-18`, `S-1-5-19` and
     * `S-1-5-20` are LocalSystem, LocalService and NetworkService. `S-1-5-18` is skipped in
     * the enumeration, because a service running as LocalSystem already queried it as
     * `HKCU`.
     */
    private const array NON_USER_HIVES = ['.DEFAULT', 'S-1-5-18', 'S-1-5-19', 'S-1-5-20'];

    private function __construct() {}

    /**
     * What the drive letter in `$path` maps to, or null when it maps to nothing this
     * machine has recorded, which includes every non-Windows host and every path that
     * does not start with a drive letter.
     *
     * It reads the real registry and the real platform. The rule is {@see describe()}.
     */
    public static function forPath(string $path): ?MappedDrive
    {
        return self::describe(
            $path,
            static fn(string $key): ?string => self::queryRegistry($key),
            HostPlatform::current()->isWindows(),
        );
    }

    /**
     * The rule, over a supplied registry.
     *
     * It is separate from {@see forPath()} for the reason
     * {@see PathReachability::describe()} is: the states that matter cannot be arranged from
     * inside PHPUnit. A test on the development host would freeze its drive mappings, and
     * the case that matters most, a service reading another user's hive because its own has
     * no mappings, is one a developer's shell cannot enter. Here the registry is an
     * argument.
     *
     * @param \Closure(string): ?string $queryRegistry Raw `reg.exe query` output for a key,
     *        or null when the key is absent or unreadable. Both mean "no answer here".
     * @param bool $windowsHost Whether this process runs on Windows.
     */
    public static function describe(string $path, \Closure $queryRegistry, bool $windowsHost): ?MappedDrive
    {
        if (!$windowsHost) {
            return null;
        }

        $letter = self::letterOf($path);
        if ($letter === '') {
            return null;
        }

        // The asking process's own hive first. On a host running interactively that is the
        // user who made the mapping, and it answers in one call.
        $mapping = self::readMapping($queryRegistry, 'HKCU\\Network\\' . $letter, $letter);
        if ($mapping !== null) {
            return $mapping;
        }

        foreach (self::loadedUserHives($queryRegistry) as $sid) {
            $mapping = self::readMapping($queryRegistry, 'HKU\\' . $sid . '\\Network\\' . $letter, $letter);
            if ($mapping !== null) {
                return $mapping;
            }
        }

        return null;
    }

    /**
     * The drive letter `$path` starts with, uppercased and without its colon (`Z`), or
     * `''` when it does not start with one.
     *
     * It matches {@see PathReachability::describe()}'s pattern, because the two classes must
     * agree on what counts as a drive-letter path or one will explain a path the other
     * refuses to resolve.
     */
    private static function letterOf(string $path): string
    {
        if (preg_match('#^([A-Za-z]):(?:/|$)#', PathNormalizer::normalize($path), $drive) !== 1) {
            return '';
        }

        return strtoupper($drive[1]);
    }

    /**
     * One key's `RemotePath`, as a {@see MappedDrive}, or null when the key is absent or
     * holds no usable remote path.
     *
     * @param \Closure(string): ?string $queryRegistry
     */
    private static function readMapping(\Closure $queryRegistry, string $key, string $letter): ?MappedDrive
    {
        $output = $queryRegistry($key);
        if ($output === null) {
            return null;
        }

        $remotePath = self::value($output, 'RemotePath');
        if ($remotePath === '') {
            return null;
        }

        return new MappedDrive($letter . ':', $remotePath, self::value($output, 'ProviderName'));
    }

    /**
     * A named value out of `reg.exe query` output, or `''` when it is not there.
     *
     * The format is `<4 spaces><name><4 spaces><type><4 spaces><value>`, and the value may
     * contain spaces, as `Microsoft Windows Network` does, so the split is capped at three
     * fields and the remainder is taken whole. Anything that is not a value line, including
     * the key header and the `ERROR:` text, fails to produce three fields and is skipped.
     */
    private static function value(string $output, string $name): string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $fields = preg_split('/\s{4,}/', trim($line), 3);
            if ($fields === false || count($fields) !== 3) {
                continue;
            }
            if (strcasecmp($fields[0], $name) === 0) {
                return trim($fields[2]);
            }
        }

        return '';
    }

    /**
     * The SIDs of loaded hives that could belong to a person, in registry order.
     *
     * @param \Closure(string): ?string $queryRegistry
     * @return list<string>
     */
    private static function loadedUserHives(\Closure $queryRegistry): array
    {
        $output = $queryRegistry('HKU');
        if ($output === null) {
            return [];
        }

        $sids = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            $separator = strrpos($line, '\\');
            if (!str_starts_with($line, 'HKEY_USERS\\') || $separator === false) {
                continue;
            }

            $sid = substr($line, $separator + 1);
            if ($sid === '' || str_ends_with($sid, '_Classes') || in_array($sid, self::NON_USER_HIVES, true)) {
                continue;
            }

            $sids[] = $sid;
        }

        return $sids;
    }

    /**
     * `reg.exe query <key>`, or null when the key is absent or the command could not run.
     *
     * A non-zero exit is the ordinary answer for no such key, measured as exit 1 with
     * `ERROR: The system was unable to find the specified registry key or value.`, and it
     * is not something to report. This class is a best-effort enrichment of a message that
     * is complete without it.
     *
     * The read runs to EOF with no wall-clock timeout. On Windows
     * `stream_set_blocking($pipe, false)` is a documented no-op for `proc_open()` pipes, so
     * a poll loop with a deadline could never fire: the first read parks until the child
     * writes, and the deadline is examined afterwards. Timeout machinery that cannot work
     * on the one platform this class runs on is worse than none, because it reads as a
     * guarantee. `reg.exe query` on a local hive touches no network and waits on no input.
     * A child that can hang must redirect to a file instead, which is the only shape a
     * deadline can supervise and is what {@see CommandRunner::runWithTimeout()} does on this
     * platform.
     *
     * stdout is read to EOF before stderr, which deadlocks a child that fills the stderr
     * pipe first. reg.exe writes one line there at most, so this read cannot.
     */
    private static function queryRegistry(string $key): ?string
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        // The argv form means no cmd.exe, so nothing in $key can be expanded or injected.
        // $key is assembled from a validated letter and a SID matched out of reg.exe's own
        // output, and the guarantee does not rest on that.
        $process = @proc_open(
            ['reg.exe', 'query', $key],
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        // Drained before closing so the child is never left writing into a full pipe.
        // Discarded: the only thing reg.exe puts on stderr is the not-found text, which
        // the exit code already says.
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return proc_close($process) === 0 ? $output : null;
    }
}
