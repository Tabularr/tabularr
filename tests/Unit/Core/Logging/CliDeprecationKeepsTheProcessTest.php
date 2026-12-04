<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\AppDataRoot;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A deprecation PHP raises in a command-line process is logged and the process goes on.
 *
 * Every bin/ script boots through `bin/_cli_bootstrap.php`, whose error handler ends the
 * process on a warning or a notice, so a task worker stops rather than go on past a fault.
 * A deprecation changes nothing the code does, and each new PHP version adds some, so ending a
 * task worker, the background runner, or a scan for one would lose the work of a release that
 * reads the same as before. PHP 8.6 deprecates a class constant named "namespace" while it
 * compiles the class, and that alone stopped every script task check on PHP 8.6.
 */
final class CliDeprecationKeepsTheProcessTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CHILD = __DIR__ . '/../../../Support/Logging/boot_then_raise.php';

    public function testADeprecationWhileAClassCompilesKeepsTheProcess(): void
    {
        $root = $this->createTemporaryDirectory('cli-deprecation');
        $class = $root . '/DeprecatedWhileCompiled.php';
        // A name of its own each run, so a second run in one process could not collide.
        $name = 'DeprecatedWhileCompiled' . bin2hex(random_bytes(4));
        self::assertNotFalse(file_put_contents($class, "<?php\nfinal class {$name} { public const string NAMESPACE = 'x'; }\n"));

        [$exit, $output] = $this->runChild($root, ['compile', $class]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('alive', $output);
    }

    public function testADeprecationAtRunTimeKeepsTheProcessAndIsLoggedOnceForItsPlace(): void
    {
        $root = $this->createTemporaryDirectory('cli-deprecation');

        [$exit, $output] = $this->runChild($root, ['deprecation', '300', 'chr']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('alive', $output);
        self::assertSame(1, substr_count($output, 'chr(): Providing a value not in-between 0 and 255 is deprecated'), $output);
        self::assertStringContainsString('[WARNING]', $output);
    }

    public function testAWarningStillEndsTheProcess(): void
    {
        $root = $this->createTemporaryDirectory('cli-deprecation');

        [$exit, $output] = $this->runChild($root, ['warning', $root . '/no-such-file.txt']);

        self::assertSame(1, $exit, $output);
        self::assertStringNotContainsString('alive', $output);
        self::assertStringContainsString('Failed to open stream', $output);
    }

    /**
     * Runs the child on a data root of its own and returns its exit code and everything it printed.
     *
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runChild(string $root, array $arguments): array
    {
        self::assertNotFalse(file_put_contents($root . '/config.json', '{}'));
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::CHILD, ...$arguments],
            [1 => ['file', $root . '/child.out', 'w'], 2 => ['file', $root . '/child.err', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $exit = proc_close($process);

        return [$exit, (string) file_get_contents($root . '/child.out') . (string) file_get_contents($root . '/child.err')];
    }
}
