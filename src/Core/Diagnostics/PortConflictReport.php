<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\AppVersion;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;

/**
 * Turns a port clash into the block of text a user reads.
 *
 * It is its own class because the message is the feature. A bind failure reports itself
 * already: `frankenphp` exits 1 with
 * `listen tcp :7676: Only one usage of each socket address ... is normally permitted`, the
 * supervisor says the server exited on its own with status 1, WinSW restarts it, and the
 * service settles on Stopped. Everything behaves correctly and the user learns nothing. The
 * lines below name the port, name what is holding it and say what to do, and a test pins
 * them, because a diagnostic that drifts is worse than none.
 *
 * It renders a list of lines rather than one string, so {@see \App\Core\Logging\BootError}
 * can write it as one indivisible individually prefixed block. Every worker thread logs into
 * the same file, and a per-line append lets another thread's line land in the middle of the
 * box.
 */
final class PortConflictReport
{
    /**
     * The whole message for one clashing port.
     *
     * A holder is another copy of Tabularr only when its program runs from $appRoot, the program
     * folder of the Tabularr that asks, because any program can be called frankenphp. A holder whose
     * path the system did not say is named by its name and never called a copy.
     *
     * @param list<PortListener> $listeners Non-empty, because there is no report without a holder.
     * @return list<string>
     */
    public function lines(
        int $port,
        PortRole $role,
        array $listeners,
        string $configPath,
        string $appRoot = '',
    ): array {
        $ownCopy = $listeners !== [] && array_all($listeners, static fn(PortListener $listener): bool => self::runsFrom($listener->path, $appRoot));
        $lines = [$ownCopy
            ? sprintf('Another copy of %s is using port %d, so this one cannot start.', AppVersion::NAME, $port)
            : sprintf('Another program is using port %d, so Tabularr cannot start.', $port)];

        // One program usually holds a port on two addresses, IPv4 and IPv6, and is named once.
        $holders = array_values(array_unique(array_map(
            static fn(PortListener $listener): string => $listener->program(),
            $listeners,
        )));
        if ($holders !== []) {
            $lines[] = sprintf('  %s %s.', count($holders) === 1 ? 'It is' : 'They are', ListWords::joined($holders));
        }

        if ($ownCopy) {
            $lines[] = '  Open that copy, or stop it before you start this one.';
        }

        foreach ($listeners as $listener) {
            if (strcasecmp($listener->processName, 'wslrelay.exe') === 0) {
                $lines[] = '  wslrelay.exe passes the port in from WSL, so a server inside a WSL distribution'
                    . ' or Docker Desktop holds it. Stop that server, or give it another port.';
                break;
            }
        }

        foreach ($role->remedies($configPath, $port) as $remedy) {
            $lines[] = '  ' . $remedy;
        }

        return $lines;
    }

    /**
     * Whether the program at $path runs from the folder $root. A Windows path is compared without
     * the case of its ASCII letters, as Windows compares a program folder's usual name, and any
     * other path with its case. Only ASCII is folded, because bin/check-port.php runs without
     * mbstring.
     */
    private static function runsFrom(string $path, string $root): bool
    {
        if ($path === '' || PathNormalizer::isBlank($root)) {
            return false;
        }
        $folder = PathNormalizer::stripTrailingSlash(PathNormalizer::toUnix($root)) . '/';
        $program = PathNormalizer::toUnix($path);
        if (PathNormalizer::isWindowsPath($folder)) {
            return str_starts_with(strtolower($program), strtolower($folder));
        }

        return str_starts_with($program, $folder);
    }

    /**
     * The message for a port whose state could not be determined.
     *
     * It is reported rather than assumed either way, because an unanswerable question must
     * not read as a free port. That is the failure mode that lets this check stop working
     * unnoticed. See `docs/CODING_STANDARDS.md`, "A gate that scans nothing reports clean".
     *
     * @return list<string>
     */
    public function unknownLines(int $port, string $reason): array
    {
        return [
            sprintf(
                'Tabularr could not check whether port %d is free (%s), so it starts without the check. If it does not stay running, another program may be using the port.',
                $port,
                rtrim($reason, '. '),
            ),
        ];
    }
}
