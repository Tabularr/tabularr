<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use App\Core\Process\CommandLine;
use App\Core\Process\ExecutableSearch;
use App\Core\Utils\ProcessUtils;

/**
 * Runs a short diagnostic command and returns its stdout.
 *
 * {@see \App\Core\Process\CommandRunner} is the right class everywhere a container exists.
 * This one serves the {@see PortListenerTable} implementations, whose only caller is
 * `bin/check-port.php`, and {@see \App\Config\Deployment\MercureModuleProbe}, whose only
 * caller is `bin/render-caddyfile.php`. Both are boot-free entry points that run before the
 * app can start, under `frankenphp php-cli` on a machine that has no php.ini yet, under the
 * constraints `bin/provision.php` runs with. CommandRunner needs a `LoggerInterface` and a
 * `ToolAvailability`, which means a built container, and that is what is unavailable at that
 * moment.
 *
 * The scope is therefore small: a fixed command with fixed arguments, run to completion or
 * to a time limit, with its output read once. {@see HostResources} and
 * {@see \App\Core\Platform\WindowsVersion} use it for the same reason, because
 * {@see \App\Config\Config} asks for the machine's memory before the container is built, and
 * both ask under a time limit, because a page waits on them. Anything that needs environment
 * forwarding, redaction, or a tool-availability pre-flight belongs in CommandRunner.
 *
 * The shape avoids three Windows traps. stderr goes to the null device rather than a second
 * pipe, because `stream_set_blocking(false)` is a no-op on Windows `proc_open` pipes, so a
 * parent that blocks reading stdout while the child fills a 4 KB stderr buffer deadlocks with
 * no way to poll out of it, and one pipe cannot deadlock. It passes argv rather than a
 * command string, because `proc_open()`'s array form bypasses `cmd.exe` and {@see
 * CommandLine} says what the string form destroys. Under a time limit its output goes to a
 * file, which the reader reads once the command exits, because a Windows pipe cannot be waited
 * on with a timeout and a socket's end is a reset that throws away what was not read yet. On Linux and
 * macOS the command starts with the descriptors it inherited past 2 closed, as CommandRunner's
 * do, or `ss` and `lsof` would list themselves among the holders of a socket the caller has open.
 *
 * The class is not final, for one reason: it is the seam where the host's answer enters
 * {@see PortListenerTable}, and both implementations have to be provable against captured
 * output on a machine that cannot produce the other's, because a Windows box has no `ss` and
 * a Linux box no `netstat -ano`. Substituting the reader is how both parsers get tested
 * everywhere rather than each on half the machines.
 */
