<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\AppDataRoot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\ChildPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A command-line process that runs out of memory still says so, and its other shutdown functions
 * still run.
 *
 * `bin/_cli_bootstrap.php` logs the fatal error of every bin/ script from the first shutdown
 * function, and a fatal error inside a shutdown function ends the ones after it. A process that ran
 * out of memory has almost none left, so the log line itself ran out, and the update's record of
 * the step that ran out never ran. The first shutdown function gives the process room first. The
 * gate runs it under the Linux package's PHP too, as {@see ChildPhp} says.
 */
#[Group(ChildPhp::GROUP)]
final class CliOutOfMemoryLeavesRoomTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CHILD = __DIR__ . '/../../../Support/Logging/boot_then_run_out_of_memory.php';

    public function testTheFatalErrorIsLoggedAndTheLaterShutdownFunctionsRun(): void
    {
        $root = $this->createTemporaryDirectory('cli-out-of-memory');
        self::assertNotFalse(file_put_contents($root . '/config.json', '{}'));
        [$command, $environment] = ChildPhp::command(self::CHILD, [], ['memory_limit' => '48M'], [AppDataRoot::ENV_VAR => $root]);
        $process = proc_open(
            $command,
            [1 => ['file', $root . '/child.out', 'w'], 2 => ['file', $root . '/child.err', 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        $exit = proc_close($process);
        $output = (string) file_get_contents($root . '/child.out') . (string) file_get_contents($root . '/child.err');

        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('[BOOT-ERROR] Allowed memory size of 50331648 bytes exhausted', $output);
        self::assertStringContainsString('later handler ran with 4194304 bytes', $output);
    }
}
