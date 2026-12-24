<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies that ParaTest's workers get their test lines through the locked stdin patch. */
final class ParaTestWorkerStdinPatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATCH_PATH = 'tools/patches/paratest-wrapper-worker-stdin.patch';

    /**
     * The parent never enters Symfony's pipe loop here, so only a direct write delivers the line.
     *
     * Unpatched, the line waits in the InputStream until the loop runs, and the child reports
     * that it never arrived. The wait for the line begins once the child runs, because a busy
     * computer took longer than ten seconds to start it.
     */
    public function testATestLineReachesTheWorkerWithoutSymfonyWritingIt(): void
    {
        $tree = $this->createTemporaryDirectory('paratest-stdin');
        $received = $tree . '/received.txt';
        $worker = <<<'PHP'
            touch($argv[1] . '.started');
            $line = fgets(STDIN);
            file_put_contents($argv[1], (string) $line);
            fgets(STDIN);
            PHP;
        $parent = <<<'PHP'
            require $argv[1];
            $definition = new Symfony\Component\Console\Input\InputDefinition();
            ParaTest\Options::setInputDefinition($definition);
            $input = new Symfony\Component\Console\Input\ArrayInput(
                ['--configuration' => $argv[2], '--tmp-dir' => $argv[3], '--processes' => '1'],
                $definition,
            );
            $options = ParaTest\Options::fromConsoleInput($input, $argv[3]);
            $worker = new ParaTest\WrapperRunner\WrapperWorker(
                new Symfony\Component\Console\Output\NullOutput(),
                $options,
                [PHP_BINARY, '-r', $argv[5], $argv[4]],
                1,
            );
            $worker->start();
            $worker->assign('first-test-line');
            while (!is_file($argv[4] . '.started') && $worker->isRunning()) {
                usleep(20_000);
                clearstatcache();
            }
            $deadline = microtime(true) + 10;
            while (!is_file($argv[4]) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            clearstatcache();
            fwrite(STDOUT, is_file($argv[4]) ? 'delivered' : 'never arrived');
            $worker->stop();
            $deadline = microtime(true) + 10;
            while ($worker->isRunning() && microtime(true) < $deadline) {
                usleep(20_000);
            }
            PHP;
        $process = new Process([
            PHP_BINARY, '-r', $parent,
            self::repoPath('vendor/autoload.php'),
            self::repoPath('tests/Fixtures/SuiteWatchdog/phpunit.xml'),
            $tree, $received, $worker,
        ]);
        $process->setTimeout(300);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('delivered', $process->getOutput());
        self::assertSame("first-test-line\n", file_get_contents($received));
    }

    public function testTheInstalledWorkerCarriesThePatch(): void
    {
        $source = (string) file_get_contents(self::repoPath('vendor/brianium/paratest/src/WrapperRunner/WrapperWorker.php'));

        self::assertStringContainsString('private function writeLine(string $line): void', $source);
        self::assertStringContainsString("new ReflectionProperty(Process::class, 'processPipes')", $source);
    }

    /** An upgrade of either package fails here until the patch is checked against it. */
    public function testTheHeaderNamesTheInstalledUpstreamVersions(): void
    {
        $patch = (string) file_get_contents(self::repoPath(self::PATCH_PATH));
        $header = strstr($patch, "\n--- a/", true);
        self::assertIsString($header);
        self::assertSame(1, preg_match('/Written against brianium\/paratest (\S+) and symfony\/process (\S+)\./', $header, $match));

        self::assertSame(self::installedVersion('brianium/paratest'), $match[1] ?? null);
        self::assertSame(self::installedVersion('symfony/process'), $match[2] ?? null);
        self::assertStringContainsString('docs/MERGE_GATES.md', $header);
    }

    /**
     * Reads a package's version from this tree's own Composer install record.
     *
     * Composer's InstalledVersions merges every registered autoloader, and PHPStan's phar bundles
     * symfony/process 5.4, so a worker that ran a PHPStan rule test reads the phar's version.
     */
    private static function installedVersion(string $package): string
    {
        $installed = json_decode((string) file_get_contents(self::repoPath('vendor/composer/installed.json')), true);
        foreach (self::section(is_array($installed) ? $installed : [], 'packages') as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $package && is_string($entry['version'] ?? null)) {
                return ltrim($entry['version'], 'v');
            }
        }
        self::fail($package . ' is not in vendor/composer/installed.json');
    }

    public function testComposerDefinesAndLocksThePatch(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);
        $lock = json_decode((string) file_get_contents(self::repoPath('patches.lock.json')), true);
        self::assertIsArray($composer);
        self::assertIsArray($lock);
        $defined = self::section($composer, 'extra', 'patches', 'brianium/paratest');
        $locked = self::section($lock, 'patches', 'brianium/paratest');
        self::assertCount(1, $defined);
        self::assertCount(1, $locked);
        $description = array_key_first($defined);
        self::assertIsString($description);
        self::assertSame(self::PATCH_PATH, $defined[$description]);
        $entry = $locked[0];
        self::assertIsArray($entry);
        self::assertSame('brianium/paratest', $entry['package'] ?? null);
        self::assertSame($description, $entry['description'] ?? null);
        self::assertSame(self::PATCH_PATH, $entry['url'] ?? null);
        self::assertSame(1, $entry['depth'] ?? null);
        self::assertSame(hash_file('sha256', self::repoPath(self::PATCH_PATH)), $entry['sha256'] ?? null);
        self::assertSame($lock['_hash'] ?? null, hash('sha256', json_encode(['patches' => $lock['patches']], JSON_THROW_ON_ERROR)));
    }

    /**
     * Reads a required nested Composer section and asserts its array shape.
     *
     * @param array<mixed> $decoded
     * @return array<mixed>
     */
    private static function section(array $decoded, string ...$keys): array
    {
        $node = $decoded;
        foreach ($keys as $key) {
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node);
            $node = $node[$key];
        }
        self::assertIsArray($node);

        return $node;
    }

    private static function repoPath(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return $path;
    }
}
