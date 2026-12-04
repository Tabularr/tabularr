<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;

/**
 * Sends what a media tool writes to the browser while it runs, and ends the tool when the browser
 * leaves, when nothing comes for {@see SettingsRegistry::TOOL_STREAM_IDLE_SECONDS}, or past a
 * byte limit.
 *
 * Off Windows the output is a non-blocking pipe. On Windows a pipe cannot be read without
 * waiting, so output with a byte limit goes to a file that is read as it grows. Output without
 * one, a whole film, stays on a pipe there, where a tool that writes nothing holds the request.
 *
 * A filter, when given, takes each piece the tool writes and gives back what is sent in its place,
 * so a filter that keeps state across pieces can change the stream's layout as it passes. The byte
 * limit counts what the tool wrote.
 */
final class ToolStream
{
    private function __construct() {}

    /** @param ?\Closure(string): string $filter */
    public static function send(CommandLine $command, ?int $maxBytes, ?\Closure $filter = null): void
    {
        // The browser leaving must not end the script before the tool is ended.
        ignore_user_abort(true);
        if (!HostPlatform::current()->isWindows()) {
            self::sendPipe(ProcessUtils::mediaToolArgv($command->spawnArgv(false)), $maxBytes, '/dev/null', $filter);
        } elseif ($maxBytes === null) {
            self::sendPipe($command->spawnArgv(true), null, 'NUL', $filter);
        } else {
            self::sendFile($command->spawnArgv(true), $maxBytes, $filter);
        }
    }

    /**
     * @param non-empty-list<string> $argv
     * @param ?\Closure(string): string $filter
     */
    private static function sendPipe(array $argv, ?int $maxBytes, string $nullDevice, ?\Closure $filter): void
    {
        // The UTF-8 locale, which a tool needs for the reason CommandRunner::inheritedEnvironment() gives.
        $process = @proc_open($argv, [['file', $nullDevice, 'r'], ['pipe', 'w'], ['file', $nullDevice, 'w']], $pipes, null, CommandRunner::inheritedEnvironment(), ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return;
        }
        $pipe = $pipes[1];
        // It fails on Windows and leaves the pipe blocking, as the class says.
        stream_set_blocking($pipe, false);
        $sent = 0;
        $lastByteAt = hrtime(true);
        while (!feof($pipe) && !connection_aborted() && ($maxBytes === null || $sent < $maxBytes)) {
            $chunk = fread($pipe, 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                $sent += strlen($chunk);
                self::write($chunk, $filter);
                $lastByteAt = hrtime(true);
                continue;
            }
            if (hrtime(true) - $lastByteAt > SettingsRegistry::TOOL_STREAM_IDLE_SECONDS * 1_000_000_000) {
                break;
            }
            $readable = [$pipe];
            $write = null;
            $except = null;
            @stream_select($readable, $write, $except, 1);
        }
        @fclose($pipe);
        self::end($process);
    }

    /**
     * @param non-empty-list<string> $argv
     * @param ?\Closure(string): string $filter
     */
    private static function sendFile(array $argv, int $maxBytes, ?\Closure $filter): void
    {
        $output = @tmpfile();
        if ($output === false) {
            return;
        }
        $process = @proc_open($argv, [['file', 'NUL', 'r'], $output, ['file', 'NUL', 'w']], $pipes, null, CommandRunner::inheritedEnvironment(), ['bypass_shell' => true]);
        if (!is_resource($process)) {
            fclose($output);

            return;
        }
        // A handle of its own, because the tool's writes move the position of the one it was given.
        $file = @fopen(stream_get_meta_data($output)['uri'] ?? '', 'rb');
        $sent = 0;
        $lastByteAt = hrtime(true);
        while ($file !== false && !connection_aborted() && $sent < $maxBytes) {
            // Asked before the read, so a tool that ends after it is read once more.
            $running = proc_get_status($process)['running'];
            $chunk = (string) fread($file, 65536);
            if ($chunk !== '') {
                $sent += strlen($chunk);
                self::write($chunk, $filter);
                $lastByteAt = hrtime(true);
                continue;
            }
            if (!$running || hrtime(true) - $lastByteAt > SettingsRegistry::TOOL_STREAM_IDLE_SECONDS * 1_000_000_000) {
                break;
            }
            usleep(20000);
        }
        if ($file !== false) {
            fclose($file);
        }
        self::end($process);
        // Its close deletes the file.
        fclose($output);
    }

    /** @param ?\Closure(string): string $filter */
    private static function write(string $chunk, ?\Closure $filter): void
    {
        if ($filter !== null) {
            $chunk = $filter($chunk);
            if ($chunk === '') {
                return;
            }
        }
        echo $chunk;
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }

    /**
     * Ends a tool still running. Without it the close waits for a tool nobody reads any more.
     *
     * @param resource $process
     */
    private static function end($process): void
    {
        $status = proc_get_status($process);
        if ($status['running']) {
            if (HostPlatform::current()->isWindows()) {
                WindowsProcessTree::terminate($status['pid']);
            }
            @proc_terminate($process, 9);
        }
        @proc_close($process);
    }
}
