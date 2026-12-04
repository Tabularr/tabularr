<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs the data root's ownership walk of `deploy/docker/entrypoint.sh` with a temporary folder it
 * cannot write, which a container started with a read-only root and no `/tmp` mount has.
 *
 * The walk lists what it gives over in a temporary file. Every other failure of the entrypoint
 * ends with a FATAL line that says why and the status of a refused start, and
 * `deploy/linux/verify-install.sh` reads that line, so a temporary file that cannot be made has to
 * end the same way rather than with `set -e`'s bare status 1. The walk is run alone, with the
 * functions it calls copied from the entrypoint, because the entrypoint reaches it only as root.
 */
final class ContainerEntrypointTemporaryFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The functions the walk calls, which the harness copies from the entrypoint by name. */
    private const array FUNCTIONS = [
        'log', 'refuse_start', 'fatal', 'decode_mount', 'escape_glob', 'is_mount_point', 'mounts_under',
        'take_ownership_of_the_data_root',
    ];

    /** The settings the walk reads, which the harness copies from the entrypoint by name. */
    private const array SETTINGS = ['KNOWN_DATA_ROOT_CHILDREN', 'UNKNOWN_CHILD_CAP', 'DATA_ROOT_ENTRY_CAP', 'EXIT_REFUSED'];

    public function testATemporaryFileThatCannotBeMadeEndsWithAFatalLineThatSaysWhy(): void
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/docker/entrypoint.sh with.');
        }
        $root = $this->createTemporaryDirectory('container-entrypoint-tmp');
        mkdir($root . '/data/logs', 0o777, true);
        // A file where the temporary folder should be, so mktemp cannot make anything in it.
        file_put_contents($root . '/not-a-folder', '');

        // A script file rather than `bash -c`, because Windows passes no newline in an argument.
        $script = $root . '/walk.sh';
        file_put_contents($script, $this->harness() . "\n" . 'take_ownership_of_the_data_root "$(id -u)" "$(id -g)"' . "\n");

        $process = new Process([$bash, $script], null, [
            'TABULARR_DATA_DIR' => ContainerEntrypointRefusalTest::posixPath($root . '/data'),
            'TMPDIR' => ContainerEntrypointRefusalTest::posixPath($root . '/not-a-folder'),
            'TABULARR_STAY_DOWN' => false,
        ]);
        $process->setTimeout(60);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertSame(78, $process->getExitCode(), $output);
        self::assertStringContainsString('[entrypoint] FATAL: ', $output);
        self::assertStringContainsString(ContainerEntrypointRefusalTest::posixPath($root . '/not-a-folder'), $output);
    }

    /** The entrypoint's settings and functions the walk needs, under `set -eu` as the entrypoint runs. */
    private function harness(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($source);
        $parts = ['set -eu'];
        foreach (self::SETTINGS as $name) {
            if (preg_match('/^' . $name . '=.*$/m', $source, $match) !== 1) {
                self::fail('The entrypoint no longer sets ' . $name . ' on a line of its own.');
            }
            $parts[] = $match[0];
        }
        foreach (self::FUNCTIONS as $name) {
            if (preg_match('/^' . $name . '\(\) \{\n.*?^\}$/ms', $source, $match) !== 1) {
                self::fail('The entrypoint no longer defines ' . $name . '().');
            }
            $parts[] = $match[0];
        }

        return implode("\n", $parts);
    }
}
