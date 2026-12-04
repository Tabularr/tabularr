<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Infection\StreamWrapper\IncludeInterceptor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies native locking through Infection's loaded file interceptor and its locked patch. */
final class InfectionIncludeInterceptorLockPatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATCH_PATH = 'tools/patches/infection-include-interceptor-lock.patch';

    /**
     * How long a child PHP process may run. Its own work takes well under a second, but its
     * start measured up to 15 s beside sixteen loaded workers on 2026-11-22.
     */
    private const int CHILD_TIMEOUT_SECONDS = 60;

    public function testAnExclusiveLockExcludesReadersAndAllowsWrites(): void
    {
        $this->withInterceptedHandle(static function ($intercepted, $native): void {
            self::assertTrue(flock($intercepted, LOCK_EX));
            self::assertFalse(flock($native, LOCK_SH | LOCK_NB));
            self::assertSame(1, fwrite($intercepted, '0'));
        });
    }

    public function testASharedLockAllowsReadersAndExcludesWriters(): void
    {
        $this->withInterceptedHandle(static function ($intercepted, $native): void {
            self::assertTrue(flock($intercepted, LOCK_SH));
            self::assertTrue(flock($native, LOCK_SH | LOCK_NB));
            self::assertFalse(flock($native, LOCK_EX | LOCK_NB));
        });
    }

    /** @return iterable<string, array{int<1, 2>}> */
    public static function lockOperations(): iterable
    {
        yield 'exclusive' => [LOCK_EX];
        yield 'shared' => [LOCK_SH];
    }

    /** @param int<1, 2> $operation */
    #[DataProvider('lockOperations')]
    public function testUnlockReleasesTheLockBeforeTheHandleCloses(int $operation): void
    {
        $this->withInterceptedHandle(static function ($intercepted, $native) use ($operation): void {
            self::assertTrue(flock($intercepted, $operation));
            self::assertFalse(flock($native, LOCK_EX | LOCK_NB));
            self::assertTrue(flock($intercepted, LOCK_UN));
            self::assertTrue(flock($native, LOCK_EX | LOCK_NB));
        });
    }

    /**
     * A bounded child turns a lost nonblocking flag into a failure instead of a hung suite. A
     * blocking `flock()` cannot return while this process holds the lock, so an answer of
     * blocked proves the flag held however slowly the child started.
     *
     * @param int<1, 2> $operation
     */
    #[DataProvider('lockOperations')]
    public function testNonblockingContentionReturnsWithoutWaiting(int $operation): void
    {
        $path = $this->createTemporaryFile('infection-nonblocking', 'lock');
        $native = fopen($path, 'c+');
        self::assertIsResource($native);
        self::assertTrue(flock($native, LOCK_EX));
        $code = <<<'PHP'
            require $argv[1];
            $path = $argv[2];
            Infection\StreamWrapper\IncludeInterceptor::intercept($path, $path);
            Infection\StreamWrapper\IncludeInterceptor::enable();
            try {
                $handle = fopen($path, 'c+');
                $locked = flock($handle, (int) $argv[3] | LOCK_NB);
                fclose($handle);
            } finally {
                Infection\StreamWrapper\IncludeInterceptor::disable();
            }
            fwrite(STDOUT, $locked ? 'acquired' : 'blocked');
            PHP;
        $process = new Process([PHP_BINARY, '-r', $code, self::repoPath('vendor/autoload.php'), $path, (string) $operation]);
        $process->setTimeout(self::CHILD_TIMEOUT_SECONDS);

        try {
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('blocked', $process->getOutput());
        } finally {
            $process->stop();
            flock($native, LOCK_UN);
            fclose($native);
        }
    }

    public function testComposerDefinesAndLocksThePatch(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);
        $lock = json_decode((string) file_get_contents(self::repoPath('patches.lock.json')), true);
        self::assertIsArray($composer);
        self::assertIsArray($lock);
        $defined = self::section($composer, 'extra', 'patches', 'infection/include-interceptor');
        $locked = self::section($lock, 'patches', 'infection/include-interceptor');
        self::assertCount(1, $defined);
        self::assertCount(1, $locked);
        $description = array_key_first($defined);
        self::assertIsString($description);
        self::assertSame(self::PATCH_PATH, $defined[$description]);
        $entry = $locked[0];
        self::assertIsArray($entry);
        self::assertSame('infection/include-interceptor', $entry['package'] ?? null);
        self::assertSame($description, $entry['description'] ?? null);
        self::assertSame(self::PATCH_PATH, $entry['url'] ?? null);
        self::assertSame(1, $entry['depth'] ?? null);
        self::assertSame(hash_file('sha256', self::repoPath(self::PATCH_PATH)), $entry['sha256'] ?? null);
        self::assertSame($lock['_hash'] ?? null, hash('sha256', json_encode(['patches' => $lock['patches']], JSON_THROW_ON_ERROR)));
        $allowed = self::section($composer, 'config', 'allow-plugins');
        self::assertTrue($allowed['cweagans/composer-patches'] ?? false);
        $scripts = self::section($composer, 'scripts');
        foreach (['post-install-cmd', 'post-update-cmd'] as $hook) {
            self::assertIsString($scripts[$hook]);
            self::assertStringContainsString('tools/patches/apply-patches.php', $scripts[$hook]);
        }
    }

    public function testMutationRunnerRefusesAnUnpatchedInstalledInterceptor(): void
    {
        $tree = $this->createTemporaryDirectory('infection-lock-guard');
        mkdir($tree . '/tools', 0o777, true);
        mkdir($tree . '/vendor/infection/infection/bin', 0o777, true);
        foreach (['mutate.php', 'mutate-resolve.php'] as $file) {
            copy(self::repoPath('tools/' . $file), $tree . '/tools/' . $file);
        }
        file_put_contents($tree . '/vendor/infection/infection/bin/infection', '<?php');
        $autoload = <<<'PHP'
            <?php
            namespace Infection\TestFramework\PhpUnit\CommandLine;
            final class FilterBuilder {
                public static function fitWindowsCommandLine(): void {}
                public static function assertWindowsCommandLineFits(): void {}
            }
            namespace Infection\StreamWrapper;
            final class IncludeInterceptor {
                private $fp;
                public function stream_lock($operation) {
                    return flock($this->fp, LOCK_SH);
                }
            }
            PHP;
        file_put_contents($tree . '/vendor/autoload.php', $autoload);
        $process = new Process([PHP_BINARY, $tree . '/tools/mutate.php', 'src/Core/Process']);
        $process->setTimeout(self::CHILD_TIMEOUT_SECONDS);
        $process->run();
        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('include-interceptor lock patch is missing', $process->getErrorOutput());
        self::assertStringContainsString('composer install', $process->getErrorOutput());
        self::assertDirectoryDoesNotExist($tree . '/var/local/infection');
    }

    /**
     * Opens native and intercepted handles to the same disposable file and restores the wrapper.
     *
     * @param callable(resource, resource): void $assert
     */
    private function withInterceptedHandle(callable $assert): void
    {
        $path = $this->createTemporaryFile('infection-lock', 'lock');
        $native = fopen($path, 'c+');
        self::assertIsResource($native);
        $intercepted = null;
        IncludeInterceptor::intercept($path, $path);
        IncludeInterceptor::enable();
        try {
            $intercepted = fopen($path, 'c+');
            self::assertIsResource($intercepted);
            $assert($intercepted, $native);
        } finally {
            if (is_resource($intercepted)) {
                fclose($intercepted);
            }
            flock($native, LOCK_UN);
            fclose($native);
            IncludeInterceptor::disable();
        }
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
