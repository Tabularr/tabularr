<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\ChildPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: tests/Support/Process/ChildPhp.php
 *
 * A child that a test of the package-php group starts runs under the PHP the Linux package
 * ships, which deploy/frankenphp.json pins, when the gate names the package's runtime, so a run of
 * the group under another PHP fails here rather than passing as the package's.
 */
#[Group(ChildPhp::GROUP)]
final class PackagePhpIsThePackagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheChildRunsThePhpThePackageShips(): void
    {
        $script = $this->createTemporaryDirectory('package-php') . '/version.php';
        file_put_contents($script, '<?php echo PHP_VERSION, " ", PHP_OS_FAMILY;');
        [$command, $environment] = ChildPhp::command($script);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $pins = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/deploy/frankenphp.json'), true);
        self::assertIsArray($pins);
        self::assertIsArray($pins['linux-x86_64'] ?? null);
        self::assertIsString($pins['linux-x86_64']['php'] ?? null);
        $expected = ChildPhp::isThePackages() ? $pins['linux-x86_64']['php'] . ' Linux' : PHP_VERSION . ' ' . PHP_OS_FAMILY;
        self::assertSame($expected, $out, $err);
    }

    public function testAWindowsPathReachesWslAsItsMount(): void
    {
        self::assertSame('/mnt/s/Temp/a b/c.php', ChildPhp::inWsl('S:\\Temp\\a b/c.php'));
        self::assertSame('/var/lib/x', ChildPhp::inWsl('/var/lib/x'));
        self::assertSame('half', ChildPhp::inWsl('half'));
    }
}
