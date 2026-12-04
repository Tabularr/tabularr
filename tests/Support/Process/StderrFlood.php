<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Assert;

/**
 * A child that fills stderr before it writes stdout, and the means to run a call site
 * against it without letting a deadlock hang the suite.
 *
 * A parent that reads stdout to EOF and only then stderr deadlocks against this child. The
 * child blocks on a stderr write once the pipe buffer is full, 4 KB on Windows and 64 KB on
 * Linux, and the parent blocks waiting for stdout to close. Two megabytes clears both.
 *
 * A call site builds its own command, so the child reaches it in one of two ways. A site
 * that runs a PHP script gets the flood through {@see asPhpPrepend()}: every PHP child the
 * site starts runs the flood first and exits before its real script is read. A site that
 * runs a configurable tool gets it through {@see asExecutable()}, a wrapper named as that
 * tool's path. Neither needs a seam in the code under test.
 *
 * {@see supervise()} runs the site itself in a separate PHP process under a deadline, so a
 * deadlock ends in a failed assertion rather than a suite that never returns.
 */
final class StderrFlood
{
    /** One stderr line, newline included. Tilde appears in nothing a call site prints. */
    public const string STDERR_LINE = "~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~\n";

    /** 32768 lines of 64 bytes, which is 2 MB. */
    public const int STDERR_LINES = 32768;

    /** The seconds a supervised site gets before it is counted as deadlocked. */
    public const int DEADLINE_SECONDS = 30;

    /** How many tildes the whole flood carries. */
    public static function tildeCount(): int
    {
        return self::STDERR_LINES * (strlen(self::STDERR_LINE) - 1);
    }

    /**
     * Writes the flood script into $directory and returns its path.
     *
     * The script touches $directory/flood-ran first, so a test can tell a site that never
     * reached the child from one that read it.
     */
    public static function script(string $directory, string $stdout): string
    {
        $path = $directory . '/flood.php';
        file_put_contents($path, '<?php' . "\n"
            . 'touch(' . var_export(self::ranMarker($directory), true) . ');' . "\n"
            . 'fwrite(STDERR, str_repeat(' . var_export(self::STDERR_LINE, true) . ', ' . self::STDERR_LINES . '));' . "\n"
            . 'fwrite(STDOUT, ' . var_export($stdout, true) . ');' . "\n"
            . 'exit(0);' . "\n");

        return $path;
    }

    /** The file the flood script touches when it starts. */
    public static function ranMarker(string $directory): string
    {
        return $directory . '/flood-ran';
    }

    /**
     * Writes an ini directory that prepends $script to every PHP script, and returns the
     * directory for `PHP_INI_SCAN_DIR`.
     *
     * `auto_prepend_file` applies to a script file and not to `php -r`, which is what a
     * call site running `bin/*.php` needs and why the supervisor itself is unaffected.
     */
    public static function asPhpPrepend(string $directory, string $script): string
    {
        $iniDirectory = $directory . '/ini';
        if (!is_dir($iniDirectory)) {
            mkdir($iniDirectory, 0777, true);
        }
        file_put_contents($iniDirectory . '/flood.ini', 'auto_prepend_file="' . $script . '"' . "\n");

        return $iniDirectory;
    }

    /**
     * Writes a program that runs $script whatever arguments it is given, and returns its
     * path.
     *
     * Windows gets a `.cmd`, which `CreateProcess` runs through `cmd.exe` even with
     * `bypass_shell`. POSIX gets an executable `sh` script.
     */
    public static function asExecutable(string $directory, string $script): string
    {
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script)->render();
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $directory . '/flood.cmd';
            file_put_contents($path, '@' . $command . "\r\n");

            return $path;
        }

        $path = $directory . '/flood.sh';
        file_put_contents($path, "#!/bin/sh\nexec " . $command . "\n");
        chmod($path, 0755);

        return $path;
    }

    /**
     * Runs $body in a fresh PHP process with the autoloader loaded and returns what it
     * reported.
     *
     * $body reports by assigning an array to `$report`. The array travels through a file
     * rather than stdout, because a site under test may print and the process's startup
     * notices share its streams.
     *
     * @return array<mixed>
     */
    public static function supervise(CommandRunner $supervisor, string $directory, string $body): array
    {
        $reportPath = $directory . '/report.json';
        $harness = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $report = null; ' . $body
            . ' file_put_contents(' . var_export($reportPath, true) . ', json_encode($report));';

        $result = $supervisor->runWithTimeout(
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $harness),
            self::DEADLINE_SECONDS,
        );

        Assert::assertTrue(
            $result->isSuccess(),
            'the site must return rather than deadlock: ' . $result->getMessage() . "\n" . substr($supervisor->output(), 0, 2000),
        );
        Assert::assertFileExists($reportPath, 'the harness wrote no report');
        $report = json_decode((string) file_get_contents($reportPath), true);
        Assert::assertIsArray($report, 'the report is not a JSON object');

        return $report;
    }
}