class CommandOutputReader
{
    /**
     * Runs the command and returns everything it wrote to stdout.
     *
     * A non-zero exit is a failure and the output is discarded. These commands report a
     * failed enumeration that way, and a half-answer parsed as a full one would report the
     * port as free on a box where the check was denied. An exit in `$emptyExitCodes` that
     * wrote nothing is an empty answer, for `lsof`, which exits 1 when nothing matched.
     *
     * A command given `$limitSeconds` that has not exited by then is ended and is a failure
     * that names the limit, so a page that waits on it is never held past PHP's own time limit.
     * Without one, the reader waits for the command for as long as it runs.
     *
     * @param list<int> $emptyExitCodes
     * @return Result<string>
     */
    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $windows = HostPlatform::current()->isWindows();
        $nullDevice = $windows ? 'NUL' : '/dev/null';
        // Under a time limit on Windows the output goes to a file, because a pipe there cannot be
        // waited on with a timeout, and the end of a socket's output is a reset, which throws away
        // what the reader has not read yet, so a reader that falls behind on a busy computer would
        // take the output cut short for the whole answer.
        $outputFile = $limitSeconds !== null && $windows ? self::outputFile() : null;
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => $outputFile !== null ? ['file', $outputFile, 'w'] : ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];

        $pipes = [];
        $argv = $windows ? $command->argv() : ProcessUtils::argvWithFdCleanup($command->argv());
        $process = @proc_open($argv, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            if ($outputFile !== null) {
                @unlink($outputFile);
            }

            return Result::commandFailure(sprintf('Could not start "%s".', $command->render()));
        }

        if ($limitSeconds === null) {
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            // proc_close() blocks until the child exits, which is wanted here and is safe
            // because the single pipe is already drained to EOF.
            $exitCode = proc_close($process);
        } else {
            $finished = $outputFile !== null
                ? self::waitForFile($process, $outputFile, $limitSeconds)
                : self::waitWithin($process, $pipes[1], $limitSeconds);
            if ($finished === null) {
                return Result::commandFailure(sprintf('"%s" did not finish within %s seconds, so it was stopped.', $command->render(), self::seconds($limitSeconds)));
            }
            [$output, $exitCode] = $finished;
        }

        // The shell that closes descriptors exits 127 or 126 when it cannot start the command.
        if (!$windows && ($exitCode === 127 || $exitCode === 126)) {
            $reason = (new ExecutableSearch())->whyNotExecutable($command->program());
            if ($reason !== null) {
                return Result::commandFailure(sprintf('Could not start "%s". %s', $command->render(), $reason));
            }
        }
        if ($exitCode !== 0 && in_array($exitCode, $emptyExitCodes, true) && ($output === '' || $output === false)) {
            return Result::successWithString('');
        }
        if ($exitCode !== 0) {
            return Result::commandFailure(sprintf('"%s" exited with status %d.', $command->render(), $exitCode));
        }

        return Result::successWithString(is_string($output) ? $output : '');
    }

    /**
     * Reads the command's output as it comes, until the output ends and the command exits,
     * and returns both, or ends the command and returns null when the limit passes first.
     *
     * The output is read while the command runs, because a command that prints more than a
     * pipe holds waits for a reader before it can exit, as `reg query` does with its 12 KB.
     *
     * @param resource $process From `proc_open()`.
     * @param resource $output The command's stdout.
     * @return array{string, int}|null
     */
    private static function waitWithin($process, $output, float $limitSeconds): ?array
    {
        $deadline = hrtime(true) + (int) ($limitSeconds * 1e9);
        stream_set_blocking($output, false);
        $text = '';
        $ended = false;
        while (!$ended && ($left = $deadline - hrtime(true)) > 0) {
            $read = [$output];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, intdiv($left, 1_000_000_000), intdiv($left % 1_000_000_000, 1000));
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = @fread($output, 65536);
            if ($chunk === false || ($chunk === '' && feof($output))) {
                $ended = true;
                continue;
            }
            $text .= $chunk;
        }

        // A command closes its output as it exits, so once the output has ended this waits
        // for the exit only a moment, but never past the limit.
        while ($ended) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                fclose($output);
                proc_close($process);

                return [$text, $status['exitcode']];
            }
            if (hrtime(true) >= $deadline) {
                break;
            }
            usleep(5_000);
        }

        AbandonedChildren::end($process, 9, $output);
        if (is_resource($output)) {
            fclose($output);
        }

        return null;
    }

    /**
     * Waits for a command that writes its output to `$file` to exit, and returns the file's
     * contents and the exit status, or ends the command and returns null when the limit passes
     * first. The file is removed either way, unless an ended command still holds it.
     *
     * @param resource $process From `proc_open()`.
     * @return array{string, int}|null
     */
    private static function waitForFile($process, string $file, float $limitSeconds): ?array
    {
        $deadline = hrtime(true) + (int) ($limitSeconds * 1e9);
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);
                $text = @file_get_contents($file);
                @unlink($file);

                return [is_string($text) ? $text : '', $status['exitcode']];
            }
            if (hrtime(true) >= $deadline) {
                break;
            }
            usleep(5_000);
        }

        AbandonedChildren::end($process, 9);
        @unlink($file);

        return null;
    }

    /** A new file name in the temporary folder for one command's output. */
    private static function outputFile(): string
    {
        return rtrim(sys_get_temp_dir(), '\/') . DIRECTORY_SEPARATOR . 'tabularr-command-' . bin2hex(random_bytes(8)) . '.out';
    }

    /** A number of seconds as a sentence writes it, such as "5" or "0.5". */
    private static function seconds(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.3f', $seconds), '0'), '.');
    }
}
