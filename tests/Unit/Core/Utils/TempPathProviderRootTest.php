<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\Config;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\TempPathProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How {@see TempPathProvider} joins the configured temp root to the per-process token, and
 * what {@see DirectoryMaker} does with the result.
 *
 * {@see TempPathProviderTest} proves the isolation this exists for: two workers on the
 * same media file get different temp paths. What it never varies is the spelling of the
 * root, which arrives from `config.json` and is whatever an operator typed. So the one
 * character between `…/Trash/token` and `…/Trash//token` was never asserted, and neither
 * was a Windows root ending in a backslash.
 *
 * That join is worth pinning because the token directory is what a *cleanup* later
 * removes. A double separator is harmless to `mkdir()` and to `is_dir()`, so nothing fails
 *. But the string is not the string another component computed, and a per-process temp
 * root that two components spell differently is a temp root that is never swept.
 */
final class TempPathProviderRootTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $scratch;

    protected function setUp(): void
    {
        // Forward slashes throughout: `sys_get_temp_dir()` answers `C:\Windows\Temp` here,
        // and an expectation built from a mixed-separator root would be comparing the development
        // host's spelling rather than the join under test.
        $this->scratch = $this->createTemporaryDirectory('temppath-root');
    }

    private function provider(string $tempDir, string $token = 'worker-A'): TempPathProvider
    {
        $config = self::createStub(Config::class);
        $config->method('getTempDir')->willReturn($tempDir);

        $runtime = new RuntimeProcessContext();
        $runtime->setProcessToken($token);

        return new TempPathProvider($config, $runtime, new DirectoryMaker());
    }

    /**
     *  A configured root is joined to the token with exactly one separator, whichever
     * separator the operator's spelling ended in. Or none at all.
     *
     * `config.json` holds whatever was typed or pasted, and both trailing forms are
     * ordinary: a path copied out of Explorer carries `\`, one out of a shell carries `/`.
     * The `rtrim($dir, '/\\')` is the whole of what normalizes them.
     *
     * @param non-empty-string $suffix
     */
    #[DataProvider('trailingSeparatorProvider')]
    public function testTheRootIsJoinedToTheTokenWithExactlyOneSeparator(string $suffix): void
    {
        $root = $this->scratch . '/Temp';
        mkdir($root, 0777, true);

        $dir = $this->provider($root . $suffix)->getProcessTempDir();

        self::assertSame($root . '/scratch-worker-A', str_replace('\\', '/', $dir));
        self::assertStringNotContainsString('//', str_replace('\\', '/', $dir));
    }

    /** @return iterable<string, array{string}> */
    public static function trailingSeparatorProvider(): iterable
    {
        yield 'no trailing separator'     => [''];
        yield 'a trailing forward slash'  => ['/'];
        yield 'a trailing backslash'      => ['\\'];
        yield 'several forward slashes'   => ['///'];
        yield 'a mix of both'             => ['/\\/'];
    }

    //  DirectoryMaker, through the caller that always uses it

    /**
     *  The temp directory is created on demand, at whatever depth the configured root
     * needs. A `temp_dir` pointing somewhere that does not exist yet is an ordinary first
     * boot, and `mkdir()` without recursion would refuse it.
     */
    public function testAProcessTempDirIsCreatedRecursivelyUnderARootThatDoesNotExistYet(): void
    {
        $root = $this->scratch . '/a/b/c/Temp';
        self::assertDirectoryDoesNotExist($root);

        $dir = $this->provider($root)->getProcessTempDir();

        self::assertDirectoryExists($dir);
        self::assertSame($root . '/scratch-worker-A', str_replace('\\', '/', $dir));
    }

    /**
     *  Asking twice is not an error. Two workers building the same per-process root race,
     * and losing that race is not a failure. Only a directory that is still absent
     * afterwards is. This is the whole reason for the
     * `mkdir() === false && !is_dir()` shape rather than a bare `if (!is_dir())`.
     */
    public function testAskingForTheSameDirectoryTwiceIsNotAnError(): void
    {
        $root = $this->scratch . '/Temp';
        $provider = $this->provider($root);

        $first = $provider->getProcessTempDir();
        $second = $provider->getProcessTempDir();

        self::assertSame($first, $second);
        self::assertDirectoryExists($first);
    }

    // The "path occupied by a file" refusal is held by
    // DirectoryMakerTest::testThrowsWhenThePathIsOccupiedByAFile(), which also installs the
    // error handler that keeps the deliberately-tolerated mkdir() warning from surfacing as
    // a suite warning. phpunit.xml.dist sets failOnWarning="true" and Infection injects it,
    // so a second copy of that case without the handler would fail the run, not the assertion.

    /**
     *  The mode is `0777`. An octal literal, and the distinction is not cosmetic.
     * `0777` is 511; the neighboring integers a mutation reaches, 510 and 512, are
     * `0776` (world-write without world-execute: a directory nothing can `cd` into) and
     * `01000` (the sticky bit with no permission bits at all). Either produces a temp
     * root the app itself cannot use on the platform where mode bits are enforced.
     *
     * Asserted through `umask` rather than the resulting mode, because the umask is what
     * decides the final bits and Windows does not enforce them at all. So the assertion
     * is on the request, which is the thing under test.
     */
    public function testTheRequestedModeIsFullPermissionsLeftToTheUmask(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX mode bits are not enforced on Windows.');
        }

        $previous = umask(0);
        try {
            $target = $this->scratch . '/moded';
            (new DirectoryMaker())->ensureDirectoryExists($target);

            $mode = fileperms($target) & 0777;
            self::assertSame(
                0777,
                $mode,
                'With the umask cleared, the requested mode is the resulting mode: 0776 makes a '
                . 'directory nothing can traverse, and 01000 makes one with no bits at all.',
            );
        } finally {
            umask($previous);
        }
    }

    /**
     * A blank directory is a no-op rather than an attempt to create the current one:
     * `mkdir('')` would be a warning, and `is_dir('')` a filesystem call, per blank
     * `temp_dir` in a config that has not been filled in yet.
     */
    public function testABlankDirectoryIsANoOpAndCreatesNothingBesideIt(): void
    {
        $before = glob($this->scratch . '/*') ?: [];

        (new DirectoryMaker())->ensureDirectoryExists('');

        self::assertSame($before, glob($this->scratch . '/*') ?: []);
    }
}
