<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every PHP file Tabularr ships compiles on the running PHP without a deprecation, warning or error.
 *
 * PHP raises some deprecations while it compiles a file, such as one for a name a new version
 * reserves, so they show only when the file is first loaded. In the FrankenPHP worker that is
 * the first request that needs the file, and in a script under bin/ it is the run that reaches
 * it, so a suite that never loads the file never sees them. This test compiles each file with
 * `php -l` on the PHP that runs the suite, which finds them before a user does when the bundled
 * runtime moves to a new PHP version.
 */
final class CompileDiagnosticsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * The folders whose PHP files ship or run beside the app. deploy/ holds the scripts the
     * packages run on the bundled PHP, and examples/ the script task a person copies.
     */
    private const array FOLDERS = ['src', 'bin', 'web', 'tools', 'deploy', 'examples'];

    /** The folders under tools/ that hold no PHP of Tabularr's own. */
    private const array SKIPPED = ['tools/lint/node_modules', 'tools/node_modules'];

    /** The tree holds about 5,600 such files, so a shorter list means the walk is not reading it. */
    private const int FILE_FLOOR = 4000;

    /** How many files one `php -l` compiles, so the run starts a few dozen processes and not thousands. */
    private const int BATCH = 150;

    /** How many `php -l` processes run at once. */
    private const int PARALLEL = 4;

    public function testEveryShippedPhpFileCompilesWithoutADiagnostic(): void
    {
        $files = $this->phpFiles();
        self::assertGreaterThan(self::FILE_FLOOR, count($files), 'The walk reads the tree.');

        $offenders = [];
        foreach (array_chunk(array_chunk($files, self::BATCH), self::PARALLEL) as $round) {
            foreach ($this->lintAll($round) as $line) {
                $offenders[] = $line;
            }
        }

        self::assertSame([], $offenders, 'These lines are what PHP ' . PHP_VERSION . ' printed while it compiled the files:');
    }

    /**
     * The scripts the packages run on the bundled PHP are compiled too, such as the container's
     * healthcheck, the status notice run-app.sh starts, and the script task a person copies from
     * the examples, because they meet a new PHP version on the same day as the app does.
     */
    public function testTheScriptsThePackagesRunAreCompiledToo(): void
    {
        $files = $this->phpFiles();
        $root = str_replace('\\', '/', (string) realpath(self::REPO_ROOT));

        foreach (['deploy/notify-status.php', 'deploy/docker/healthcheck.php', 'deploy/check-runtime-extensions.php', 'examples/script-tasks/FindSampleFiles.php'] as $script) {
            self::assertContains($root . '/' . $script, $files, $script . ' is not compiled by the check.');
        }
    }

    /**
     * A file that raises a compile-time deprecation is reported, so the check is not blind to what it looks for.
     */
    public function testACompileTimeDeprecationIsReported(): void
    {
        $file = $this->createTemporaryDirectory('compile-diagnostic') . '/probe.php';
        // The class constant named "namespace" is deprecated while PHP 8.6 compiles the file, and
        // the parameter declared twice is refused by every version, so the probe finds something
        // to report on PHP 8.5 too.
        $source = "<?php\nfinal class Probe { public const string NAMESPACE = 'x'; }\nfunction probe(\$a, \$a) {}\n";
        self::assertNotFalse(file_put_contents($file, $source));

        self::assertNotSame([], $this->lintAll([[$file]]));
    }

    /** @return list<string> every PHP file under the folders, as a path the shell can pass */
    private function phpFiles(): array
    {
        $root = realpath(self::REPO_ROOT);
        self::assertIsString($root);
        $skipped = array_map(static fn(string $folder): string => str_replace('\\', '/', $root . '/' . $folder . '/'), self::SKIPPED);

        $files = [];
        foreach (self::FOLDERS as $folder) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $entry) {
                if (!$entry instanceof \SplFileInfo || !$entry->isFile() || $entry->getExtension() !== 'php') {
                    continue;
                }
                $path = str_replace('\\', '/', $entry->getPathname());
                foreach ($skipped as $prefix) {
                    if (str_starts_with($path, $prefix)) {
                        continue 2;
                    }
                }
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Compiles each batch in its own process, all at once, and keeps every line that is not a clean answer.
     *
     * @param list<list<string>> $batches
     * @return list<string>
     */
    private function lintAll(array $batches): array
    {
        $running = [];
        foreach ($batches as $batch) {
            $command = array_merge(
                [PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-l'],
                $batch,
            );
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $running[] = [$process, $pipes[1], $pipes[2]];
        }

        $offenders = [];
        foreach ($running as [$process, $out, $err]) {
            // display_errors sends every diagnostic to the output, so the error stream stays
            // nearly empty and reading it second cannot block the process.
            $text = stream_get_contents($out) . "
" . stream_get_contents($err);
            fclose($out);
            fclose($err);
            proc_close($process);
            foreach (preg_split('/\R/', (string) $text) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, 'No syntax errors detected in ')) {
                    $offenders[] = $line;
                }
            }
        }

        return $offenders;
    }
}
