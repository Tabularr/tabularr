<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\AppVersion;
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
 * can write it as one indivisible individually prefixed block. The lines are short paragraphs
 * that a reader wraps at its own width, with an empty line between two paragraphs, a line that
 * starts with `- ` for each way out, and a line indented by four spaces for a path or a command,
 * which the desktop window's start screen shows as a list and in a monospace font, and which a log
 * or a notification shows as plain text that reads the same. Every worker thread logs into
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
        // One program usually holds a port on two addresses, IPv4 and IPv6, and is named once.
        $holders = array_values(array_unique(array_map(
            static fn(PortListener $listener): string => $listener->program(),
            $listeners,
        )));
        $first = match (true) {
            $ownCopy => sprintf('Another copy of %s is using port %d, so this one cannot start', AppVersion::NAME, $port),
            count($holders) > 1 => sprintf('Other programs are using port %d, so Tabularr cannot start', $port),
            default => sprintf('Another program is using port %d, so Tabularr cannot start', $port),
        };
        // Each program stands on a line of its own, as the path and the command below do, because a
        // program is named by its full path, which a reader would otherwise see broken mid-sentence.
        $lines = $holders === []
            ? [$first . '.']
            : [$first . ':', ...array_map(static fn(string $holder): string => '    ' . $holder, $holders)];
        foreach ($listeners as $listener) {
            if (strcasecmp($listener->processName, 'wslrelay.exe') === 0) {
                array_push(
                    $lines,
                    '',
                    'wslrelay.exe passes the port in from WSL, so a server inside a WSL distribution'
                    . ' or Docker Desktop holds it. Stop that server, or give it another port.',
                );
                break;
            }
        }
        // Each way out is one item of one list, so a choice is said once.
        $lines[] = '';
        if ($ownCopy) {
            array_push($lines, 'To start this one, do one of these:', '- Open that copy instead of this one.', '- Stop that copy.');
        } else {
            array_push($lines, 'To start Tabularr, do one of these:', match (count($holders)) {
                0 => '- Close the program that uses the port.',
                1 => '- Close that program.',
                default => '- Close those programs.',
            });
        }
        array_push($lines, ...$role->remedies($configPath, $port));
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
